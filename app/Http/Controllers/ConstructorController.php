<?php

namespace App\Http\Controllers;

use App\Models\ConstructorWork;
use App\Models\Upload;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Services\WatchfaceConstructorCompilerService;
use App\Support\WatchfaceLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ConstructorController extends Controller
{
    /**
     * GET /api/constructor/works
     */
    public function index(Request $request, WatchfaceConstructorCompilerService $compiler): JsonResponse
    {
        $works = ConstructorWork::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('updated_at')
            ->get();

        // Лениво сгенерировать / мигрировать превью на эталон 10:08:36 (v7).
        // Клиентские снимки с fixed time (ctor_preview_client_v2) не трогаем.
        foreach ($works as $work) {
            if (! is_array($work->design)) {
                continue;
            }
            $url = (string) ($work->preview_url ?? '');
            $isCurrent = str_contains($url, 'ctor_preview_v7_')
                || str_contains($url, 'ctor_preview_client_v2');
            $previewPath = parse_url($url, PHP_URL_PATH);
            $missingLocalPreview = is_string($previewPath)
                && str_starts_with($previewPath, '/storage/uploads/')
                && ! Storage::disk('public')->exists('uploads/'.basename(rawurldecode($previewPath)));
            if (! $isCurrent || $missingLocalPreview) {
                $this->refreshWorkPreview(
                    $work,
                    $this->normalizeDesign($work->design, $request->user(), enforceVipPolicy: false),
                    $compiler
                );
                $work->refresh();
            }
        }

        return response()->json([
            'items' => $works->map(fn (ConstructorWork $work) => $this->formatWork($work, user: $request->user()))->values(),
        ]);
    }

    /**
     * POST /api/constructor/works
     * Создать новую работу.
     */
    public function store(Request $request, WatchfaceConstructorCompilerService $compiler): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'design' => ['required', 'array'],
            'preview_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $design = $this->normalizeDesign($data['design'], $request->user());
        if ($response = $this->vipRequiredResponseIfNeeded($design, $request->user())) {
            return $response;
        }
        $work = ConstructorWork::create([
            'user_id' => $request->user()->id,
            'name' => $data['name'],
            'design' => $design,
            'preview_url' => $data['preview_url'] ?? null,
        ]);

        if (empty($work->preview_url)) {
            $this->refreshWorkPreview($work, $design, $compiler);
        }

        return response()->json([
            'message' => 'Работа сохранена',
            'item' => $this->formatWork($work->fresh(), user: $request->user()),
        ], 201);
    }

    /**
     * PUT /api/constructor/works/{id}
     * Обновить существующую работу.
     */
    public function update(Request $request, int $id, WatchfaceConstructorCompilerService $compiler): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'design' => ['required', 'array'],
            'preview_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $work = ConstructorWork::query()
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $work) {
            return response()->json(['error' => 'not_found', 'message' => 'Работа не найдена'], 404);
        }

        $baseline = is_array($work->design) ? $work->design : [];
        $design = $this->normalizeDesign($data['design'], $request->user(), $baseline);
        if ($response = $this->vipRequiredResponseIfNeeded($design, $request->user())) {
            return $response;
        }
        $work->name = $data['name'];
        $work->design = $design;
        if (array_key_exists('preview_url', $data) && ! empty($data['preview_url'])) {
            $work->preview_url = $data['preview_url'];
        }
        $work->save();

        // Всегда обновляем превью по актуальному дизайну (если клиент не прислал своё)
        if (empty($data['preview_url'])) {
            $this->refreshWorkPreview($work, $design, $compiler);
        }

        return response()->json([
            'message' => 'Работа сохранена',
            'item' => $this->formatWork($work->fresh(), user: $request->user()),
        ]);
    }

    /**
     * GET /api/constructor/works/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $work = ConstructorWork::query()
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $work) {
            return response()->json(['error' => 'not_found', 'message' => 'Работа не найдена'], 404);
        }

        return response()->json(['item' => $this->formatWork($work, includeDesign: true, user: $request->user())]);
    }

    /**
     * DELETE /api/constructor/works/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $work = ConstructorWork::query()
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $work) {
            return response()->json(['error' => 'not_found', 'message' => 'Работа не найдена'], 404);
        }

        $work->delete();

        return response()->json([
            'success' => true,
            'message' => 'Работа удалена',
        ]);
    }

    /**
     * POST /api/constructor/works/{id}/compile
     * Компиляция дизайна в WFF/APK и привязка приватного циферблата.
     */
    public function compile(
        Request $request,
        int $id,
        WatchfaceConstructorCompilerService $compiler
    ): JsonResponse {
        $work = ConstructorWork::query()
            ->where('id', $id)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $work) {
            return response()->json(['error' => 'not_found', 'message' => 'Работа не найдена'], 404);
        }

        $design = is_array($work->design) ? $work->design : [];
        $design['name'] = $work->name;
        $design = $this->normalizeDesign($design, $request->user(), enforceVipPolicy: false);

        if (! $request->user()->isVip() && $this->designRequiresActiveVipToCompile($design, $request->user())) {
            return $this->vipRequiredJsonResponse();
        }

        $configPath = 'watchface-constructor/builds/user_'.$work->user_id.'_'.$work->id.'.json';
        Storage::disk('local')->put($configPath, json_encode($design, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $template = WatchfaceFile::query()
            ->with(['normalizedUpload', 'upload', 'watchface'])
            ->whereIn('type', ['wff', 'apk'])
            ->where(function ($q) {
                $q->whereDoesntHave('watchface', fn ($w) => $w->where('is_constructor_work', true))
                    ->orWhereNull('watchface_id');
            })
            ->orderByRaw("CASE WHEN validation_status = 'valid' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->first();

        // Fallback: любой валидный WFF, если «чистых» шаблонов нет
        if (! $template) {
            $template = WatchfaceFile::query()
                ->with(['normalizedUpload', 'upload'])
                ->whereIn('type', ['wff', 'apk'])
                ->orderByRaw("CASE WHEN validation_status = 'valid' THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->first();
        }

        if (! $template) {
            return response()->json([
                'success' => false,
                'message' => 'Не найден шаблонный циферблат (WFF/APK) в базе. Сначала загрузите хотя бы один рабочий файл циферблата.',
            ], 422);
        }

        $sourceUpload = $template->normalizedUpload ?: $template->upload;
        if (! $sourceUpload) {
            return response()->json([
                'success' => false,
                'message' => 'У выбранного шаблонного циферблата отсутствует файл загрузки.',
            ], 422);
        }

        $sourcePath = Storage::disk('public')->path('uploads/'.$sourceUpload->filename);
        if (! is_file($sourcePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Файл шаблонного циферблата не найден на диске.',
            ], 422);
        }

        $compiled = $compiler->compile($design, (string) $work->name, $sourcePath);
        if (! (bool) ($compiled['success'] ?? false)) {
            $errors = $compiled['errors'] ?? [];

            return response()->json([
                'success' => false,
                'message' => 'Не удалось собрать APK из дизайна конструктора.',
                'errors' => is_array($errors) ? $errors : [],
            ], 500);
        }

        $compiledApkPath = (string) ($compiled['apk_path'] ?? '');
        $binary = $compiledApkPath !== '' ? @file_get_contents($compiledApkPath) : false;
        if ($binary === false) {
            return response()->json([
                'success' => false,
                'message' => 'Сборка завершилась, но не удалось прочитать итоговый APK.',
            ], 500);
        }

        $safeName = preg_replace('/[^a-z0-9_-]/i', '_', $work->name) ?: 'constructor';
        $buildStamp = date('Ymd_His');
        $apkFilename = $buildStamp.'_user_'.$work->user_id.'_work_'.$work->id.'_'.$safeName.'.apk';
        $publicPath = 'uploads/'.$apkFilename;

        Storage::disk('public')->put($publicPath, $binary);

        $upload = Upload::create([
            'filename' => $apkFilename,
            'original_name' => $safeName.'.apk',
            'mime' => 'application/vnd.android.package-archive',
            'size' => strlen($binary),
            'user_id' => $request->user()->id,
        ]);

        $watchface = $this->ensurePrivateWatchface($work, $upload);

        $work->compiled_upload_id = $upload->id;
        $work->watchface_id = $watchface->id;
        $work->save();

        $downloadUrl = url('/storage/'.$publicPath);

        $packageFile = WatchfaceFile::query()
            ->where('watchface_id', $watchface->id)
            ->whereIn('type', ['apk', 'wff'])
            ->orderByDesc('id')
            ->first();

        $validationStatus = $packageFile?->validation_status;
        $validationToken = $packageFile?->validation_token;
        if ($validationStatus !== 'valid' || empty($validationToken)) {
            return response()->json([
                'success' => false,
                'message' => 'WFF не прошёл валидацию для установки.',
                'watchface_id' => $watchface->id,
                'watchface_slug' => $watchface->slug,
                'validation_status' => $validationStatus,
                'errors' => is_array($packageFile?->validation_errors) ? $packageFile->validation_errors : [],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Циферблат собран и готов к установке.',
            'config_path' => $configPath,
            'wff_filename' => $apkFilename,
            'wff_url' => $downloadUrl,
            'upload_id' => $upload->id,
            'watchface_id' => $watchface->id,
            'watchface_slug' => $watchface->slug,
            'validation_status' => $validationStatus,
            'validation_token' => $validationToken,
            'work' => $this->formatWork($work->fresh(), user: $request->user()),
            'compile_used_resources' => $compiled['used_resources'] ?? [],
        ]);
    }

    private function ensurePrivateWatchface(ConstructorWork $work, Upload $upload): Watchface
    {
        $user = $work->user;
        $title = $work->name ?: 'Мой циферблат';

        if ($work->watchface_id) {
            $watchface = Watchface::find($work->watchface_id);
            if ($watchface && (int) $watchface->developer_id === (int) $work->user_id) {
                $watchface->title = $title;
                $watchface->is_free = true;
                $watchface->price = 0;
                $watchface->status = 'draft';
                $watchface->is_constructor_work = true;
                $watchface->save();
            } else {
                $watchface = null;
            }
        } else {
            $watchface = null;
        }

        if (! $watchface) {
            $slugBase = 'ctor-'.$work->user_id.'-'.$work->id;
            $slug = $slugBase;
            $i = 1;
            while (Watchface::where('slug', $slug)->exists()) {
                $slug = $slugBase.'-'.$i;
                $i++;
            }

            $watchface = Watchface::create([
                'developer_id' => $work->user_id,
                'title' => $title,
                'slug' => $slug,
                'description' => 'Циферблат из конструктора WatchApps',
                'price' => 0,
                'is_free' => true,
                'type' => 'watchface',
                'status' => 'draft',
                'is_constructor_work' => true,
            ]);
            $watchface->translations()->create([
                'locale' => 'ru',
                'title' => $title,
                'description' => 'Циферблат из конструктора WatchApps',
            ]);
            foreach (WatchfaceLocale::defaultCountryCodes() as $countryCode) {
                $watchface->countries()->create([
                    'country_code' => $countryCode,
                ]);
            }
        }

        // Заменяем/добавляем WFF (сборка конструктора — code-less APK / WFF-контейнер)
        $existingFile = WatchfaceFile::query()
            ->where('watchface_id', $watchface->id)
            ->whereIn('type', ['apk', 'wff'])
            ->orderByDesc('id')
            ->first();

        if ($existingFile) {
            $existingFile->upload_id = $upload->id;
            $existingFile->type = 'wff';
            $existingFile->validation_status = 'pending';
            $existingFile->validation_token = null;
            $existingFile->normalized_upload_id = null;
            $existingFile->validated_at = null;
            $existingFile->validation_errors = null;
            $existingFile->validation_warnings = null;
            $existingFile->validation_report = null;
            $existingFile->save();
            $packageFile = $existingFile;
        } else {
            $packageFile = WatchfaceFile::create([
                'watchface_id' => $watchface->id,
                'upload_id' => $upload->id,
                'type' => 'wff',
                'sort_order' => 0,
                'validation_status' => 'pending',
            ]);
        }

        // Удаляем дублирующие apk/wff записи, оставляем один актуальный WFF
        WatchfaceFile::query()
            ->where('watchface_id', $watchface->id)
            ->whereIn('type', ['apk', 'wff'])
            ->where('id', '!=', $packageFile->id)
            ->delete();

        // Синхронная нормализация/валидация — без токена Watch Face Push не установит циферблат
        try {
            app(\App\Services\WatchfaceService::class)->revalidateReplacedFile($watchface, $packageFile->fresh());
            $packageFile->refresh();
        } catch (\Throwable $e) {
            \Log::error('constructor compile: WFF revalidation failed', [
                'watchface_id' => $watchface->id,
                'file_id' => $packageFile->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $watchface->fresh(['files']);
    }

    private function formatWork(ConstructorWork $work, bool $includeDesign = false, ?User $user = null): array
    {
        $item = [
            'id' => $work->id,
            'name' => $work->name,
            'preview_url' => $work->preview_url,
            'watchface_id' => $work->watchface_id,
            'compiled_upload_id' => $work->compiled_upload_id,
            'updated_at' => optional($work->updated_at)?->toIso8601String(),
            'created_at' => optional($work->created_at)?->toIso8601String(),
        ];

        if ($includeDesign) {
            $owner = $user ?? $work->user;
            $item['design'] = $this->normalizeDesign(
                is_array($work->design) ? $work->design : [],
                $owner,
                enforceVipPolicy: false
            );
        }

        return $item;
    }

    /**
     * Сохраняет PNG-превью дизайна и пишет preview_url у работы.
     */
    private function refreshWorkPreview(
        ConstructorWork $work,
        array $design,
        WatchfaceConstructorCompilerService $compiler
    ): void {
        try {
            $png = $compiler->renderPreviewPng($design, 450);
            if ($png === null || $png === '') {
                return;
            }
            $filename = 'ctor_preview_v7_'.$work->user_id.'_'.$work->id.'_'.time().'.png';
            Storage::disk('public')->put('uploads/'.$filename, $png);
            $work->preview_url = url('/storage/uploads/'.$filename);
            $work->save();
        } catch (\Throwable $e) {
            \Log::warning('constructor preview generation failed', [
                'work_id' => $work->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Kotlin Serialization падает на null для non-null String (customImageUrl и т.п.).
     * Нормализуем null → "" во всех строковых полях слоёв.
     *
     * VIP-политика ($enforceVipPolicy):
     * - create (без baseline): без VIP — только бесплатные лимиты;
     * - update (с baseline): без VIP — можно сохранить уже купленные VIP-фичи
     *   (grandfather), но нельзя нарастить сверх baseline / бесплатного лимита;
     * - VIP-пресеты каталога (PNG стрелок и т.п.) без подписки можно примерять
     *   в превью редактора, но сохранить/собрать нельзя, пока URL не ∈ vipEntitledImageUrls
     *   (или нет активного VIP);
     * - чтение / compile (enforceVipPolicy=false): не трогаем VIP-фичи, только
     *   абсолютные потолки VIP (защита от мусора).
     *
     * @param  array<string, mixed>|null  $baseline  сохранённый дизайн при update
     */
    private function normalizeDesign(
        array $design,
        ?User $user = null,
        ?array $baseline = null,
        bool $enforceVipPolicy = true
    ): array {
        $stringKeys = ['id', 'name', 'value', 'color', 'trackColor', 'customImageUrl', 'style', 'type', 'icon', 'layout', 'dataType', 'fontFamily', 'fontStyle', 'textAlign', 'shape', 'direction', 'timeFormat', 'dateFormat', 'hourFormat', 'textSource', 'textContent'];

        $normalizeLayer = function ($layer) use ($stringKeys) {
            if (! is_array($layer)) {
                return $layer;
            }
            foreach ($stringKeys as $key) {
                if (array_key_exists($key, $layer) && $layer[$key] === null) {
                    $layer[$key] = '';
                }
            }

            return $layer;
        };

        foreach (['backgrounds', 'indicesLayers', 'progressBars', 'shapes', 'icons', 'complications', 'handHours', 'handMinutes', 'handSeconds', 'handOthers', 'widgets'] as $group) {
            if (! isset($design[$group]) || ! is_array($design[$group])) {
                continue;
            }
            $design[$group] = array_map($normalizeLayer, $design[$group]);
        }

        if (isset($design['complications']) && is_array($design['complications'])) {
            foreach ($design['complications'] as $i => $comp) {
                if (! is_array($comp)) {
                    continue;
                }
                foreach (['icon', 'title', 'text'] as $partKey) {
                    if (isset($comp[$partKey]) && is_array($comp[$partKey])) {
                        $design['complications'][$i][$partKey] = $normalizeLayer($comp[$partKey]);
                    }
                }
            }
        }

        if (isset($design['name']) && $design['name'] === null) {
            $design['name'] = '';
        }

        if (! $enforceVipPolicy) {
            return $this->clampAbsoluteVipCaps($design);
        }

        return $this->applyVipFeaturePolicy($design, $user, $baseline);
    }

    /**
     * Абсолютные потолки тарифа VIP (на случай мусорных данных).
     *
     * @param  array<string, mixed>  $design
     * @return array<string, mixed>
     */
    private function clampAbsoluteVipCaps(array $design): array
    {
        $design = $this->limitProgressBars($design, 8);
        $design = $this->limitIndicesLayers($design, 6);
        $design = $this->limitTextWidgets($design, 10);
        $design = $this->limitStyleOptions($design, 'backgroundStyleOptions', 'defaultBackgroundStyleId', 5);
        $design = $this->limitStyleOptions($design, 'indicesStyleOptions', 'defaultIndicesStyleId', 5);
        $design = $this->limitHandsStyleOptions($design, 4);

        return $this->limitComplications($design, 6);
    }

    /**
     * Лимиты VIP при сохранении: grandfather для уже сохранённых фич.
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, mixed>
     */
    private function applyVipFeaturePolicy(array $design, ?User $user, ?array $baseline): array
    {
        $isVip = $user !== null && $user->isVip();
        $design = $this->clampAbsoluteVipCaps($design);

        if ($isVip) {
            return $this->applyVipEntitledImageUrls($design, $user, $baseline);
        }

        $baseCount = static function (?array $base, string $key): int {
            return (isset($base[$key]) && is_array($base[$key])) ? count($base[$key]) : 0;
        };

        // Без VIP: нельзя нарастить сверх max(бесплатный лимит, уже сохранённое).
        $design = $this->limitProgressBars($design, max(2, $baseCount($baseline, 'progressBars')));
        $design = $this->limitIndicesLayers($design, max(3, $baseCount($baseline, 'indicesLayers')));
        $design = $this->limitTextWidgets($design, max(6, $this->countTextWidgets($baseline ?? [])));
        $design = $this->limitComplications($design, max(1, $baseCount($baseline, 'complications')));
        $design = $this->limitStyleOptions(
            $design,
            'backgroundStyleOptions',
            'defaultBackgroundStyleId',
            $baseCount($baseline, 'backgroundStyleOptions')
        );
        $design = $this->limitStyleOptions(
            $design,
            'indicesStyleOptions',
            'defaultIndicesStyleId',
            $baseCount($baseline, 'indicesStyleOptions')
        );
        $design = $this->limitHandsStyleOptions($design, $baseCount($baseline, 'handsStyleOptions'));
        $design = $this->applyVipEntitledImageUrls($design, $user, $baseline);
        $design = $this->applyVipBuiltInFontPolicy($design, $baseline);
        $design = $this->applyVipProgressSecondsPolicy($design, $baseline);

        return $design;
    }

    /**
     * @param  array<string, mixed>  $design
     */
    private function countTextWidgets(array $design): int
    {
        if (! isset($design['widgets']) || ! is_array($design['widgets'])) {
            return 0;
        }
        $n = 0;
        foreach ($design['widgets'] as $w) {
            if (! is_array($w)) {
                continue;
            }
            $type = strtolower(trim((string) ($w['type'] ?? 'text')));
            $id = (string) ($w['id'] ?? '');
            if ($type === 'text' || str_starts_with($id, 'widget_text_')) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Обрезает список опций стилей (фон / индексы) до $max.
     *
     * @param  array<string, mixed>  $design
     * @return array<string, mixed>
     */
    private function limitStyleOptions(array $design, string $optionsKey, string $defaultKey, int $max): array
    {
        $max = max(0, $max);

        if (! isset($design[$optionsKey]) || ! is_array($design[$optionsKey])) {
            if ($max === 0) {
                $design[$optionsKey] = [];
                $design[$defaultKey] = '';
            }

            return $design;
        }

        $design[$optionsKey] = array_values(array_slice($design[$optionsKey], 0, $max));
        if ($design[$optionsKey] === []) {
            $design[$defaultKey] = '';
        } else {
            $allowed = [];
            foreach ($design[$optionsKey] as $opt) {
                if (is_array($opt) && isset($opt['id'])) {
                    $allowed[(string) $opt['id']] = true;
                }
            }
            $defaultId = (string) ($design[$defaultKey] ?? '');
            if ($defaultId === '' || ! isset($allowed[$defaultId])) {
                $first = $design[$optionsKey][0] ?? null;
                $design[$defaultKey] = is_array($first) ? (string) ($first['id'] ?? '') : '';
            }
        }

        return $design;
    }

    /**
     * URL VIP-пресетов, уже разрешённых для сборки без активной подписки (grandfather).
     * При активном VIP список расширяется текущими gated URL.
     * Без VIP клиент не может сам расширить список — берём только из baseline.
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, mixed>
     */
    private function applyVipEntitledImageUrls(array $design, ?User $user, ?array $baseline): array
    {
        $isVip = $user !== null && $user->isVip();
        $baselineEntitled = $this->normalizeUrlList($baseline['vipEntitledImageUrls'] ?? null);

        // Старые работы без поля: один раз фиксируем уже сохранённые URL как оплаченные
        // (только если пользователь когда-то имел VIP).
        if (
            $baselineEntitled === []
            && is_array($baseline)
            && $user !== null
            && $user->vip_expires_at !== null
        ) {
            $baselineEntitled = $this->collectVipGatedImageUrls($baseline);
        }

        if ($isVip) {
            $design['vipEntitledImageUrls'] = array_values(array_unique(array_merge(
                $baselineEntitled,
                $this->collectVipGatedImageUrls($design),
                $this->vipFontEntitlementTokens($design)
            )));

            return $design;
        }

        // Без VIP: не даём расширить entitlement с клиента.
        $design['vipEntitledImageUrls'] = $baselineEntitled;

        return $design;
    }

    /**
     * Без активного VIP нельзя сохранить или собрать дизайн с новыми VIP-пресетами.
     * Уже оплаченные URL (vipEntitledImageUrls) и старые работы бывших VIP — можно.
     *
     * @param  array<string, mixed>  $design
     */
    private function designRequiresActiveVipToCompile(array $design, User $user): bool
    {
        $used = array_values(array_unique(array_merge(
            $this->collectVipGatedImageUrls($design),
            $this->vipFontEntitlementTokens($design)
        )));
        if ($used === []) {
            return false;
        }

        $entitled = $this->normalizeUrlList($design['vipEntitledImageUrls'] ?? null);

        // Старые работы до появления vipEntitledImageUrls: если пользователь когда-то
        // имел VIP (есть vip_expires_at), считаем текущие URL оплаченными.
        if ($entitled === [] && $user->vip_expires_at !== null) {
            return false;
        }

        foreach ($used as $url) {
            if (! in_array($url, $entitled, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $design
     */
    private function vipRequiredResponseIfNeeded(array $design, User $user): ?JsonResponse
    {
        if ($user->isVip() || ! $this->designRequiresActiveVipToCompile($design, $user)) {
            return null;
        }

        return $this->vipRequiredJsonResponse();
    }

    private function vipRequiredJsonResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'vip_required',
            'message' => 'В циферблате есть VIP-материалы. Чтобы сохранить или установить его на часы, уберите VIP-ассеты из дизайна или оформите подписку VIP.',
        ], 422);
    }

    /**
     * Токены entitlement для встроенных VIP-шрифтов: font:dseg, font:caveat.
     *
     * @param  array<string, mixed>  $design
     * @return list<string>
     */
    private function vipFontEntitlementTokens(array $design): array
    {
        return array_map(
            static fn (string $id): string => 'font:'.$id,
            $this->collectVipBuiltInFonts($design)
        );
    }

    /**
     * @param  array<string, mixed>  $design
     * @return list<string>
     */
    private function collectVipGatedImageUrls(array $design): array
    {
        $urls = [];
        $collectGroup = static function (mixed $group) use (&$urls): void {
            if (! is_array($group)) {
                return;
            }
            foreach ($group as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $url = trim((string) ($item['customImageUrl'] ?? ''));
                if ($url !== '') {
                    $urls[$url] = true;
                }
            }
        };

        foreach (['handHours', 'handMinutes', 'handSeconds', 'handOthers'] as $key) {
            $collectGroup($design[$key] ?? null);
        }
        if (isset($design['aod']) && is_array($design['aod'])) {
            foreach (['handHours', 'handMinutes', 'handOthers'] as $key) {
                $collectGroup($design['aod'][$key] ?? null);
            }
        }

        return array_keys($urls);
    }

    /**
     * Без VIP нельзя поставить встроенные VIP-шрифты (dseg / caveat),
     * если их ещё не было в сохранённой работе (grandfather).
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, mixed>
     */
    private function applyVipBuiltInFontPolicy(array $design, ?array $baseline): array
    {
        $allowed = $this->collectVipBuiltInFonts($baseline ?? []);

        return $this->stripDisallowedVipBuiltInFonts($design, $allowed);
    }

    /**
     * Без VIP нельзя выбрать dataType=seconds у прогрессбара,
     * если этого ещё не было у того же id в сохранённой работе (grandfather).
     *
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>|null  $baseline
     * @return array<string, mixed>
     */
    private function applyVipProgressSecondsPolicy(array $design, ?array $baseline): array
    {
        $allowedIds = [];
        $collect = static function (mixed $bars) use (&$allowedIds): void {
            if (! is_array($bars)) {
                return;
            }
            foreach ($bars as $bar) {
                if (! is_array($bar)) {
                    continue;
                }
                $type = strtolower(trim((string) ($bar['dataType'] ?? '')));
                if ($type !== 'seconds') {
                    continue;
                }
                $id = trim((string) ($bar['id'] ?? ''));
                if ($id !== '') {
                    $allowedIds[$id] = true;
                }
            }
        };
        $collect($baseline['progressBars'] ?? null);
        if (isset($baseline['aod']) && is_array($baseline['aod'])) {
            $collect($baseline['aod']['progressBars'] ?? null);
        }

        $strip = static function (mixed $bars) use ($allowedIds): mixed {
            if (! is_array($bars)) {
                return $bars;
            }
            foreach ($bars as $i => $bar) {
                if (! is_array($bar)) {
                    continue;
                }
                $type = strtolower(trim((string) ($bar['dataType'] ?? '')));
                if ($type !== 'seconds') {
                    continue;
                }
                $id = trim((string) ($bar['id'] ?? ''));
                if ($id === '' || ! isset($allowedIds[$id])) {
                    $bars[$i]['dataType'] = 'steps';
                }
            }

            return $bars;
        };

        if (isset($design['progressBars'])) {
            $design['progressBars'] = $strip($design['progressBars']);
        }
        if (isset($design['aod']) && is_array($design['aod']) && isset($design['aod']['progressBars'])) {
            $design['aod']['progressBars'] = $strip($design['aod']['progressBars']);
        }

        return $design;
    }

    /** @return list<string> */
    private function vipBuiltInFontIds(): array
    {
        return ['dseg', 'caveat'];
    }

    /**
     * @param  array<string, mixed>  $design
     * @return list<string>
     */
    private function collectVipBuiltInFonts(array $design): array
    {
        $vip = array_fill_keys($this->vipBuiltInFontIds(), true);
        $found = [];

        $scanWidgets = static function (mixed $widgets) use (&$found, $vip): void {
            if (! is_array($widgets)) {
                return;
            }
            foreach ($widgets as $w) {
                if (! is_array($w)) {
                    continue;
                }
                $family = strtolower(trim((string) ($w['fontFamily'] ?? '')));
                if ($family !== '' && isset($vip[$family])) {
                    $found[$family] = true;
                }
            }
        };

        $scanComplications = static function (mixed $comps) use (&$found, $vip): void {
            if (! is_array($comps)) {
                return;
            }
            foreach ($comps as $c) {
                if (! is_array($c)) {
                    continue;
                }
                foreach (['title', 'text'] as $partKey) {
                    $part = is_array($c[$partKey] ?? null) ? $c[$partKey] : [];
                    $family = strtolower(trim((string) ($part['fontFamily'] ?? '')));
                    if ($family !== '' && isset($vip[$family])) {
                        $found[$family] = true;
                    }
                }
            }
        };

        $scanWidgets($design['widgets'] ?? null);
        $scanComplications($design['complications'] ?? null);
        if (isset($design['aod']) && is_array($design['aod'])) {
            $scanWidgets($design['aod']['widgets'] ?? null);
            $scanComplications($design['aod']['complications'] ?? null);
        }

        return array_keys($found);
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  list<string>  $allowed
     * @return array<string, mixed>
     */
    private function stripDisallowedVipBuiltInFonts(array $design, array $allowed): array
    {
        $allowedMap = array_fill_keys($allowed, true);
        $vip = array_fill_keys($this->vipBuiltInFontIds(), true);

        $fixWidget = static function (array $w) use ($allowedMap, $vip): array {
            $family = strtolower(trim((string) ($w['fontFamily'] ?? '')));
            if ($family !== '' && isset($vip[$family]) && ! isset($allowedMap[$family])) {
                $w['fontFamily'] = 'system';
            }

            return $w;
        };

        $fixComp = static function (array $c) use ($allowedMap, $vip): array {
            foreach (['title', 'text'] as $partKey) {
                if (! isset($c[$partKey]) || ! is_array($c[$partKey])) {
                    continue;
                }
                $family = strtolower(trim((string) ($c[$partKey]['fontFamily'] ?? '')));
                if ($family !== '' && isset($vip[$family]) && ! isset($allowedMap[$family])) {
                    $c[$partKey]['fontFamily'] = 'system';
                }
            }

            return $c;
        };

        if (isset($design['widgets']) && is_array($design['widgets'])) {
            $design['widgets'] = array_map(
                static fn ($w) => is_array($w) ? $fixWidget($w) : $w,
                $design['widgets']
            );
        }
        if (isset($design['complications']) && is_array($design['complications'])) {
            $design['complications'] = array_map(
                static fn ($c) => is_array($c) ? $fixComp($c) : $c,
                $design['complications']
            );
        }
        if (isset($design['aod']) && is_array($design['aod'])) {
            if (isset($design['aod']['widgets']) && is_array($design['aod']['widgets'])) {
                $design['aod']['widgets'] = array_map(
                    static fn ($w) => is_array($w) ? $fixWidget($w) : $w,
                    $design['aod']['widgets']
                );
            }
            if (isset($design['aod']['complications']) && is_array($design['aod']['complications'])) {
                $design['aod']['complications'] = array_map(
                    static fn ($c) => is_array($c) ? $fixComp($c) : $c,
                    $design['aod']['complications']
                );
            }
        }

        return $design;
    }

    /**
     * @return list<string>
     */
    private function normalizeUrlList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                continue;
            }
            $url = trim((string) $item);
            if ($url !== '') {
                $out[$url] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * @deprecated больше не используется — VIP-пресеты сохраняются для превью;
     *             сборка ограничивается через vipEntitledImageUrls.
     */
    private function restrictNewCatalogHandImages(array $design, ?array $baseline): array
    {
        return $design;
    }

    /**
     * @deprecated больше не используется — см. applyVipFeaturePolicy
     */
    private function clearCatalogHandImages(array $design): array
    {
        return $design;
    }

    /**
     * Обрезает progressBars (и AOD) до $max.
     */
    private function limitProgressBars(array $design, int $max): array
    {
        $max = max(1, $max);

        if (isset($design['progressBars']) && is_array($design['progressBars'])) {
            $design['progressBars'] = array_values(array_slice($design['progressBars'], 0, $max));
            $allowed = [];
            foreach ($design['progressBars'] as $bar) {
                if (is_array($bar) && isset($bar['id'])) {
                    $allowed[(string) $bar['id']] = true;
                }
            }
            if (isset($design['layerOrder']) && is_array($design['layerOrder'])) {
                $design['layerOrder'] = array_values(array_filter(
                    $design['layerOrder'],
                    static function ($id) use ($allowed) {
                        $id = (string) $id;

                        return ! str_starts_with($id, 'progress_') || isset($allowed[$id]);
                    }
                ));
            }
        }

        if (isset($design['aod']) && is_array($design['aod'])) {
            if (isset($design['aod']['progressBars']) && is_array($design['aod']['progressBars'])) {
                $design['aod']['progressBars'] = array_values(array_slice($design['aod']['progressBars'], 0, $max));
                $aodAllowed = [];
                foreach ($design['aod']['progressBars'] as $bar) {
                    if (is_array($bar) && isset($bar['id'])) {
                        $aodAllowed[(string) $bar['id']] = true;
                    }
                }
                if (isset($design['aod']['layerOrder']) && is_array($design['aod']['layerOrder'])) {
                    $design['aod']['layerOrder'] = array_values(array_filter(
                        $design['aod']['layerOrder'],
                        static function ($id) use ($aodAllowed) {
                            $id = (string) $id;

                            return ! str_starts_with($id, 'progress_') || isset($aodAllowed[$id]);
                        }
                    ));
                }
            }
        }

        return $design;
    }

    /**
     * Обрезает indicesLayers (и AOD) до $max.
     */
    private function limitIndicesLayers(array $design, int $max): array
    {
        $max = max(1, $max);

        if (isset($design['indicesLayers']) && is_array($design['indicesLayers'])) {
            $design['indicesLayers'] = array_values(array_slice($design['indicesLayers'], 0, $max));
            $allowed = [];
            foreach ($design['indicesLayers'] as $layer) {
                if (is_array($layer) && isset($layer['id'])) {
                    $allowed[(string) $layer['id']] = true;
                }
            }
            if (isset($design['layerOrder']) && is_array($design['layerOrder'])) {
                $design['layerOrder'] = array_values(array_filter(
                    $design['layerOrder'],
                    static function ($id) use ($allowed) {
                        $id = (string) $id;

                        return ! str_starts_with($id, 'indices_') || isset($allowed[$id]);
                    }
                ));
            }
        }

        if (isset($design['aod']) && is_array($design['aod'])) {
            if (isset($design['aod']['indicesLayers']) && is_array($design['aod']['indicesLayers'])) {
                $design['aod']['indicesLayers'] = array_values(array_slice($design['aod']['indicesLayers'], 0, $max));
                $aodAllowed = [];
                foreach ($design['aod']['indicesLayers'] as $layer) {
                    if (is_array($layer) && isset($layer['id'])) {
                        $aodAllowed[(string) $layer['id']] = true;
                    }
                }
                if (isset($design['aod']['layerOrder']) && is_array($design['aod']['layerOrder'])) {
                    $design['aod']['layerOrder'] = array_values(array_filter(
                        $design['aod']['layerOrder'],
                        static function ($id) use ($aodAllowed) {
                            $id = (string) $id;

                            return ! str_starts_with($id, 'indices_') || isset($aodAllowed[$id]);
                        }
                    ));
                }
            }
        }

        return $design;
    }

    /**
     * Обрезает complications до $max.
     */
    private function limitComplications(array $design, int $max): array
    {
        $max = max(0, $max);

        if (! isset($design['complications']) || ! is_array($design['complications'])) {
            return $design;
        }

        $design['complications'] = array_values(array_slice($design['complications'], 0, $max));
        $allowed = [];
        foreach ($design['complications'] as $comp) {
            if (is_array($comp) && isset($comp['id'])) {
                $allowed[(string) $comp['id']] = true;
            }
        }
        if (isset($design['layerOrder']) && is_array($design['layerOrder'])) {
            $design['layerOrder'] = array_values(array_filter(
                $design['layerOrder'],
                static function ($id) use ($allowed) {
                    $id = (string) $id;

                    return ! preg_match('/^complication_\\d+$/', $id) || isset($allowed[$id]);
                }
            ));
        }

        return $design;
    }

    /**
     * Обрезает наборы стилей стрелок до $max (0 = очистить).
     */
    private function limitHandsStyleOptions(array $design, int $max): array
    {
        $max = max(0, $max);

        if (! isset($design['handsStyleOptions']) || ! is_array($design['handsStyleOptions'])) {
            if ($max === 0) {
                $design['handsStyleOptions'] = [];
                $design['defaultHandsStyleId'] = '';
            }

            return $design;
        }

        $design['handsStyleOptions'] = array_values(array_slice($design['handsStyleOptions'], 0, $max));
        if ($design['handsStyleOptions'] === []) {
            $design['defaultHandsStyleId'] = '';
        } else {
            $allowed = [];
            foreach ($design['handsStyleOptions'] as $opt) {
                if (is_array($opt) && isset($opt['id'])) {
                    $allowed[(string) $opt['id']] = true;
                }
            }
            $defaultId = (string) ($design['defaultHandsStyleId'] ?? '');
            if ($defaultId === '' || ! isset($allowed[$defaultId])) {
                $first = $design['handsStyleOptions'][0] ?? null;
                $design['defaultHandsStyleId'] = is_array($first) ? (string) ($first['id'] ?? '') : '';
            }
        }

        return $design;
    }

    /**
     * Обрезает текстовые виджеты до $max.
     */
    private function limitTextWidgets(array $design, int $max): array
    {
        $max = max(0, $max);

        if (! isset($design['widgets']) || ! is_array($design['widgets'])) {
            return $design;
        }

        $textWidgets = [];
        $otherWidgets = [];
        foreach ($design['widgets'] as $widget) {
            if (! is_array($widget)) {
                continue;
            }
            if (($widget['type'] ?? '') === 'text') {
                $textWidgets[] = $widget;
            } else {
                $otherWidgets[] = $widget;
            }
        }

        $textWidgets = array_values(array_slice($textWidgets, 0, $max));
        $allowed = [];
        foreach ($textWidgets as $widget) {
            if (isset($widget['id'])) {
                $allowed[(string) $widget['id']] = true;
            }
        }

        $design['widgets'] = array_merge($otherWidgets, $textWidgets);

        if (isset($design['layerOrder']) && is_array($design['layerOrder'])) {
            $design['layerOrder'] = array_values(array_filter(
                $design['layerOrder'],
                static function ($id) use ($allowed) {
                    $id = (string) $id;

                    return ! str_starts_with($id, 'widget_text_') || isset($allowed[$id]);
                }
            ));
        }

        return $design;
    }
}
