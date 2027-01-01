<?php

namespace App\Http\Controllers;

use App\Jobs\NotifyDiscountWatchfaceJob;
use App\Jobs\NotifyNewWatchfaceJob;
use App\Models\AppSetting;
use App\Models\DeveloperOfferAcceptance;
use App\Models\DeveloperOfferDocument;
use App\Models\Upload;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceFileNormalization;
use App\Models\WatchfaceSale;
use App\Services\AnimatedIcon;
use App\Services\ExchangeRateService;
use App\Services\NotificationService;
use App\Services\WatchfaceService;
use App\Support\CatalogCache;
use App\Support\WatchfaceLocale;
use App\Support\WatchfacePricing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class WatchfaceController extends Controller
{
    private const PUBLISH_LIMIT_SETTING = 'watchface_daily_publish_limit';

    protected WatchfaceService $service;

    protected NotificationService $notificationService;

    /**
     * Внедрение сервиса через конструктор
     */
    public function __construct(WatchfaceService $service, NotificationService $notificationService)
    {
        $this->service = $service;
        $this->notificationService = $notificationService;
    }

    public function uploadAnimatedIcon(Request $request)
    {
        $user = $request->user();
        abort_if($user->developer_banned_at, 403);
        $request->validate(['file' => 'required|file|max:1024']);
        $name = AnimatedIcon::store($request->file('file'), $user->id);

        return response()->json(['name' => $name, 'url' => AnimatedIcon::url($name)], 201);
    }

    private function validatePushUpload(Request $request, int $id): void
    {
        $upload = Upload::where('user_id', $request->user()->id)->findOrFail($id);
        $path = Storage::disk('public')->path('uploads/'.basename($upload->filename));
        $info = is_file($path) ? @getimagesize($path) : false;
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || max($info[0], $info[1]) > 4096 || filesize($path) > 5242880) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file' => 'Выберите JPEG, PNG или WebP до 5 МБ и до 4096 пикселей по каждой стороне.',
            ]);
        }
    }

    private function invalidatePreviewCache(): void
    {
        Cache::add('banner:version', 1);
        Cache::increment('banner:version');
    }

    public function exchangeRates()
    {
        $service = app(ExchangeRateService::class);
        $rates = $service->ratesToRub();

        return response()->json([
            'base' => WatchfacePricing::DEFAULT_CURRENCY,
            'rates' => [
                'USD' => $rates['USD'],
                'EUR' => $rates['EUR'],
            ],
        ]);
    }

    /**
     * Список watchfaces текущего разработчика (Dev Console)
     */
    public function index(Request $request)
    {
        $developerId = $request->user()->id;

        $items = Watchface::where('developer_id', $developerId)
            ->where(function ($q) {
                $q->where('is_constructor_work', false)->orWhereNull('is_constructor_work');
            })
            ->select([
                'id',
                'developer_id',
                'title',
                'slug',
                'price',
                'discount_price',
                'discount_percent',
                'discount_start_at',
                'discount_end_at',
                'last_discount_end_at',
                'is_free',
                'type',
                'status',
                'restored_at',
                'banned_at',
                'banned_reason',
                'created_at',
                'updated_at',
            ])
            ->with([
                'files' => function ($query) {
                    $query->whereIn('type', ['icon', 'wff'])
                        ->select([
                            'id',
                            'watchface_id',
                            'upload_id',
                            'type',
                            'validation_status',
                            'validation_token',
                        ])
                        ->with([
                            'upload:id,filename,optimized_filename,thumbnail_filename,small_thumbnail_filename',
                        ]);
                },
            ])
            ->withCount(['statsDownloads as downloads_count'])
            ->withAvg('ratings as rating_avg', 'rating')
            ->withCount('ratings as rating_count')
            ->addSelect([
                'purchases_users_count' => WatchfaceSale::selectRaw('COUNT(DISTINCT user_id)')
                    ->whereColumn('watchface_id', 'watchfaces.id')
                    ->whereNull('refunded_at')
                    ->whereNotNull('user_id')
                    ->where(function ($q) {
                        $q->whereNull('is_admin_grant')->orWhere('is_admin_grant', false);
                    }),
            ])
            ->orderByRaw('restored_at IS NOT NULL DESC')
            ->orderBy('updated_at', 'desc')
            ->get();

        $catalogBumped = false;
        foreach ($items as $watchface) {
            if ($watchface->clearStoredDiscountIfExpired()) {
                $catalogBumped = true;
                $watchface->refresh();
            }
        }
        if ($catalogBumped) {
            CatalogCache::bump();
        }

        foreach ($items as $watchface) {
            $watchface->setAttribute('is_restored_stub', $watchface->restored_at !== null);
        }

        foreach ($items as $watchface) {
            $watchface->setAttribute(
                'has_upcoming_or_active_discount',
                $watchface->hasUpcomingOrActiveDiscount()
            );
        }

        // Проверяем валидность WFF файлов (без доп. запросов и без сохранения)
        foreach ($items as $watchface) {
            $wffFile = $watchface->files
                ?->firstWhere('type', 'wff');

            $hasValidWff = $wffFile
                && $wffFile->validation_status === 'valid'
                && ! empty($wffFile->validation_token);

            // Добавляем информацию о валидности в ответ
            $watchface->setAttribute('has_valid_wff', $hasValidWff);
            $watchface->setAttribute('wff_validation_status', $wffFile?->validation_status ?? null);
        }

        [$publishLimit, $publishRemaining, $publishSuspended] = $this->getPublishLimitInfo($developerId);

        return response()->json([
            'success' => true,
            'items' => $items,
            'publish_limit' => $publishLimit,
            'publish_remaining' => $publishRemaining,
            'publish_suspended' => $publishSuspended,
        ]);
    }

    /**
     * Создание нового Watchface (Dev Console)
     */
    public function store(Request $request)
    {
        $user = $request->user();

        if ($user->developer_banned_at) {
            return response()->json([
                'error' => 'Аккаунт заблокирован',
                'message' => 'Вы не можете добавлять новые циферблаты. Свяжитесь с admin@watchapps.ru для разблокировки.',
            ], 403);
        }

        $data = $request->validate(array_merge([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'price_currency' => 'nullable|in:RUB,USD,EUR',
            'is_free' => 'boolean',
            'type' => 'required|in:watchface,app,game',

            'animated_icon' => 'sometimes|nullable|string|max:64',

            // скидка
            'discount_percent' => 'nullable|integer|min:1|max:99',
            'discount_start_at' => 'nullable|date',
            'discount_end_at' => 'nullable|date',

            // категории
            'categories' => 'nullable|array',
            'categories.*' => 'integer|exists:categories,id',
        ], $this->localizationValidationRules()));

        AnimatedIcon::validateChange($data, $user->id);
        $this->applyDefaultLocalizedFields($data);

        if ($localeError = $this->validateRequiredTranslations($data)) {
            return $localeError;
        }

        if ($priceError = $this->applyConvertedStorePrices($data)) {
            return $priceError;
        }

        // Валидация скидки (для нового watchface)
        if (isset($data['discount_percent']) || isset($data['discount_start_at']) || isset($data['discount_end_at'])) {
            $this->validateDiscount(null, $data, $data['price'] ?? 0);
        }

        $this->normalizeDiscountDatesMoscow($data);

        // Вычисляем discount_price из discount_percent
        if (isset($data['discount_percent']) && isset($data['price'])) {
            $discountPercent = (int) $data['discount_percent'];
            $regularPrice = (int) $data['price'];
            $data['discount_price'] = (int) round($regularPrice * (1 - $discountPercent / 100));
        }

        // Бесплатным можно сделать только при явном флаге is_free
        $isFree = array_key_exists('is_free', $data) ? (bool) $data['is_free'] : false;

        if ($data['price'] == 0 && ! $isFree) {
            return response()->json([
                'message' => 'Бесплатный циферблат должен быть отмечен как бесплатный.',
            ], 422);
        }

        if (! $isFree && (int) $data['price'] < 50) {
            return response()->json([
                'message' => 'Цена циферблата должна быть не менее 50 рублей.',
            ], 422);
        }

        if (! $isFree) {
            $hasPaymentDetails = ! empty($user->payment_details) && is_array($user->payment_details) && count($user->payment_details) > 0;
            if (! $hasPaymentDetails) {
                return response()->json([
                    'error' => 'Необходимо указать платежные данные',
                    'message' => 'Для публикации платных приложений необходимо указать платежные данные в профиле.',
                ], 403);
            }
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($user)) {
                return $offerError;
            }
        }

        $watchface = $this->service->create($data, $user->id);

        if (! empty($data['categories'])) {
            $watchface->categories()->sync($data['categories']);
        }

        if (! empty($data['discount_percent']) || ! empty($data['discount_price'])) {
            CatalogCache::bump();
        }

        return response()->json([
            'success' => true,
            'watchface' => $watchface->load('categories', 'files', 'translations', 'countries', 'prices'),
        ]);
    }

    /**
     * Получить один watchface для страницы редактирования (Dev Console)
     */
    public function show(Request $request, $id)
    {
        // Важно: для страницы редактирования нужны данные upload (имя/ссылка) и поля валидации файла
        $watchface = Watchface::with(['files.upload', 'categories', 'translations', 'countries', 'prices'])
            ->findOrFail($id);

        // Автосброс завершённой скидки в БД (на случай, если планировщик ещё не успел)
        if ($watchface->clearStoredDiscountIfExpired()) {
            CatalogCache::bump();
            $watchface = Watchface::with(['files.upload', 'categories', 'translations', 'countries', 'prices'])->findOrFail($id);
        }

        // Если у файла есть дубли apk/wff с одинаковым upload_id, скрываем apk, чтобы не было двойного отображения
        $files = $watchface->files;
        $files = $files->reject(function ($file) use ($files) {
            return $file->type === 'apk'
                && $files->contains(function ($other) use ($file) {
                    return $other->id !== $file->id
                        && $other->type === 'wff'
                        && $other->upload_id === $file->upload_id;
                });
        })->values();
        $watchface->setRelation('files', $files);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        // Кнопка «Уведомить о новой версии»: в БД есть запись о загруженном обновлении, по которому ещё не отправляли уведомление
        $updateNotifyAvailable = $watchface->pending_update_uploaded_at !== null;

        return response()->json([
            'success' => true,
            'watchface' => $watchface
                ->setAttribute('can_delete', ! $this->service->hasUserInteractions($watchface))
                ->setAttribute('update_notify_available', $updateNotifyAvailable)
                ->setAttribute('has_active_discount', $watchface->hasActiveDiscount())
                ->setAttribute('has_upcoming_or_active_discount', $watchface->hasUpcomingOrActiveDiscount())
                ->setAttribute('is_restored_stub', $watchface->restored_at !== null),
        ]);
    }

    /**
     * Привязать файлы (wff/apk, icon, banner, screenshot, preview_video)
     */
    public function attachFiles(Request $request, $id)
    {
        $data = $request->validate([
            'files' => 'required|array',
            'files.*.upload_id' => 'required|integer|exists:uploads,id',
            'files.*.type' => 'required|in:icon,banner,screenshot,watch_screenshot,aod_screenshot,apk,wff,preview_video,push_notification',
            'files.*.sort_order' => 'nullable|integer|min:0',
            'files.*.locale' => 'nullable|in:ru,en,de,it,es,fr',
        ]);

        $watchface = Watchface::findOrFail($id);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        foreach ($data['files'] as $entry) {
            if ($entry['type'] === 'push_notification') {
                $this->validatePushUpload($request, (int) $entry['upload_id']);
            }
        }

        try {
            $this->service->attachFiles($watchface, $data['files']);
        } catch (\Exception $e) {
            // Если ошибка связана с несовпадением package_name
            if (str_contains($e->getMessage(), 'Package name mismatch')) {
                return response()->json([
                    'error' => 'Package name mismatch',
                    'message' => 'Этот APK файл принадлежит другому приложению. Имя пакета должно совпадать с первым загруженным APK файлом.',
                ], 400);
            }

            // Другие ошибки
            \Log::error('Error attaching files', [
                'watchface_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'error' => 'Error attaching files',
                'message' => 'Ошибка прикрепления файлов',
                'message' => $e->getMessage(),
            ], 500);
        }

        $watchface = $watchface->fresh()->load('files.upload');
        $updateNotifyAvailable = $watchface->pending_update_uploaded_at !== null;
        $watchface->setAttribute('update_notify_available', $updateNotifyAvailable);

        return response()->json([
            'success' => true,
            'watchface' => $watchface,
        ]);
    }

    /**
     * Обновить порядок скриншотов
     */
    public function reorderScreenshots(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        $data = $request->validate([
            'order' => 'required|array',
            'order.*.id' => 'required|integer|exists:watchface_files,id',
            'order.*.sort_order' => 'required|integer|min:0',
        ]);

        $order = collect($data['order']);
        if ($order->isEmpty()) {
            return response()->json(['success' => true]);
        }

        $fileIds = $order->pluck('id')->all();
        $files = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'screenshot')
            ->whereIn('id', $fileIds)
            ->get()
            ->keyBy('id');

        if ($files->count() !== count($fileIds)) {
            return response()->json([
                'error' => 'Некоторые скриншоты не найдены или не принадлежат циферблату',
            ], 422);
        }

        DB::transaction(function () use ($order, $files) {
            foreach ($order as $item) {
                $file = $files->get($item['id']);
                if ($file) {
                    $file->sort_order = $item['sort_order'];
                    $file->save();
                }
            }
        });

        return response()->json([
            'success' => true,
            'watchface' => $watchface->fresh()->load('files'),
        ]);
    }

    /**
     * Обновить порядок скриншотов для часов (watch_screenshot)
     */
    public function reorderWatchScreenshots(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        $data = $request->validate([
            'order' => 'required|array',
            'order.*.id' => 'required|integer|exists:watchface_files,id',
            'order.*.sort_order' => 'required|integer|min:0',
        ]);

        $order = collect($data['order']);
        if ($order->isEmpty()) {
            return response()->json(['success' => true]);
        }

        $fileIds = $order->pluck('id')->all();
        $files = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'watch_screenshot')
            ->whereIn('id', $fileIds)
            ->get()
            ->keyBy('id');

        if ($files->count() !== count($fileIds)) {
            return response()->json([
                'error' => 'Некоторые скриншоты для часов не найдены или не принадлежат циферблату',
            ], 422);
        }

        DB::transaction(function () use ($order, $files) {
            foreach ($order as $item) {
                $file = $files->get($item['id']);
                if ($file) {
                    $file->sort_order = $item['sort_order'];
                    $file->save();
                }
            }
        });

        return response()->json([
            'success' => true,
            'watchface' => $watchface->fresh()->load('files.upload'),
        ]);
    }

    /**
     * Обновить порядок скриншотов AOD (aod_screenshot)
     */
    public function reorderAodScreenshots(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        $data = $request->validate([
            'order' => 'required|array',
            'order.*.id' => 'required|integer|exists:watchface_files,id',
            'order.*.sort_order' => 'required|integer|min:0',
        ]);

        $order = collect($data['order']);
        if ($order->isEmpty()) {
            return response()->json(['success' => true]);
        }

        $fileIds = $order->pluck('id')->all();
        $files = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'aod_screenshot')
            ->whereIn('id', $fileIds)
            ->get()
            ->keyBy('id');

        if ($files->count() !== count($fileIds)) {
            return response()->json([
                'error' => 'Некоторые скриншоты AOD не найдены или не принадлежат циферблату',
            ], 422);
        }

        DB::transaction(function () use ($order, $files) {
            foreach ($order as $item) {
                $file = $files->get($item['id']);
                if ($file) {
                    $file->sort_order = $item['sort_order'];
                    $file->save();
                }
            }
        });

        return response()->json([
            'success' => true,
            'watchface' => $watchface->fresh()->load('files.upload'),
        ]);
    }

    /**
     * Обновление watchface + категорий + цены и скидки
     */
    public function update(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);
        $user = $request->user();
        $isAdmin = $this->isAdmin($user);

        if (! $this->canManageWatchface($watchface, $user)) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $data = $request->validate(array_merge([
            'title' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'price' => 'sometimes|numeric|min:0',
            'price_currency' => 'nullable|in:RUB,USD,EUR',
            'is_free' => 'sometimes|boolean',
            'type' => 'sometimes|in:watchface,app,game',

            'animated_icon' => 'sometimes|nullable|string|max:64',

            // скидка
            'discount_percent' => 'nullable|integer|min:1|max:99',
            'discount_start_at' => 'nullable|date',
            'discount_end_at' => 'nullable|date',
            'discount_notify_groups' => 'sometimes|boolean',
            'discount_notify_subscribers' => 'sometimes|boolean',

            // категории
            'categories' => 'nullable|array',
            'categories.*' => 'integer|exists:categories,id',
        ], $this->localizationValidationRules()));

        if (array_key_exists('animated_icon', $data)) {
            abort_if($user->developer_banned_at, 403);
            AnimatedIcon::validateChange($data, $user->id, $watchface->type);
            // The editor can save just this preview. Never run pricing, file sync or
            // discount notifications for this narrowly scoped update.
            if (count($request->all()) === 1) {
                $watchface->update(['animated_icon' => $data['animated_icon']]);
                $this->invalidatePreviewCache();
                CatalogCache::bump();

                return response()->json(['success' => true, 'animated_icon_url' => $watchface->animated_icon_url]);
            }
        }
        if (isset($data['type']) && $data['type'] !== 'watchface' && $watchface->animated_icon) {
            $data['animated_icon'] = null;
        }
        $this->applyDefaultLocalizedFields($data);

        if ($localeError = $this->validateRequiredTranslations($data, $watchface)) {
            return $localeError;
        }

        if ($priceError = $this->applyConvertedStorePrices($data, $watchface)) {
            return $priceError;
        }

        $discountFieldsTouched = array_key_exists('discount_percent', $data) ||
            array_key_exists('discount_start_at', $data) ||
            array_key_exists('discount_end_at', $data);

        $normalizeDiscountDate = function ($value) {
            if ($value === null || $value === '') {
                return null;
            }

            return \Carbon\Carbon::parse($value)->setTimezone('Europe/Moscow')->toDateString();
        };

        $currentPaid = (! $watchface->is_free && (int) $watchface->price > 0);
        $newIsFree = array_key_exists('is_free', $data) ? (bool) $data['is_free'] : (bool) $watchface->is_free;
        $newPrice = array_key_exists('price', $data) ? (int) $data['price'] : (int) $watchface->price;
        $nextPaid = (! $newIsFree && $newPrice > 0);
        if (! $isAdmin && ($currentPaid || $nextPaid || $discountFieldsTouched)) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($user)) {
                return $offerError;
            }
        }

        // Проверка: если скидка активна, запрещаем её изменение, разрешаем только отключение
        $hasActiveDiscount = $watchface->hasActiveDiscount();
        if ($hasActiveDiscount && $discountFieldsTouched) {
            // Проверяем, пытается ли пользователь изменить скидку (а не отключить)
            $isClearingDiscount =
                (! array_key_exists('discount_percent', $data) || $data['discount_percent'] === null) &&
                (! array_key_exists('discount_start_at', $data) || $data['discount_start_at'] === null) &&
                (! array_key_exists('discount_end_at', $data) || $data['discount_end_at'] === null);

            // Проверяем, изменились ли значения скидки по сравнению с текущими (сравниваем календарные даты по МСК)
            $discountValuesChanged = false;
            if (! $isClearingDiscount) {
                $newPercent = array_key_exists('discount_percent', $data) ? (int) $data['discount_percent'] : $watchface->discount_percent;
                $newStart = array_key_exists('discount_start_at', $data)
                    ? $normalizeDiscountDate($data['discount_start_at'])
                    : ($watchface->discount_start_at ? $watchface->discount_start_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null);
                $newEnd = array_key_exists('discount_end_at', $data)
                    ? $normalizeDiscountDate($data['discount_end_at'])
                    : ($watchface->discount_end_at ? $watchface->discount_end_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null);

                $oldStart = $watchface->discount_start_at ? $watchface->discount_start_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null;
                $oldEnd = $watchface->discount_end_at ? $watchface->discount_end_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null;

                $discountValuesChanged =
                    ($newPercent != $watchface->discount_percent) ||
                    ($newStart != $oldStart) ||
                    ($newEnd != $oldEnd);
            }

            // Если значения не менялись, убираем поля скидки, чтобы не трогать активную скидку
            if (! $isClearingDiscount && ! $discountValuesChanged) {
                unset($data['discount_percent'], $data['discount_start_at'], $data['discount_end_at']);
                $discountFieldsTouched = false;
            }

            // Запрещаем только если пользователь действительно изменил значения скидки
            if (! $isClearingDiscount && $discountValuesChanged) {
                // Пытается изменить активную скидку - запрещаем
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'discount' => ['Нельзя изменить активную скидку. Сначала отключите текущую скидку, затем установите новую через 30 дней после отмены.'],
                ]);
            }
        }

        $discountCleared = $discountFieldsTouched
            && (! array_key_exists('discount_percent', $data) || $data['discount_percent'] === null)
            && (! array_key_exists('discount_start_at', $data) || $data['discount_start_at'] === null)
            && (! array_key_exists('discount_end_at', $data) || $data['discount_end_at'] === null);

        // Проверяем, действительно ли изменились значения скидки (для валидации) — только календарные даты МСК
        $discountValuesChangedForValidation = false;
        if ($discountFieldsTouched && ! $discountCleared) {
            $newPercent = array_key_exists('discount_percent', $data)
                ? (int) $data['discount_percent']
                : $watchface->discount_percent;
            $newStart = array_key_exists('discount_start_at', $data)
                ? $normalizeDiscountDate($data['discount_start_at'])
                : ($watchface->discount_start_at ? $watchface->discount_start_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null);
            $newEnd = array_key_exists('discount_end_at', $data)
                ? $normalizeDiscountDate($data['discount_end_at'])
                : ($watchface->discount_end_at ? $watchface->discount_end_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null);

            $oldStart = $watchface->discount_start_at ? $watchface->discount_start_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null;
            $oldEnd = $watchface->discount_end_at ? $watchface->discount_end_at->copy()->setTimezone('Europe/Moscow')->toDateString() : null;

            $discountValuesChangedForValidation =
                ($newPercent != $watchface->discount_percent) ||
                ($newStart != $oldStart) ||
                ($newEnd != $oldEnd);

            // Те же календарные даты — не считаем скидку «тронутой», чтобы не блокировать обновление циферблата
            if (! $discountValuesChangedForValidation) {
                unset($data['discount_percent'], $data['discount_start_at'], $data['discount_end_at']);
                $discountFieldsTouched = false;
            }
        }

        // Валидация скидки - только если это новая скидка или значения действительно изменились
        if ($discountFieldsTouched && (! $watchface->discount_percent || $discountValuesChangedForValidation || $discountCleared)) {
            $this->validateDiscount($watchface, $data, $data['price'] ?? $watchface->price);
        }

        // Вычисляем discount_price из discount_percent
        if (isset($data['discount_percent'])) {
            $discountPercent = (int) $data['discount_percent'];
            $regularPrice = (int) ($data['price'] ?? $watchface->price);
            $data['discount_price'] = (int) round($regularPrice * (1 - $discountPercent / 100));
            // Сохраняем discount_percent в данных для обновления
            $data['discount_percent'] = $discountPercent;
            $discountFieldsTouched = true;
        } elseif ($discountCleared) {
            // При отмене скидки очищаем все поля скидки
            if ($watchface->discount_end_at) {
                $data['last_discount_end_at'] = $watchface->discount_end_at;
            }
            $data['discount_price'] = null;
            $data['discount_percent'] = null;
            $data['discount_start_at'] = null;
            $data['discount_end_at'] = null;
        }

        // Проверяем, действительно ли изменилась скидка (новые значения отличаются от текущих)
        $discountActuallyChanged = false;
        if ($discountFieldsTouched && ! $discountCleared) {
            $newDiscountPercent = $data['discount_percent'] ?? $watchface->discount_percent;
            $newDiscountStart = array_key_exists('discount_start_at', $data)
                ? $normalizeDiscountDate($data['discount_start_at'])
                : ($watchface->discount_start_at?->copy()->setTimezone('Europe/Moscow')->toDateString());
            $newDiscountEnd = array_key_exists('discount_end_at', $data)
                ? $normalizeDiscountDate($data['discount_end_at'])
                : ($watchface->discount_end_at?->copy()->setTimezone('Europe/Moscow')->toDateString());

            $oldDiscountStart = $watchface->discount_start_at?->copy()->setTimezone('Europe/Moscow')->toDateString();
            $oldDiscountEnd = $watchface->discount_end_at?->copy()->setTimezone('Europe/Moscow')->toDateString();

            $discountActuallyChanged =
                ($newDiscountPercent != $watchface->discount_percent) ||
                ($newDiscountStart != $oldDiscountStart) ||
                ($newDiscountEnd != $oldDiscountEnd);

            // Сбрасываем discount_notified_at только если параметры скидки реально изменились
            // и старая скидка ещё не была активна (новая или запланированная).
            if ($discountActuallyChanged && ! $hasActiveDiscount) {
                $data['discount_notified_at'] = null;
            }
        }

        // Проверка прав на публикацию платных приложений (если цена меняется)
        if (array_key_exists('price', $data) || array_key_exists('is_free', $data)) {
            $price = array_key_exists('price', $data) ? (int) $data['price'] : (int) $watchface->price;
            $isFree = array_key_exists('is_free', $data) ? (bool) $data['is_free'] : (bool) $watchface->is_free;

            if (! $watchface->is_free && $isFree) {
                return response()->json([
                    'message' => 'Платный циферблат нельзя сделать бесплатным.',
                ], 422);
            }

            if (! $isFree && $price < 50) {
                return response()->json([
                    'message' => 'Цена циферблата должна быть не менее 50 рублей.',
                ], 422);
            }

            if (! $isFree && ! $isAdmin) {
                // Проверяем наличие платежных данных (подтверждение администратором больше не требуется)
                $hasPaymentDetails = ! empty($user->payment_details) && is_array($user->payment_details) && count($user->payment_details) > 0;
                if (! $hasPaymentDetails) {
                    return response()->json([
                        'error' => 'Необходимо указать платежные данные',
                        'message' => 'Для публикации платных приложений необходимо указать платежные данные в профиле.',
                    ], 403);
                }
            }
        }

        $this->normalizeDiscountDatesMoscow($data);

        $updated = $this->service->update($watchface, $data);

        if (array_key_exists('animated_icon', $data)) {
            $this->invalidatePreviewCache();
        }

        if (array_key_exists('animated_icon', $data) || $discountCleared || ($discountFieldsTouched && $discountActuallyChanged) || array_key_exists('price', $data) || array_key_exists('price_currency', $data) || array_key_exists('countries', $data)) {
            CatalogCache::bump();
        }

        if (array_key_exists('categories', $data)) {
            $watchface->categories()->sync($data['categories'] ?? []);
        }

        // Логика отправки уведомлений о скидках:
        // 1. Если скидка ставится на сегодня - активируется сразу и уведомления отправляются сразу
        // 2. Если скидка на другое число - активируется в 00:00 МСК и уведомления отправятся через cron
        // 3. Уже активные скидки не отправляются повторно (проверка discount_notified_at)

        if ($updated->status === 'published' && $updated->discount_notified_at === null && $updated->discount_price > 0) {
            // Проверяем, начинается ли скидка сегодня по московскому времени
            $nowMoscow = now('Europe/Moscow');
            $discountStartsTodayMoscow = false;

            if ($updated->discount_start_at) {
                $startDateMoscow = $updated->discount_start_at->copy()->setTimezone('Europe/Moscow');
                $startDateOnly = $startDateMoscow->format('Y-m-d');
                $todayMoscow = $nowMoscow->format('Y-m-d');
                $discountStartsTodayMoscow = ($startDateOnly === $todayMoscow);
            }

            // Если скидка начинается сегодня по МСК и активна — в очередь (не блокируем сохранение)
            if ($discountStartsTodayMoscow && $updated->hasActiveDiscount()) {
                NotifyDiscountWatchfaceJob::dispatch($updated->id);
            }
            // Если скидка на другое число - команда cron отправит уведомление в 00:00 МСК
        }

        return response()->json([
            'success' => true,
            'watchface' => $updated->load('categories', 'files', 'translations', 'countries', 'prices'),
        ]);
    }

    /**
     * Удаление watchface (с отвязкой категорий и файлов)
     */
    public function destroy(Request $request, $id)
    {
        $watchface = Watchface::with('files')->findOrFail($id);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        if ($this->service->hasUserInteractions($watchface)) {
            return response()->json([
                'error' => 'cannot_delete_watchface',
                'message' => 'Циферблат уже скачивали или покупали — удалить его нельзя.',
            ], 422);
        }

        // удаляем связанные файлы и uploads
        foreach ($watchface->files as $file) {
            $upload = Upload::find($file->upload_id);
            if ($upload && $upload->path) {
                Storage::delete($upload->path);
                $upload->delete();
            }
            $file->delete();
        }

        $watchface->categories()->detach();
        $this->service->delete($watchface);

        return response()->json(['success' => true]);
    }

    /**
     * Публикация watchface
     */
    public function publish(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);
        $user = $request->user();
        $isAdmin = $this->isAdmin($user);

        if (! $this->canManageWatchface($watchface, $user)) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }

        if (! $isAdmin && $user->developer_banned_at) {
            return response()->json([
                'error' => 'Аккаунт заблокирован',
                'message' => 'Заблокированные разработчики не могут публиковать циферблаты.',
            ], 403);
        }

        if (! $isAdmin && ! $user->developer_verified_by_admin) {
            return response()->json([
                'error' => 'Аккаунт не подтвержден',
                'message' => 'Ваш аккаунт разработчика еще не подтвержден администратором.',
            ], 403);
        }

        if ($watchface->banned_at) {
            return response()->json([
                'error' => 'Циферблат заблокирован',
                'message' => $watchface->banned_reason ?? 'Обратитесь в поддержку для разблокировки',
            ], 422);
        }

        if (! $isAdmin && $watchface->status !== 'published') {
            [$publishLimit, $publishRemaining, $publishSuspended] = $this->getPublishLimitInfo($user->id);

            if ($publishSuspended) {
                return response()->json([
                    'error' => 'Публикация приостановлена',
                    'message' => 'По некоторым причинам, публикация циферблатов приостановлена администратором. Просим прощения за неудобства!',
                ], 403);
            }

            if ($publishLimit > 0 && $publishRemaining <= 0) {
                return response()->json([
                    'error' => 'Лимит публикаций исчерпан',
                    'message' => 'Вы исчерпали лимит публикаций на сегодня. Попробуйте завтра.',
                ], 429);
            }
        }

        // КРИТИЧНО: Проверяем наличие валидного WFF файла перед публикацией
        $wffFile = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'wff')
            ->where('validation_status', 'valid')
            ->whereNotNull('validation_token')
            ->first();

        if (! $wffFile) {
            // Проверяем, есть ли вообще WFF файлы
            $hasWff = WatchfaceFile::where('watchface_id', $watchface->id)
                ->where('type', 'wff')
                ->exists();

            if (! $hasWff) {
                return response()->json([
                    'error' => 'WFF файл отсутствует',
                    'message' => 'Для публикации циферблата необходимо загрузить валидный WFF файл. Пожалуйста, загрузите файл циферблата на странице редактирования.',
                ], 422);
            }

            // Есть WFF файл, но он не валиден
            $invalidWff = WatchfaceFile::where('watchface_id', $watchface->id)
                ->where('type', 'wff')
                ->where('validation_status', '!=', 'valid')
                ->first();

            $errorMessage = 'WFF файл не прошел валидацию. ';
            if ($invalidWff && ! empty($invalidWff->validation_errors)) {
                $errors = is_array($invalidWff->validation_errors)
                    ? $invalidWff->validation_errors
                    : [];
                $errorMessage .= 'Ошибки: '.implode(', ', array_slice($errors, 0, 3));
            } else {
                $errorMessage .= 'Пожалуйста, перезагрузите файл циферблата для повторной валидации.';
            }

            return response()->json([
                'error' => 'WFF файл не валиден',
                'message' => $errorMessage,
            ], 422);
        }

        if (! $isAdmin && $watchface->price > 0) {
            $hasPaymentDetails = ! empty($user->payment_details) && is_array($user->payment_details) && count($user->payment_details) > 0;
            if (! $hasPaymentDetails) {
                return response()->json([
                    'error' => 'Необходимо указать платежные данные',
                    'message' => 'Для публикации платных приложений необходимо указать платежные данные в профиле.',
                ], 403);
            }

            if (! $user->payment_approved_by_admin) {
                return response()->json([
                    'error' => 'Платежные данные не подтверждены',
                    'message' => 'Дождитесь подтверждения платежной информации администратором.',
                ], 403);
            }
        }

        // Проверяем, был ли циферблат уже опубликован
        $wasPublished = $watchface->status === 'published';
        $wasNotified = $watchface->first_published_at !== null;

        $wasRestoredStub = $watchface->restored_at !== null;
        $updated = $this->service->publish($watchface);

        if ($wasRestoredStub || ! $wasPublished) {
            CatalogCache::bump();
        }

        // Уведомления (Telegram/MAX/подписчики) — в очередь, чтобы публикация не ждала Bot API
        if (! $wasPublished && $updated->status === 'published' && ! $wasNotified) {
            $updated->forceFill(['first_published_at' => now()])->save();
            NotifyNewWatchfaceJob::dispatch($updated->id);
        }

        // Уведомления о скидках отправляются только через метод update(),
        // чтобы избежать дублирования при публикации циферблата со скидкой

        return response()->json([
            'success' => true,
            'watchface' => $updated->load('categories', 'files'),
        ]);
    }

    /**
     * Снятие watchface с публикации
     */
    public function unpublish(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        $updated = $this->service->unpublish($watchface);

        return response()->json([
            'success' => true,
            'watchface' => $updated->load('categories', 'files'),
        ]);
    }

    /**
     * Отправить уведомление о новой версии циферблата пользователям (покупки/установки).
     * Кнопка «Уведомить о новой версии» на странице редактирования.
     */
    public function notifyUpdate(Request $request, $id)
    {
        $watchface = Watchface::findOrFail($id);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        $this->notificationService->notifyWatchfaceUpdate($watchface);

        return response()->json([
            'success' => true,
            'watchface' => $watchface->fresh()->load(['files.upload', 'categories']),
        ]);
    }

    private function getPublishLimitInfo(int $developerId): array
    {
        $limit = (int) AppSetting::getValue(self::PUBLISH_LIMIT_SETTING, 0);
        if ($limit <= 0) {
            return [$limit, 0, true];
        }

        $startOfDay = now()->startOfDay();
        $endOfDay = now()->endOfDay();

        $publishedToday = Watchface::where('developer_id', $developerId)
            ->whereNotNull('first_published_at')
            ->whereBetween('first_published_at', [$startOfDay, $endOfDay])
            ->count();

        $remaining = max(0, $limit - $publishedToday);

        return [$limit, $remaining, false];
    }

    /**
     * Удалить файл (icon/banner/screenshot/apk/wff/preview_video) у watchface
     * c удалением upload-записи и физического файла
     */
    public function deleteFile(Request $request, $watchfaceId, $fileId)
    {
        $watchface = Watchface::with('files')->findOrFail($watchfaceId);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }
        if (! $this->isAdmin($request->user()) && ! $watchface->is_free && $watchface->price > 0) {
            if ($offerError = $this->ensureDeveloperAcceptedCurrentOffer($request->user())) {
                return $offerError;
            }
        }

        $file = $watchface->files()->where('id', $fileId)->first();

        if (! $file) {
            return response()->json([
                'error' => 'File not found',
                'message' => 'Файл не найден',
            ], 404);
        }

        // Нельзя удалить последний файл пакета (apk/wff) — должен оставаться хотя бы один
        if (in_array($file->type, ['apk', 'wff'], true)) {
            $packageCount = $watchface->files()
                ->whereIn('type', ['apk', 'wff'])
                ->count();
            if ($packageCount <= 1) {
                return response()->json([
                    'error' => 'Cannot delete last package',
                    'message' => 'Должен оставаться хотя бы один файл циферблата (WFF/APK). Загрузите новый файл перед удалением текущего.',
                ], 422);
            }
        }

        // Если удаляем пакет (apk/wff), удаляем "пару" файлов с тем же upload_id,
        // чтобы не было ситуации "удалил один — появился второй" в Dev Console.
        // Это актуально, потому что мы создаём legacy APK из WFF и WFF из APK, используя один upload_id.
        $filesToDelete = collect([$file]);
        if (in_array($file->type, ['apk', 'wff'], true)) {
            $filesToDelete = WatchfaceFile::where('watchface_id', $watchface->id)
                ->where('upload_id', $file->upload_id)
                ->whereIn('type', ['apk', 'wff'])
                ->get();
        }

        // Удаляем нормализации (для WFF)
        $wffFileIds = $filesToDelete->where('type', 'wff')->pluck('id')->all();
        if (! empty($wffFileIds)) {
            WatchfaceFileNormalization::whereIn('watchface_file_id', $wffFileIds)->delete();
        }

        // Удаляем записи файлов
        foreach ($filesToDelete as $f) {
            $f->delete();
        }

        // Удаляем upload и физические файлы (если upload ещё используется другими типами - не трогаем)
        $stillUsed = WatchfaceFile::where('upload_id', $file->upload_id)->exists();
        if (! $stillUsed) {
            $upload = Upload::find($file->upload_id);
            if ($upload) {
                // Сначала пытаемся удалить по явному пути (если есть), иначе удаляем по uploads/<filename>
                if (! empty($upload->path)) {
                    Storage::delete($upload->path);
                }
                if (! empty($upload->filename)) {
                    Storage::disk('public')->delete([
                        'uploads/'.$upload->filename,
                        $upload->filename,
                    ]);
                }
                if (! empty($upload->optimized_filename)) {
                    Storage::disk('public')->delete(['uploads/'.$upload->optimized_filename, $upload->optimized_filename]);
                }
                if (! empty($upload->thumbnail_filename)) {
                    Storage::disk('public')->delete(['uploads/'.$upload->thumbnail_filename, $upload->thumbnail_filename]);
                }
                $upload->delete();
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'File removed successfully',
        ]);
    }

    /**
     * Заменить файл (icon/banner/screenshot/apk/wff/preview_video) новым upload_id
     * с удалением старого файла
     */
    public function replaceFile(Request $request, $watchfaceId, $fileId)
    {
        $data = $request->validate([
            'upload_id' => 'required|integer|exists:uploads,id',
            'type' => 'nullable|in:icon,banner,screenshot,watch_screenshot,aod_screenshot,apk,wff,preview_video',
        ]);

        $watchface = Watchface::with('files')->findOrFail($watchfaceId);

        if (! $this->canManageWatchface($watchface, $request->user())) {
            return response()->json([
                'error' => 'Forbidden',
                'message' => 'Доступ запрещен',
            ], 403);
        }

        $file = $watchface->files()->where('id', $fileId)->first();

        if (! $file) {
            return response()->json([
                'error' => 'File not found',
                'message' => 'Файл не найден',
            ], 404);
        }

        if (($data['type'] ?? $file->type) === 'push_notification') {
            $this->validatePushUpload($request, (int) $data['upload_id']);
            if ((int) $file->upload_id === (int) $data['upload_id']) {
                return response()->json(['success' => true, 'file' => $file]);
            }
        }

        // удаляем старый upload-файл
        $oldUpload = Upload::find($file->upload_id);
        if ($oldUpload && $oldUpload->path) {
            Storage::delete($oldUpload->path);
            $oldUpload->delete();
        }

        // привязываем новый upload
        $oldUploadId = $file->upload_id;
        $file->upload_id = $data['upload_id'];

        if (! empty($data['type'])) {
            $file->type = $data['type'];
        }

        \Log::info('WatchfaceController::replaceFile - file replaced', [
            'watchface_id' => $watchfaceId,
            'file_id' => $fileId,
            'old_upload_id' => $oldUploadId,
            'new_upload_id' => $data['upload_id'],
            'file_type' => $file->type,
        ]);

        $file->save();

        // Для wff/apk (если apk оказывается wff) запускаем повторную валидацию/нормализацию, чтобы при загрузке сразу подготовить файл
        if (($file->type === 'wff') || ($file->type === 'apk')) {
            \Log::info('WatchfaceController::replaceFile - triggering revalidation', [
                'watchface_id' => $watchfaceId,
                'file_id' => $fileId,
                'file_type' => $file->type,
                'upload_id' => $data['upload_id'],
            ]);

            try {
                app(\App\Services\WatchfaceService::class)->revalidateReplacedFile($watchface, $file);
                // после повторной валидации обновим модель для ответа
                $file->refresh();

                \Log::info('WatchfaceController::replaceFile - revalidation completed', [
                    'watchface_id' => $watchfaceId,
                    'file_id' => $fileId,
                    'validation_status' => $file->validation_status,
                    'has_token' => ! empty($file->validation_token),
                ]);
            } catch (\Throwable $e) {
                \Log::error('WatchfaceController::replaceFile - revalidation failed', [
                    'watchface_id' => $watchfaceId,
                    'file_id' => $fileId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'file' => $file->fresh()->load('upload'),
        ]);
    }

    /**
     * Даты скидки из формы (только день) сохраняем как начало/конец календарного дня по Москве,
     * чтобы окончание совпадало с ожиданием «включительно до этого дня» и сброс в БД срабатывал в нужный момент.
     */
    private function normalizeDiscountDatesMoscow(array &$data): void
    {
        $tz = 'Europe/Moscow';
        if (array_key_exists('discount_start_at', $data) && $data['discount_start_at'] !== null && $data['discount_start_at'] !== '') {
            $data['discount_start_at'] = \Carbon\Carbon::parse($data['discount_start_at'], $tz)->setTimezone($tz)->startOfDay();
        }
        if (array_key_exists('discount_end_at', $data) && $data['discount_end_at'] !== null && $data['discount_end_at'] !== '') {
            $data['discount_end_at'] = \Carbon\Carbon::parse($data['discount_end_at'], $tz)->setTimezone($tz)->endOfDay();
        }
    }

    /**
     * Валидация скидки
     */
    private function validateDiscount(?Watchface $watchface, array $data, int $regularPrice)
    {
        // Если скидка не указана, пропускаем валидацию
        if (! isset($data['discount_percent']) && ! isset($data['discount_start_at']) && ! isset($data['discount_end_at'])) {
            return;
        }

        // Все поля обязательны для скидки
        if (! isset($data['discount_percent']) || ! isset($data['discount_start_at']) || ! isset($data['discount_end_at'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount' => ['Для установки скидки необходимо указать процент скидки, дату начала и дату окончания.'],
            ]);
        }

        $discountPercent = (int) $data['discount_percent'];

        // Проверка: процент скидки от 1 до 99
        if ($discountPercent < 1 || $discountPercent > 99) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount_percent' => ['Процент скидки должен быть от 1 до 99.'],
            ]);
        }

        // Вычисляем цену со скидкой
        $discountPrice = (int) round($regularPrice * (1 - $discountPercent / 100));

        // Проверка: минимальная цена со скидкой 15 рублей
        if ($discountPrice < 15) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount' => ['Цена со скидкой не может быть меньше 15 рублей.'],
            ]);
        }

        $tz = 'Europe/Moscow';
        $discountStartDay = \Carbon\Carbon::parse($data['discount_start_at'], $tz)->setTimezone($tz)->startOfDay();
        $discountEndDay = \Carbon\Carbon::parse($data['discount_end_at'], $tz)->setTimezone($tz)->startOfDay();
        $nowMoscow = \Carbon\Carbon::now($tz);

        // Проверка: дата начала должна быть сегодня или в будущем
        // Если скидка уже активна и дата начала не изменилась, пропускаем эту проверку
        $isActiveDiscount = $watchface && $watchface->hasActiveDiscount();
        $oldStartDay = $watchface?->discount_start_at
            ? $watchface->discount_start_at->copy()->setTimezone($tz)->toDateString()
            : null;
        $startDateUnchanged = $isActiveDiscount && $oldStartDay === $discountStartDay->toDateString();

        // Разрешаем вчера, если скидка уже активна и дата начала была вчера
        $allowYesterday = $isActiveDiscount && $oldStartDay === $discountStartDay->toDateString()
            && $oldStartDay === $nowMoscow->copy()->subDay()->toDateString();

        // Проверяем дату начала только если она изменилась или это новая скидка
        if (
            ! $startDateUnchanged
            && $discountStartDay->lt($nowMoscow->copy()->startOfDay())
            && ! $allowYesterday
        ) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount_start_at' => ['Дата начала скидки должна быть сегодня или в будущем.'],
            ]);
        }

        // Проверка: дата окончания должна быть после даты начала
        if ($discountEndDay->lte($discountStartDay)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount_end_at' => ['Дата окончания скидки должна быть после даты начала.'],
            ]);
        }

        // Проверка: длительность скидки от 1 до 7 дней (по календарным дням МСК)
        $durationDays = $discountStartDay->diffInDays($discountEndDay, false);
        if ($durationDays < 1 || $durationDays > 7) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'discount_end_at' => ['Скидка может действовать от 1 до 7 дней.'],
            ]);
        }

        // Кулдаун 30 дней — только при установке новой скидки (не при сохранении уже действующей/запланированной).
        // Нельзя брать текущий discount_end_at как «последнюю» — иначе нельзя обновить циферблат со скидкой.
        if ($watchface && ! $watchface->hasUpcomingOrActiveDiscount()) {
            $lastDiscountEndAt = $watchface->last_discount_end_at;

            if ($lastDiscountEndAt) {
                $daysSinceLastDiscount = $lastDiscountEndAt->copy()->setTimezone($tz)->startOfDay()
                    ->diffInDays($nowMoscow->copy()->startOfDay());

                if ($daysSinceLastDiscount < 30) {
                    $daysRemaining = 30 - $daysSinceLastDiscount;
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'discount' => ["Скидку можно устанавливать не чаще одного раза в 30 дней после окончания или отмены предыдущей скидки. С момента окончания/отмены последней скидки прошло {$daysSinceLastDiscount} дней. Следующую скидку можно установить через {$daysRemaining} дней."],
                    ]);
                }
            }
        }
    }

    private function ensureDeveloperAcceptedCurrentOffer(User $user): ?\Illuminate\Http\JsonResponse
    {
        if ($this->isAdmin($user)) {
            return null;
        }

        $activeOffer = DeveloperOfferDocument::query()
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();

        if (! $activeOffer) {
            return null;
        }

        $accepted = DeveloperOfferAcceptance::query()
            ->where('user_id', $user->id)
            ->where('developer_offer_document_id', $activeOffer->id)
            ->exists();

        if ($accepted) {
            return null;
        }

        return response()->json([
            'error' => 'offer_not_accepted',
            'message' => 'Для работы с платными циферблатами и скидками необходимо принять актуальную оферту в консоли разработчика.',
            'required_offer_version' => $activeOffer->version,
        ], 403);
    }

    private function localizationValidationRules(): array
    {
        $locales = implode(',', WatchfaceLocale::SUPPORTED);

        return [
            'translations' => 'nullable|array',
            'translations.*' => 'array',
            'translations.*.title' => 'nullable|string|max:255',
            'translations.*.description' => 'nullable|string',
            'translations.*.locale' => 'nullable|in:'.$locales,
            'countries' => 'nullable|array',
            'countries.*' => ['string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
        ];
    }

    private function applyConvertedStorePrices(array &$data, ?Watchface $watchface = null): ?\Illuminate\Http\JsonResponse
    {
        $isFree = array_key_exists('is_free', $data)
            ? (bool) $data['is_free']
            : (bool) ($watchface?->is_free ?? false);

        if ($isFree) {
            $data['price'] = 0;
            $data['price_input'] = 0;
            $data['price_usd'] = 0;
            $data['price_eur'] = 0;
            $data['price_currency'] = WatchfacePricing::DEFAULT_CURRENCY;

            return null;
        }

        $priceTouched = array_key_exists('price', $data) || array_key_exists('price_currency', $data);
        if (! $priceTouched && $watchface) {
            return null;
        }

        $currency = WatchfacePricing::normalizeCurrency(
            $data['price_currency'] ?? $watchface?->price_currency ?? WatchfacePricing::DEFAULT_CURRENCY
        ) ?: WatchfacePricing::DEFAULT_CURRENCY;

        if (! WatchfacePricing::isStoreCurrency($currency)) {
            return response()->json([
                'message' => 'Цену можно указать только в рублях, долларах США или евро.',
            ], 422);
        }

        $amount = array_key_exists('price', $data)
            ? (float) $data['price']
            : (float) ($watchface?->price_input ?? $watchface?->price ?? 0);

        if ($amount <= 0) {
            return response()->json([
                'message' => 'Цена должна быть положительным числом.',
            ], 422);
        }

        $min = WatchfacePricing::minPrice($currency);
        if ($amount < $min) {
            return response()->json([
                'message' => "Минимальная цена для {$currency} — {$min}.",
            ], 422);
        }

        $converted = WatchfacePricing::convertInput($amount, $currency);
        if ($converted['price'] < 50) {
            return response()->json([
                'message' => 'После конвертации цена должна быть не менее 50 рублей.',
            ], 422);
        }

        $data['price'] = $converted['price'];
        $data['price_input'] = $converted['price_input'];
        $data['price_usd'] = $converted['price_usd'];
        $data['price_eur'] = $converted['price_eur'];
        $data['price_currency'] = $converted['price_currency'];

        return null;
    }

    private function applyDefaultLocalizedFields(array &$data): void
    {
        $translations = $data['translations'] ?? [];
        if (! is_array($translations) || $translations === []) {
            return;
        }

        $preferred = null;
        $countryCodes = is_array($data['countries'] ?? null) ? $data['countries'] : [];
        foreach (WatchfaceLocale::requiredLocalesForCountries($countryCodes) as $locale) {
            $row = $translations[$locale] ?? null;
            if (is_array($row) && ! empty($row['title'])) {
                $preferred = $row;
                break;
            }
        }

        if (! is_array($preferred)) {
            $preferred = $translations[WatchfaceLocale::DEFAULT] ?? null;
        }
        if (! is_array($preferred)) {
            foreach ($translations as $row) {
                if (is_array($row) && ! empty($row['title'])) {
                    $preferred = $row;
                    break;
                }
            }
        }

        if (! is_array($preferred)) {
            return;
        }

        if (! empty($preferred['title'])) {
            $data['title'] = $preferred['title'];
        }
        if (array_key_exists('description', $preferred)) {
            $data['description'] = $preferred['description'];
        }
    }

    private function validateRequiredTranslations(array $data, ?Watchface $watchface = null): ?\Illuminate\Http\JsonResponse
    {
        if (! array_key_exists('countries', $data) && ! array_key_exists('translations', $data) && $watchface) {
            return null;
        }

        if (array_key_exists('countries', $data) && is_array($data['countries'])) {
            $codes = $data['countries'];
        } elseif ($watchface) {
            $watchface->loadMissing('countries');
            $codes = $watchface->countries->pluck('country_code')->all();
        } else {
            $codes = WatchfaceLocale::defaultCountryCodes();
        }

        $translations = is_array($data['translations'] ?? null) ? $data['translations'] : [];
        if ($watchface && ! array_key_exists('translations', $data)) {
            $watchface->loadMissing('translations');
            foreach ($watchface->translations as $row) {
                $translations[$row->locale] = [
                    'title' => $row->title,
                    'description' => $row->description,
                ];
            }
        }

        $labels = [
            'ru' => 'русском',
            'en' => 'английском',
            'de' => 'немецком',
            'it' => 'итальянском',
            'es' => 'испанском',
            'fr' => 'французском',
        ];

        foreach (WatchfaceLocale::requiredLocalesForCountries($codes) as $locale) {
            $row = is_array($translations[$locale] ?? null) ? $translations[$locale] : [];
            $title = trim((string) ($row['title'] ?? ''));
            $description = trim((string) ($row['description'] ?? ''));
            if ($title === '' || $description === '') {
                $label = $labels[$locale] ?? $locale;

                return response()->json([
                    'message' => "Для выбранных стран нужно заполнить название и описание на {$label} языке.",
                ], 422);
            }
        }

        return null;
    }

    private function canManageWatchface(Watchface $watchface, ?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return (int) $watchface->developer_id === (int) $user->id || $this->isAdmin($user);
    }

    private function isAdmin(?User $user): bool
    {
        return $user ? $user->hasAnyRole(['admin']) : false;
    }
}
