<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Models\CatalogTransitionEvent;
use App\Models\Category;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AdminCatalogTransitionController extends Controller
{
    /** Окно атрибуции покупки после клика на циферблат (часы). */
    private const PURCHASE_ATTRIBUTION_HOURS = 24;

    /**
     * Статистика переходов по каталогу для админки.
     * GET /api/admin/transitions?period_days=30&platform=web|android|all
     */
    public function index(Request $request)
    {
        $periodDays = (int) $request->query('period_days', 30);
        if (! in_array($periodDays, [7, 30, 90, 365], true)) {
            $periodDays = 30;
        }

        $platform = (string) $request->query('platform', 'all');
        if (! in_array($platform, ['all', 'web', 'android'], true)) {
            $platform = 'all';
        }

        $from = Carbon::now()->subDays($periodDays)->startOfDay();
        $base = $this->eventsQuery($from, $platform);

        $watchfaceClicks = (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_WATCHFACE)->where('event', CatalogTransitionEvent::EVENT_CLICK)->count();
        $attributed = $this->buildAttributedPurchases($from, $platform);
        $purchasesFromClicks = $attributed['sales']->count();
        $conversion = $watchfaceClicks > 0
            ? round($purchasesFromClicks / $watchfaceClicks, 4)
            : 0.0;

        $summary = [
            'watchface_clicks' => $watchfaceClicks,
            'watchface_purchases' => $purchasesFromClicks,
            'watchface_purchase_conversion' => $conversion,
            'purchase_attribution_hours' => self::PURCHASE_ATTRIBUTION_HOURS,
            'banner_clicks' => (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_BANNER)->where('event', CatalogTransitionEvent::EVENT_CLICK)->count(),
            'banner_opens' => (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_BANNER)->where('event', CatalogTransitionEvent::EVENT_OPEN)->count(),
            'category_clicks' => (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_CATEGORY)->where('event', CatalogTransitionEvent::EVENT_CLICK)->count(),
            'category_opens' => (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_CATEGORY)->where('event', CatalogTransitionEvent::EVENT_OPEN)->count(),
            'section_clicks' => (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_CATALOG_SECTION)->where('event', CatalogTransitionEvent::EVENT_CLICK)->count(),
            'section_opens' => (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_CATALOG_SECTION)->where('event', CatalogTransitionEvent::EVENT_OPEN)->count(),
            'app_store_clicks' => (clone $base)->where('target_type', CatalogTransitionEvent::TARGET_APP_STORE)->where('event', CatalogTransitionEvent::EVENT_CLICK)->count(),
            'total' => (clone $base)->count(),
        ];

        $byDayRaw = (clone $base)
            ->selectRaw('DATE(created_at) as day, target_type, event, COUNT(*) as cnt')
            ->groupBy('day', 'target_type', 'event')
            ->get();

        $byDay = [];
        $cursor = $from->clone();
        $today = Carbon::now()->startOfDay();
        while ($cursor <= $today) {
            $day = $cursor->toDateString();
            $byDay[$day] = [
                'day' => $day,
                'watchface_clicks' => 0,
                'watchface_purchases' => 0,
                'banner_clicks' => 0,
                'banner_opens' => 0,
                'category_clicks' => 0,
                'category_opens' => 0,
                'section_clicks' => 0,
                'section_opens' => 0,
                'app_store_clicks' => 0,
            ];
            $cursor->addDay();
        }

        foreach ($byDayRaw as $row) {
            $day = $row->day;
            if (! isset($byDay[$day])) {
                continue;
            }
            $key = $this->metricKey((string) $row->target_type, (string) $row->event);
            if ($key !== null) {
                $byDay[$day][$key] = (int) $row->cnt;
            }
        }

        foreach ($attributed['sales'] as $sale) {
            $day = $sale->paid_at->toDateString();
            if (isset($byDay[$day])) {
                $byDay[$day]['watchface_purchases']++;
            }
        }

        $banners = $this->aggregateByTarget(
            $from,
            $platform,
            CatalogTransitionEvent::TARGET_BANNER,
            fn (array $ids) => Banner::query()->whereIn('id', $ids)->get(['id', 'title', 'slug'])->keyBy('id'),
            fn ($model) => [
                'id' => $model->id,
                'title' => $model->title,
                'slug' => $model->slug,
            ]
        );

        $categories = $this->aggregateByTarget(
            $from,
            $platform,
            CatalogTransitionEvent::TARGET_CATEGORY,
            fn (array $ids) => Category::query()->whereIn('id', $ids)->get(['id', 'name', 'slug'])->keyBy('id'),
            fn ($model) => [
                'id' => $model->id,
                'title' => $model->name,
                'slug' => $model->slug,
            ]
        );

        // Категории, записанные только по slug (без id)
        $categoryKeys = $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_CATEGORY)
            ->whereNull('target_id')
            ->whereNotNull('target_key')
            ->select('target_key')
            ->selectRaw("SUM(CASE WHEN event = 'click' THEN 1 ELSE 0 END) as clicks")
            ->selectRaw("SUM(CASE WHEN event = 'open' THEN 1 ELSE 0 END) as opens")
            ->groupBy('target_key')
            ->get();

        $categoryBySlug = Category::query()
            ->whereIn('slug', $categoryKeys->pluck('target_key')->filter()->all())
            ->get(['id', 'name', 'slug'])
            ->keyBy('slug');

        foreach ($categoryKeys as $row) {
            $slug = (string) $row->target_key;
            $existingIdx = null;
            foreach ($categories as $idx => $item) {
                if (($item['slug'] ?? null) === $slug || (string) ($item['key'] ?? '') === $slug) {
                    $existingIdx = $idx;
                    break;
                }
            }
            $meta = $categoryBySlug->get($slug);
            $payload = [
                'id' => $meta?->id,
                'title' => $meta?->name ?? $slug,
                'slug' => $slug,
                'key' => $slug,
                'clicks' => (int) $row->clicks,
                'opens' => (int) $row->opens,
                'watchface_clicks_from' => 0,
                'purchases_from' => 0,
            ];
            if ($existingIdx !== null) {
                $categories[$existingIdx]['clicks'] += $payload['clicks'];
                $categories[$existingIdx]['opens'] += $payload['opens'];
            } else {
                $categories[] = $payload;
            }
        }

        $sections = $this->aggregateSections($from, $platform);
        $appStore = $this->aggregateAppStore($from, $platform);
        $topWatchfaces = $this->topWatchfaces($from, $platform, $attributed);
        $watchfacesBySource = $this->watchfacesBySource($from, $platform, $attributed);

        $this->ensureSourceEntitiesPresent(
            $banners,
            $attributed,
            CatalogTransitionEvent::SOURCE_BANNER,
            fn (array $ids) => Banner::query()->whereIn('id', $ids)->get(['id', 'title', 'slug'])->keyBy('id'),
            fn ($model) => ['id' => $model->id, 'title' => $model->title, 'slug' => $model->slug]
        );
        $this->ensureSourceEntitiesPresent(
            $categories,
            $attributed,
            CatalogTransitionEvent::SOURCE_CATEGORY,
            fn (array $ids) => Category::query()->whereIn('id', $ids)->get(['id', 'name', 'slug'])->keyBy('id'),
            fn ($model) => ['id' => $model->id, 'title' => $model->name, 'slug' => $model->slug]
        );
        $this->attachWatchfaceClicksFrom($banners, $from, $platform, CatalogTransitionEvent::SOURCE_BANNER, 'id');
        $this->attachWatchfaceClicksFrom($categories, $from, $platform, CatalogTransitionEvent::SOURCE_CATEGORY, 'id');
        $this->attachWatchfaceClicksFromSections($sections, $from, $platform);
        $this->attachPurchasesFrom($banners, $attributed, CatalogTransitionEvent::SOURCE_BANNER, 'id');
        $this->attachPurchasesFrom($categories, $attributed, CatalogTransitionEvent::SOURCE_CATEGORY, 'id');
        $this->attachPurchasesFromSections($sections, $attributed);

        usort($banners, fn ($a, $b) => ($b['purchases_from'] ?? 0) <=> ($a['purchases_from'] ?? 0)
            ?: (($b['clicks'] + $b['opens']) <=> ($a['clicks'] + $a['opens'])));
        usort($categories, fn ($a, $b) => ($b['purchases_from'] ?? 0) <=> ($a['purchases_from'] ?? 0)
            ?: (($b['clicks'] + $b['opens']) <=> ($a['clicks'] + $a['opens'])));
        usort($sections, fn ($a, $b) => ($b['purchases_from'] ?? 0) <=> ($a['purchases_from'] ?? 0)
            ?: (($b['clicks'] + $b['opens']) <=> ($a['clicks'] + $a['opens'])));

        $platformTotals = [
            'web' => CatalogTransitionEvent::query()->where('created_at', '>=', $from)->where('platform', 'web')->count(),
            'android' => CatalogTransitionEvent::query()->where('created_at', '>=', $from)->where('platform', 'android')->count(),
            'all' => CatalogTransitionEvent::query()->where('created_at', '>=', $from)->count(),
        ];

        return response()->json([
            'period_days' => $periodDays,
            'platform' => $platform,
            'platform_totals' => $platformTotals,
            'from' => $from->toIso8601String(),
            'summary' => $summary,
            'by_day' => array_values($byDay),
            'banners' => $banners,
            'categories' => $categories,
            'sections' => $sections,
            'app_store' => $appStore,
            'top_watchfaces' => $topWatchfaces,
            'watchfaces_by_source' => $watchfacesBySource,
        ]);
    }

    private function eventsQuery(Carbon $from, string $platform): Builder
    {
        $query = CatalogTransitionEvent::query()->where('created_at', '>=', $from);
        if ($platform === 'web' || $platform === 'android') {
            $query->where('platform', $platform);
        }

        return $query;
    }

    private function metricKey(string $targetType, string $event): ?string
    {
        return match (true) {
            $targetType === CatalogTransitionEvent::TARGET_WATCHFACE && $event === CatalogTransitionEvent::EVENT_CLICK => 'watchface_clicks',
            $targetType === CatalogTransitionEvent::TARGET_BANNER && $event === CatalogTransitionEvent::EVENT_CLICK => 'banner_clicks',
            $targetType === CatalogTransitionEvent::TARGET_BANNER && $event === CatalogTransitionEvent::EVENT_OPEN => 'banner_opens',
            $targetType === CatalogTransitionEvent::TARGET_CATEGORY && $event === CatalogTransitionEvent::EVENT_CLICK => 'category_clicks',
            $targetType === CatalogTransitionEvent::TARGET_CATEGORY && $event === CatalogTransitionEvent::EVENT_OPEN => 'category_opens',
            $targetType === CatalogTransitionEvent::TARGET_CATALOG_SECTION && $event === CatalogTransitionEvent::EVENT_CLICK => 'section_clicks',
            $targetType === CatalogTransitionEvent::TARGET_CATALOG_SECTION && $event === CatalogTransitionEvent::EVENT_OPEN => 'section_opens',
            $targetType === CatalogTransitionEvent::TARGET_APP_STORE && $event === CatalogTransitionEvent::EVENT_CLICK => 'app_store_clicks',
            default => null,
        };
    }

    /**
     * @param  callable(array<int>): \Illuminate\Support\Collection  $loader
     * @param  callable(object): array  $metaMapper
     * @return list<array<string, mixed>>
     */
    private function aggregateByTarget(Carbon $from, string $platform, string $targetType, callable $loader, callable $metaMapper): array
    {
        $rows = $this->eventsQuery($from, $platform)
            ->where('target_type', $targetType)
            ->whereNotNull('target_id')
            ->select('target_id')
            ->selectRaw("SUM(CASE WHEN event = 'click' THEN 1 ELSE 0 END) as clicks")
            ->selectRaw("SUM(CASE WHEN event = 'open' THEN 1 ELSE 0 END) as opens")
            ->groupBy('target_id')
            ->get();

        $ids = $rows->pluck('target_id')->map(fn ($id) => (int) $id)->all();
        $models = $ids === [] ? collect() : $loader($ids);

        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row->target_id;
            $model = $models->get($id);
            $meta = $model ? $metaMapper($model) : [
                'id' => $id,
                'title' => '#'.$id,
                'slug' => null,
            ];
            $result[] = array_merge($meta, [
                'clicks' => (int) $row->clicks,
                'opens' => (int) $row->opens,
                'watchface_clicks_from' => 0,
                'purchases_from' => 0,
            ]);
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function aggregateSections(Carbon $from, string $platform): array
    {
        $rows = $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_CATALOG_SECTION)
            ->whereNotNull('target_key')
            ->select('target_key')
            ->selectRaw("SUM(CASE WHEN event = 'click' THEN 1 ELSE 0 END) as clicks")
            ->selectRaw("SUM(CASE WHEN event = 'open' THEN 1 ELSE 0 END) as opens")
            ->groupBy('target_key')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $key = (string) $row->target_key;
            $result[] = [
                'key' => $key,
                'title' => CatalogTransitionEvent::SECTION_LABELS[$key] ?? $key,
                'clicks' => (int) $row->clicks,
                'opens' => (int) $row->opens,
                'watchface_clicks_from' => 0,
                'purchases_from' => 0,
            ];
        }

        return $result;
    }

    /**
     * Клики по кнопкам «Скачать в Google Play» (шапка / подвал).
     *
     * @return list<array{key: string, title: string, clicks: int}>
     */
    private function aggregateAppStore(Carbon $from, string $platform): array
    {
        $rows = $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_APP_STORE)
            ->where('event', CatalogTransitionEvent::EVENT_CLICK)
            ->select(DB::raw("COALESCE(target_key, 'unknown') as target_key"))
            ->selectRaw('COUNT(*) as clicks')
            ->groupBy('target_key')
            ->orderByDesc('clicks')
            ->get();

        $byKey = [];
        foreach ($rows as $row) {
            $key = (string) $row->target_key;
            $byKey[$key] = (int) $row->clicks;
        }

        $result = [];
        foreach (['header', 'footer', 'prompt'] as $placement) {
            $result[] = [
                'key' => $placement,
                'title' => CatalogTransitionEvent::APP_STORE_PLACEMENT_LABELS[$placement] ?? $placement,
                'clicks' => (int) ($byKey[$placement] ?? 0),
            ];
            unset($byKey[$placement]);
        }
        foreach ($byKey as $key => $clicks) {
            $result[] = [
                'key' => $key,
                'title' => CatalogTransitionEvent::APP_STORE_PLACEMENT_LABELS[$key] ?? $key,
                'clicks' => $clicks,
            ];
        }

        return $result;
    }

    /**
     * @param  array{sales: Collection<int, object>, by_watchface: array<int, int>, by_source_type: array<string, int>, by_source_id: array<string, array<int, int>>, by_source_key: array<string, array<string, int>}  $attributed
     * @return list<array<string, mixed>>
     */
    private function topWatchfaces(Carbon $from, string $platform, array $attributed, int $limit = 30): array
    {
        $rows = $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_WATCHFACE)
            ->where('event', CatalogTransitionEvent::EVENT_CLICK)
            ->whereNotNull('target_id')
            ->select('target_id')
            ->selectRaw('COUNT(*) as clicks')
            ->groupBy('target_id')
            ->orderByDesc('clicks')
            ->limit($limit)
            ->get();

        $ids = $rows->pluck('target_id')->map(fn ($id) => (int) $id)->all();
        $watchfaces = $ids === []
            ? collect()
            : Watchface::query()
                ->whereIn('id', $ids)
                ->with(['files' => fn ($q) => $q->with('upload')])
                ->get(['id', 'title', 'slug'])
                ->keyBy('id');

        $sourceRows = $ids === []
            ? collect()
            : $this->eventsQuery($from, $platform)
                ->where('target_type', CatalogTransitionEvent::TARGET_WATCHFACE)
                ->where('event', CatalogTransitionEvent::EVENT_CLICK)
                ->whereIn('target_id', $ids)
                ->select(
                    'target_id',
                    DB::raw("COALESCE(source_type, 'unknown') as source_type"),
                    'source_id',
                    'source_key'
                )
                ->selectRaw('COUNT(*) as cnt')
                ->groupBy('target_id', 'source_type', 'source_id', 'source_key')
                ->get();

        $bannerIds = $sourceRows
            ->where('source_type', CatalogTransitionEvent::SOURCE_BANNER)
            ->pluck('source_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $categoryIds = $sourceRows
            ->where('source_type', CatalogTransitionEvent::SOURCE_CATEGORY)
            ->pluck('source_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $banners = $bannerIds === []
            ? collect()
            : Banner::query()->whereIn('id', $bannerIds)->get(['id', 'title', 'slug'])->keyBy('id');
        $categories = $categoryIds === []
            ? collect()
            : Category::query()->whereIn('id', $categoryIds)->get(['id', 'name', 'slug'])->keyBy('id');

        $sourcesByTarget = $sourceRows->groupBy('target_id');

        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row->target_id;
            $wf = $watchfaces->get($id);
            $bySource = [];
            $sourcesDetail = [];
            foreach ($sourcesByTarget->get($id, collect()) as $srcRow) {
                $type = (string) ($srcRow->source_type ?: 'unknown');
                $cnt = (int) $srcRow->cnt;
                $bySource[$type] = ($bySource[$type] ?? 0) + $cnt;
                $sourcesDetail[] = [
                    'type' => $type,
                    'id' => $srcRow->source_id ? (int) $srcRow->source_id : null,
                    'key' => $srcRow->source_key ? (string) $srcRow->source_key : null,
                    'label' => $this->resolveSourceLabel(
                        $type,
                        $srcRow->source_id ? (int) $srcRow->source_id : null,
                        $srcRow->source_key ? (string) $srcRow->source_key : null,
                        $banners,
                        $categories
                    ),
                    'clicks' => $cnt,
                ];
            }
            usort($sourcesDetail, static fn ($a, $b) => $b['clicks'] <=> $a['clicks']);

            $clicks = (int) $row->clicks;
            $purchases = (int) ($attributed['by_watchface'][$id] ?? 0);
            $result[] = [
                'id' => $id,
                'title' => $wf?->title ?? '#'.$id,
                'slug' => $wf?->slug,
                'icon' => $wf ? $this->watchfaceIconUrl($wf) : null,
                'clicks' => $clicks,
                'purchases' => $purchases,
                'purchase_conversion' => $clicks > 0 ? round($purchases / $clicks, 4) : 0.0,
                'by_source' => $bySource,
                'sources' => $sourcesDetail,
            ];
        }

        return $result;
    }

    /** Иконка для админ-таблицы: icon → watch_screenshot → screenshot. */
    private function watchfaceIconUrl(Watchface $watchface): ?string
    {
        $files = $watchface->relationLoaded('files')
            ? $watchface->files
            : $watchface->files()->with('upload')->get();

        foreach (['icon', 'watch_screenshot', 'screenshot'] as $type) {
            $file = $files->where('type', $type)->sortByDesc('id')->first();
            if (! $file) {
                continue;
            }
            $url = $file->thumbnail_url ?: $file->url;
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }

    /**
     * Человекочитаемая подпись источника клика на циферблат
     * (конкретная подборка / категория / раздел, иначе тип).
     *
     * @param  Collection<int, Banner>  $banners
     * @param  Collection<int, Category>  $categories
     */
    private function resolveSourceLabel(
        string $type,
        ?int $sourceId,
        ?string $sourceKey,
        Collection $banners,
        Collection $categories
    ): string {
        if ($type === CatalogTransitionEvent::SOURCE_BANNER) {
            if ($sourceId && ($banner = $banners->get($sourceId))) {
                return 'Подборка «'.$banner->title.'»';
            }
            if ($sourceKey) {
                return 'Подборка «'.$sourceKey.'»';
            }

            return 'Подборка';
        }

        if ($type === CatalogTransitionEvent::SOURCE_CATEGORY) {
            if ($sourceId && ($category = $categories->get($sourceId))) {
                return 'Категория «'.$category->name.'»';
            }
            if ($sourceKey) {
                return 'Категория «'.$sourceKey.'»';
            }

            return 'Категория';
        }

        if ($type === CatalogTransitionEvent::SOURCE_CATALOG_SECTION) {
            if ($sourceKey) {
                return CatalogTransitionEvent::SECTION_LABELS[$sourceKey] ?? $sourceKey;
            }

            return 'Раздел каталога';
        }

        return match ($type) {
            CatalogTransitionEvent::SOURCE_HOME => 'Главная',
            CatalogTransitionEvent::SOURCE_SEARCH => 'Поиск',
            CatalogTransitionEvent::SOURCE_SHOWCASE => 'Обзор',
            CatalogTransitionEvent::SOURCE_NOTIFICATION => 'Уведомление',
            CatalogTransitionEvent::SOURCE_OTHER => 'Другое',
            'unknown' => 'Без источника',
            default => $type,
        };
    }

    /**
     * @param  array{by_source_type: array<string, int>}  $attributed
     * @return list<array{source_type: string, clicks: int, purchases: int}>
     */
    private function watchfacesBySource(Carbon $from, string $platform, array $attributed): array
    {
        return $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_WATCHFACE)
            ->where('event', CatalogTransitionEvent::EVENT_CLICK)
            ->select(DB::raw("COALESCE(source_type, 'unknown') as source_type"))
            ->selectRaw('COUNT(*) as clicks')
            ->groupBy('source_type')
            ->orderByDesc('clicks')
            ->get()
            ->map(fn ($row) => [
                'source_type' => (string) $row->source_type,
                'clicks' => (int) $row->clicks,
                'purchases' => (int) ($attributed['by_source_type'][(string) $row->source_type] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * Покупки, атрибутированные к клику на циферблат тем же user_id в окне PURCHASE_ATTRIBUTION_HOURS.
     *
     * @return array{
     *   sales: Collection<int, object>,
     *   by_watchface: array<int, int>,
     *   by_source_type: array<string, int>,
     *   by_source_id: array<string, array<int, int>>,
     *   by_source_key: array<string, array<string, int>>
     * }
     */
    private function buildAttributedPurchases(Carbon $from, string $platform): array
    {
        $empty = [
            'sales' => collect(),
            'by_watchface' => [],
            'by_source_type' => [],
            'by_source_id' => [],
            'by_source_key' => [],
        ];

        $clicks = $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_WATCHFACE)
            ->where('event', CatalogTransitionEvent::EVENT_CLICK)
            ->whereNotNull('user_id')
            ->whereNotNull('target_id')
            ->get(['user_id', 'target_id', 'created_at', 'source_type', 'source_id', 'source_key']);

        if ($clicks->isEmpty()) {
            return $empty;
        }

        $userIds = $clicks->pluck('user_id')->unique()->values()->all();
        $watchfaceIds = $clicks->pluck('target_id')->unique()->values()->all();

        $sales = WatchfaceSale::query()
            ->active()
            ->withoutAdminGrants()
            ->whereIn('user_id', $userIds)
            ->whereIn('watchface_id', $watchfaceIds)
            ->where(function ($q) use ($from) {
                $q->where('created_at', '>=', $from)
                    ->orWhere('confirmed_at', '>=', $from);
            })
            ->get(['id', 'user_id', 'watchface_id', 'created_at', 'confirmed_at']);

        if ($sales->isEmpty()) {
            return $empty;
        }

        /** @var array<string, Collection<int, CatalogTransitionEvent>> $clicksByPair */
        $clicksByPair = $clicks->groupBy(
            fn ($c) => ((int) $c->user_id).':'.((int) $c->target_id)
        );

        $windowSeconds = self::PURCHASE_ATTRIBUTION_HOURS * 3600;
        $attributedSales = collect();
        $byWatchface = [];
        $bySourceType = [];
        $bySourceId = [];
        $bySourceKey = [];

        foreach ($sales as $sale) {
            $paidAt = $sale->confirmed_at ?? $sale->created_at;
            if (! $paidAt instanceof Carbon) {
                $paidAt = Carbon::parse($paidAt);
            }
            if ($paidAt->lt($from)) {
                continue;
            }

            $pairKey = ((int) $sale->user_id).':'.((int) $sale->watchface_id);
            $candidates = $clicksByPair->get($pairKey, collect())
                ->sortByDesc(fn ($c) => Carbon::parse($c->created_at)->getTimestamp());
            $matching = null;
            foreach ($candidates as $click) {
                $clickAt = $click->created_at instanceof Carbon
                    ? $click->created_at
                    : Carbon::parse($click->created_at);
                if ($clickAt->gt($paidAt)) {
                    continue;
                }
                if ($paidAt->getTimestamp() - $clickAt->getTimestamp() > $windowSeconds) {
                    continue;
                }
                $matching = $click;
                break;
            }

            if ($matching === null) {
                continue;
            }

            $sale->paid_at = $paidAt;
            $attributedSales->push($sale);

            $wfId = (int) $sale->watchface_id;
            $byWatchface[$wfId] = ($byWatchface[$wfId] ?? 0) + 1;

            $sourceType = $matching->source_type ?: 'unknown';
            $bySourceType[$sourceType] = ($bySourceType[$sourceType] ?? 0) + 1;

            if ($matching->source_id) {
                $sid = (int) $matching->source_id;
                $bySourceId[$sourceType][$sid] = ($bySourceId[$sourceType][$sid] ?? 0) + 1;
            }
            if ($matching->source_key) {
                $skey = (string) $matching->source_key;
                $bySourceKey[$sourceType][$skey] = ($bySourceKey[$sourceType][$skey] ?? 0) + 1;
            }
        }

        return [
            'sales' => $attributedSales,
            'by_watchface' => $byWatchface,
            'by_source_type' => $bySourceType,
            'by_source_id' => $bySourceId,
            'by_source_key' => $bySourceKey,
        ];
    }

    /**
     * Добавить в список сущности, которые не открывали напрямую, но с которых купили после клика на WF.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array{by_source_id: array<string, array<int, int>>}  $attributed
     * @param  callable(array<int>): \Illuminate\Support\Collection  $loader
     * @param  callable(object): array  $metaMapper
     */
    private function ensureSourceEntitiesPresent(
        array &$items,
        array $attributed,
        string $sourceType,
        callable $loader,
        callable $metaMapper
    ): void {
        $map = $attributed['by_source_id'][$sourceType] ?? [];
        if ($map === []) {
            return;
        }

        $existing = [];
        foreach ($items as $item) {
            if (! empty($item['id'])) {
                $existing[(int) $item['id']] = true;
            }
        }

        $missingIds = [];
        foreach (array_keys($map) as $id) {
            $id = (int) $id;
            if ($id > 0 && ! isset($existing[$id])) {
                $missingIds[] = $id;
            }
        }
        if ($missingIds === []) {
            return;
        }

        $models = $loader($missingIds);
        foreach ($missingIds as $id) {
            $model = $models->get($id);
            $meta = $model ? $metaMapper($model) : [
                'id' => $id,
                'title' => '#'.$id,
                'slug' => null,
            ];
            $items[] = array_merge($meta, [
                'clicks' => 0,
                'opens' => 0,
                'watchface_clicks_from' => 0,
                'purchases_from' => 0,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array{by_source_id: array<string, array<int, int>>}  $attributed
     */
    private function attachPurchasesFrom(array &$items, array $attributed, string $sourceType, string $idField): void
    {
        $map = $attributed['by_source_id'][$sourceType] ?? [];
        foreach ($items as &$item) {
            $id = isset($item[$idField]) ? (int) $item[$idField] : 0;
            $item['purchases_from'] = $id > 0 ? (int) ($map[$id] ?? 0) : 0;
        }
        unset($item);
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     * @param  array{by_source_key: array<string, array<string, int>>}  $attributed
     */
    private function attachPurchasesFromSections(array &$sections, array $attributed): void
    {
        $map = $attributed['by_source_key'][CatalogTransitionEvent::SOURCE_CATALOG_SECTION] ?? [];
        foreach ($sections as &$item) {
            $key = (string) ($item['key'] ?? '');
            $item['purchases_from'] = (int) ($map[$key] ?? 0);
        }
        unset($item);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function attachWatchfaceClicksFrom(array &$items, Carbon $from, string $platform, string $sourceType, string $idField): void
    {
        $ids = collect($items)->pluck($idField)->filter()->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return;
        }

        $counts = $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_WATCHFACE)
            ->where('event', CatalogTransitionEvent::EVENT_CLICK)
            ->where('source_type', $sourceType)
            ->whereIn('source_id', $ids)
            ->select('source_id')
            ->selectRaw('COUNT(*) as cnt')
            ->groupBy('source_id')
            ->pluck('cnt', 'source_id');

        foreach ($items as &$item) {
            $id = isset($item[$idField]) ? (int) $item[$idField] : 0;
            if ($id > 0) {
                $item['watchface_clicks_from'] = (int) ($counts[$id] ?? 0);
            }
        }
        unset($item);
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     */
    private function attachWatchfaceClicksFromSections(array &$sections, Carbon $from, string $platform): void
    {
        $keys = collect($sections)->pluck('key')->filter()->all();
        if ($keys === []) {
            return;
        }

        $counts = $this->eventsQuery($from, $platform)
            ->where('target_type', CatalogTransitionEvent::TARGET_WATCHFACE)
            ->where('event', CatalogTransitionEvent::EVENT_CLICK)
            ->where('source_type', CatalogTransitionEvent::SOURCE_CATALOG_SECTION)
            ->whereIn('source_key', $keys)
            ->select('source_key')
            ->selectRaw('COUNT(*) as cnt')
            ->groupBy('source_key')
            ->pluck('cnt', 'source_key');

        foreach ($sections as &$item) {
            $key = (string) ($item['key'] ?? '');
            $item['watchface_clicks_from'] = (int) ($counts[$key] ?? 0);
        }
        unset($item);
    }
}
