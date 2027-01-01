<?php

namespace App\Http\Controllers;

use App\Jobs\SendBannerActivationNotificationsJob;
use App\Jobs\SendBannerApplicationsOpenNotificationsJob;
use App\Models\Banner;
use App\Models\Watchface;
use App\Services\BannerFormatter;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminBannerController extends Controller
{
    public function __construct(
        private BannerFormatter $formatter,
        private NotificationService $notificationService
    ) {}

    public function index()
    {
        $banners = Banner::orderBy('slot')->orderBy('sort_order')->get();

        return response()->json([
            'data' => $banners->map(fn (Banner $banner) => $this->formatter->format($banner, forPublic: false)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'alpha_dash', Rule::unique('banners', 'slug')],
            'slot' => ['required', Rule::in(Banner::SLOTS)],
            'image_url' => ['nullable', 'string', 'max:1024'],
            'is_active' => ['nullable', 'boolean'],
            'shuffle_daily' => ['nullable', 'boolean'],
            'accepts_applications' => ['nullable', 'boolean'],
            'applications_until' => ['nullable', 'date', 'after_or_equal:today'],
            'applications_per_developer' => ['nullable', 'integer', 'min:1', 'max:100'],
            'application_terms' => ['nullable', 'string', 'max:2000'],
            'applications_min_discount_percent' => ['nullable', 'integer', 'min:1', 'max:99'],
            'applications_min_discount_days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'applications_price_stable_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            'applications_price_locked_since' => ['nullable', 'date'],
            'notify_developers_on_applications' => ['nullable', 'boolean'],
            'notify_push_on_activate' => ['nullable', 'boolean'],
            'notify_email_on_activate' => ['nullable', 'boolean'],
            'notify_telegram_on_activate' => ['nullable', 'boolean'],
            'notify_max_on_activate' => ['nullable', 'boolean'],
        ]);

        $slug = $data['slug'] ?? Str::slug($data['title']);
        $slug = $this->ensureUniqueSlug($slug);

        $sortOrder = (int) Banner::max('sort_order') + 1;

        $banner = Banner::create([
            'title' => $data['title'],
            'slug' => $slug,
            'slot' => $data['slot'],
            'image_url' => $data['image_url'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'shuffle_daily' => $data['shuffle_daily'] ?? false,
            'accepts_applications' => $data['accepts_applications'] ?? false,
            'applications_until' => $this->applicationsUntilValue($data),
            'applications_per_developer' => $this->applicationsPerDeveloperValue($data),
            'application_terms' => $this->applicationTermsValue($data),
            'applications_min_discount_percent' => $this->minDiscountValue($data),
            'applications_min_discount_days' => $this->minDiscountDaysValue($data),
            'applications_price_stable_hours' => $this->priceStableHoursValue($data),
            'applications_price_locked_since' => $this->priceLockedSinceValue($data),
            'notify_developers_on_applications' => $this->notifyDevelopersValue($data),
            'sort_order' => $sortOrder,
            'notify_push_on_activate' => $data['notify_push_on_activate'] ?? true,
            'notify_email_on_activate' => $data['notify_email_on_activate'] ?? true,
            'notify_telegram_on_activate' => $data['notify_telegram_on_activate'] ?? true,
            'notify_max_on_activate' => $data['notify_max_on_activate'] ?? true,
        ]);

        $this->bumpBannerCache();

        if ($banner->is_active) {
            SendBannerActivationNotificationsJob::dispatch($banner->id);
        }

        if ($banner->accepts_applications && $banner->notify_developers_on_applications) {
            SendBannerApplicationsOpenNotificationsJob::dispatch($banner->id);
        }

        return response()->json([
            'success' => true,
            'banner' => $this->formatter->format($banner, forPublic: false),
        ], 201);
    }

    public function update(Request $request, Banner $banner)
    {
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'alpha_dash', Rule::unique('banners', 'slug')->ignore($banner->id)],
            'slot' => ['sometimes', 'required', Rule::in(Banner::SLOTS)],
            'image_url' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'shuffle_daily' => ['sometimes', 'boolean'],
            'accepts_applications' => ['sometimes', 'boolean'],
            'applications_until' => ['sometimes', 'nullable', 'date'],
            'applications_per_developer' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'application_terms' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'applications_min_discount_percent' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:99'],
            'applications_min_discount_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:30'],
            'applications_price_stable_hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:720'],
            'applications_price_locked_since' => ['sometimes', 'nullable', 'date'],
            'notify_developers_on_applications' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'required', 'integer'],
            'notify_push_on_activate' => ['sometimes', 'boolean'],
            'notify_email_on_activate' => ['sometimes', 'boolean'],
            'notify_telegram_on_activate' => ['sometimes', 'boolean'],
            'notify_max_on_activate' => ['sometimes', 'boolean'],
        ]);

        $payload = [];

        if (array_key_exists('title', $data)) {
            $payload['title'] = $data['title'];
        }

        if (array_key_exists('slug', $data)) {
            $payload['slug'] = $this->ensureUniqueSlug($data['slug'], $banner->id);
        }

        if (array_key_exists('slot', $data)) {
            $payload['slot'] = $data['slot'];
        }

        if (array_key_exists('image_url', $data)) {
            $payload['image_url'] = $data['image_url'];
        }

        if (array_key_exists('is_active', $data)) {
            $payload['is_active'] = $data['is_active'];
        }

        if (array_key_exists('shuffle_daily', $data)) {
            $payload['shuffle_daily'] = $data['shuffle_daily'];
        }

        if (array_key_exists('accepts_applications', $data)) {
            $payload['accepts_applications'] = $data['accepts_applications'];
        }

        if (
            array_key_exists('applications_until', $data)
            || array_key_exists('applications_per_developer', $data)
            || array_key_exists('notify_developers_on_applications', $data)
            || array_key_exists('application_terms', $data)
            || array_key_exists('applications_min_discount_percent', $data)
            || array_key_exists('applications_min_discount_days', $data)
            || array_key_exists('applications_price_stable_hours', $data)
            || array_key_exists('applications_price_locked_since', $data)
            || array_key_exists('accepts_applications', $data)
        ) {
            $accepts = array_key_exists('accepts_applications', $data)
                ? (bool) $data['accepts_applications']
                : (bool) $banner->accepts_applications;
            $merged = array_merge([
                'accepts_applications' => $accepts,
                'applications_until' => $banner->applications_until?->toDateString(),
                'applications_per_developer' => $banner->applications_per_developer,
                'application_terms' => $banner->application_terms,
                'applications_min_discount_percent' => $banner->applications_min_discount_percent,
                'applications_min_discount_days' => $banner->applications_min_discount_days,
                'applications_price_stable_hours' => $banner->applications_price_stable_hours,
                'applications_price_locked_since' => $banner->applications_price_locked_since?->toDateString(),
                'notify_developers_on_applications' => $banner->notify_developers_on_applications,
            ], $data);
            $payload['applications_until'] = $accepts ? $this->applicationsUntilValue($merged) : null;
            $payload['applications_per_developer'] = $accepts ? $this->applicationsPerDeveloperValue($merged) : null;
            $payload['application_terms'] = $accepts ? $this->applicationTermsValue($merged) : null;
            $payload['applications_min_discount_percent'] = $accepts ? $this->minDiscountValue($merged) : null;
            $payload['applications_min_discount_days'] = $accepts ? $this->minDiscountDaysValue($merged) : null;
            $payload['applications_price_stable_hours'] = $accepts ? $this->priceStableHoursValue($merged) : null;
            $payload['applications_price_locked_since'] = $accepts ? $this->priceLockedSinceValue($merged) : null;
            $payload['notify_developers_on_applications'] = $accepts && $this->notifyDevelopersValue($merged);
        }

        if (array_key_exists('sort_order', $data)) {
            $payload['sort_order'] = $data['sort_order'];
        }

        if (array_key_exists('notify_push_on_activate', $data)) {
            $payload['notify_push_on_activate'] = $data['notify_push_on_activate'];
        }

        if (array_key_exists('notify_email_on_activate', $data)) {
            $payload['notify_email_on_activate'] = $data['notify_email_on_activate'];
        }

        if (array_key_exists('notify_telegram_on_activate', $data)) {
            $payload['notify_telegram_on_activate'] = $data['notify_telegram_on_activate'];
        }

        if (array_key_exists('notify_max_on_activate', $data)) {
            $payload['notify_max_on_activate'] = $data['notify_max_on_activate'];
        }

        $wasActive = $banner->is_active;
        $wasOpenNotice = $banner->accepts_applications && $banner->notify_developers_on_applications;

        if (! empty($payload)) {
            $banner->update($payload);
        }

        $this->bumpBannerCache();

        // Ответ формируем до рассылки, чтобы ошибка рассылки не ломала сохранение
        $responseBanner = $this->formatter->format($banner, forPublic: false);

        // При переходе баннера из неактивного в активный — рассылка в фоне (избегаем таймаута 30 сек)
        if ($banner->is_active && ! $wasActive) {
            SendBannerActivationNotificationsJob::dispatch($banner->id);
        }

        if ($banner->accepts_applications && $banner->notify_developers_on_applications && ! $wasOpenNotice) {
            SendBannerApplicationsOpenNotificationsJob::dispatch($banner->id);
        }

        return response()->json([
            'success' => true,
            'banner' => $responseBanner,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applicationsUntilValue(array $data): ?string
    {
        if (empty($data['accepts_applications'])) {
            return null;
        }

        $raw = $data['applications_until'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return \Illuminate\Support\Carbon::parse($raw)->toDateString();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applicationTermsValue(array $data): ?string
    {
        if (empty($data['accepts_applications'])) {
            return null;
        }

        $raw = trim((string) ($data['application_terms'] ?? ''));

        return $raw === '' ? null : $raw;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function minDiscountValue(array $data): ?int
    {
        if (empty($data['accepts_applications'])) {
            return null;
        }

        $raw = $data['applications_min_discount_percent'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function minDiscountDaysValue(array $data): ?int
    {
        if (empty($data['accepts_applications'])) {
            return null;
        }

        $raw = $data['applications_min_discount_days'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function priceStableHoursValue(array $data): ?int
    {
        if (empty($data['accepts_applications'])) {
            return null;
        }

        $raw = $data['applications_price_stable_hours'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function priceLockedSinceValue(array $data): ?string
    {
        if (empty($data['accepts_applications'])) {
            return null;
        }

        $raw = $data['applications_price_locked_since'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return \Illuminate\Support\Carbon::parse($raw)->toDateString();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applicationsPerDeveloperValue(array $data): ?int
    {
        if (empty($data['accepts_applications'])) {
            return null;
        }

        $raw = $data['applications_per_developer'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function notifyDevelopersValue(array $data): bool
    {
        if (empty($data['accepts_applications'])) {
            return false;
        }

        if (! array_key_exists('notify_developers_on_applications', $data)) {
            return true;
        }

        return (bool) $data['notify_developers_on_applications'];
    }

    public function destroy(Banner $banner)
    {
        $banner->delete();

        $this->bumpBannerCache();

        return response()->json(['success' => true]);
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'order' => ['nullable', 'array'],
            'order.*' => ['required', 'integer', 'distinct', 'exists:banners,id'],
            'order_by_slot' => ['nullable', 'array'],
            'order_by_slot.*' => ['required', 'array'],
            'order_by_slot.*.*' => ['required', 'integer', 'distinct', 'exists:banners,id'],
        ]);

        $order = [];

        if (! empty($data['order_by_slot'])) {
            foreach ($data['order_by_slot'] as $slot => $ids) {
                foreach ($ids as $bannerId) {
                    $order[] = ['id' => $bannerId, 'slot' => $slot];
                }
            }
        } elseif (! empty($data['order'])) {
            foreach ($data['order'] as $bannerId) {
                $order[] = ['id' => $bannerId, 'slot' => null];
            }
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Не указан порядок баннеров.',
            ], 422);
        }

        DB::transaction(function () use ($order) {
            $positionBySlot = [];
            foreach ($order as $item) {
                $slot = $item['slot'];
                if (! array_key_exists($slot, $positionBySlot)) {
                    $positionBySlot[$slot] = 0;
                }
                $position = $positionBySlot[$slot];
                Banner::where('id', $item['id'])->update(['sort_order' => $position]);
                $positionBySlot[$slot]++;
            }
        });

        $this->bumpBannerCache();

        $banners = Banner::orderBy('slot')->orderBy('sort_order')->get();

        return response()->json([
            'success' => true,
            'data' => $banners->map(fn (Banner $banner) => $this->formatter->format($banner, forPublic: false)),
        ]);
    }

    public function attachWatchface(Request $request, Banner $banner)
    {
        $data = $request->validate([
            'watchface_id' => ['required', 'integer', 'exists:watchfaces,id'],
        ]);

        $watchface = Watchface::findOrFail($data['watchface_id']);

        $exists = DB::table('banner_watchface')
            ->where('banner_id', $banner->id)
            ->where('watchface_id', $watchface->id)
            ->exists();

        if ($exists) {
            return response()->json([
                'success' => false,
                'message' => 'Циферблат уже добавлен в подборку.',
            ], 422);
        }

        $position = (int) DB::table('banner_watchface')
            ->where('banner_id', $banner->id)
            ->max('position');
        $position = ($position ?? -1) + 1;

        $banner->watchfaces()->attach($watchface->id, ['position' => $position]);

        $this->bumpBannerCache();

        return response()->json([
            'success' => true,
            'banner' => $this->formatter->format($banner, forPublic: false),
        ]);
    }

    public function detachWatchface(Banner $banner, Watchface $watchface)
    {
        $banner->watchfaces()->detach($watchface->id);

        $this->bumpBannerCache();

        return response()->json([
            'success' => true,
            'banner' => $this->formatter->format($banner, forPublic: false),
        ]);
    }

    public function reorderWatchfaces(Request $request, Banner $banner)
    {
        $data = $request->validate([
            'watchface_ids' => ['required', 'array', 'min:1'],
            'watchface_ids.*' => ['required', 'integer', 'distinct', 'exists:watchfaces,id'],
        ]);

        $existingIds = $banner->watchfaces()->pluck('watchfaces.id')->toArray();
        $ids = array_values(array_intersect($data['watchface_ids'], $existingIds));

        if (empty($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'Нет циферблатов для сортировки.',
            ], 422);
        }

        DB::transaction(function () use ($banner, $ids) {
            foreach ($ids as $index => $watchfaceId) {
                DB::table('banner_watchface')
                    ->where('banner_id', $banner->id)
                    ->where('watchface_id', $watchfaceId)
                    ->update(['position' => $index]);
            }
        });

        $this->bumpBannerCache();

        return response()->json([
            'success' => true,
            'banner' => $this->formatter->format($banner, forPublic: false),
        ]);
    }

    private function ensureUniqueSlug(string $slug, ?int $exceptId = null): string
    {
        $baseSlug = Str::slug($slug);
        $current = 0;
        $candidate = $baseSlug;

        while (Banner::where('slug', $candidate)
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->exists()) {
            $current++;
            $candidate = $baseSlug.'-'.$current;
        }

        return $candidate;
    }

    private function bumpBannerCache(): void
    {
        $key = 'banner:version';
        if (! Cache::has($key)) {
            Cache::forever($key, 1);

            return;
        }

        Cache::increment($key);
    }
}
