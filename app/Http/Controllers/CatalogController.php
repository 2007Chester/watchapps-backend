<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FormatsWatchfaces;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceSale;
use App\Services\BannerFormatter;
use App\Support\CatalogCache;
use App\Support\WatchfaceInstallAccess;
use App\Support\WatchfaceLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CatalogController extends Controller
{
    use FormatsWatchfaces;

    private const CACHE_TTL_SHORT = 300;

    private const CACHE_TTL_MEDIUM = 600;

    private const THEMATIC_CATEGORY_SLUG = 'tematicheskie';

    public function __construct(private BannerFormatter $bannerFormatter) {}

    private function publishedQuery()
    {
        $query = Watchface::where('status', 'published')
            ->whereNull('restored_at')
            ->whereNull('banned_at')
            ->whereHas('developer', function ($query) {
                $query->whereNull('developer_banned_at');
            })
            // КРИТИЧНО: Показываем только циферблаты с валидными WFF файлами
            ->whereHas('files', function ($query) {
                $query->where('type', 'wff')
                    ->where('validation_status', 'valid')
                    ->whereNotNull('validation_token');
            });

        $query = WatchfaceLocale::scopeVisibleInCountry($query);

        return $query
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
            ]);
    }

    /**
     * Агрегат для главной сайта: один запрос вместо 8 параллельных.
     * GET /api/catalog/home?limit=20
     */
    public function home(Request $request)
    {
        $limit = (int) $request->query('limit', 20);
        if ($limit <= 0) {
            $limit = 20;
        }
        $limit = min($limit, 40);

        $showThematic = $this->hasThematicWatchfaces($request);
        $cacheKey = $this->cacheKey('home_agg', $request, [
            'limit' => $limit,
            'banner_day' => now()->format('Y-m-d'),
            'banner_v' => $this->bannerCacheVersion(),
            'thematic_visible' => $showThematic,
            'v' => 5,
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($request, $limit, $showThematic) {
            $withLimit = function (string $uri) use ($request, $limit) {
                return Request::create($uri, 'GET', array_merge(
                    $request->query(),
                    ['limit' => $limit]
                ), [], [], $request->server->all());
            };

            $categoriesReq = Request::create('/api/catalog/categories', 'GET', [
                'type' => 'watchface',
            ], [], [], $request->server->all());

            $showcases = [];
            $showcasesEnabled = false;
            try {
                $showcaseResp = app(ShowcaseController::class)->homepage(
                    Request::create('/api/showcases/homepage', 'GET', ['limit' => 10], [], [], $request->server->all())
                );
                $payload = $showcaseResp->getData(true);
                $showcasesEnabled = (bool) ($payload['enabled'] ?? false);
                $showcases = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            } catch (\Throwable) {
                // главная не должна падать из‑за обзоров
            }

            return [
                'categories' => $this->listCategories($categoriesReq, $showThematic),
                'top' => $this->top($withLimit('/api/catalog/top')),
                'new' => $this->new($withLimit('/api/catalog/new')),
                'discounts' => $this->discounts($withLimit('/api/catalog/discounts')),
                'free' => $this->byCategory($withLimit('/api/catalog/category/free'), 'free'),
                'developers' => $this->developers(),
                'banners' => app(BannerController::class)->index($request),
                'showcases' => [
                    'enabled' => $showcasesEnabled,
                    'data' => $showcases,
                ],
            ];
        });
    }

    /**
     * Получить категории (по умолчанию — для циферблатов)
     */
    public function categories(Request $request)
    {
        return $this->listCategories($request);
    }

    private function listCategories(Request $request, ?bool $showThematic = null)
    {
        $type = $request->query('type', 'watchface');
        if (! in_array($type, ['all', 'watchface', 'app', 'game'], true)) {
            $type = 'watchface';
        }

        $showThematic ??= in_array($type, ['all', 'watchface'], true)
            && $this->hasThematicWatchfaces($request);
        $cacheKey = $this->cacheKey('categories', $request, [
            'type' => $type,
            'thematic_visible' => $showThematic,
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_MEDIUM, function () use ($type, $showThematic) {
            $query = Category::query();
            if ($type === 'all') {
                $query->orderBy('type');
            } else {
                $query->where('type', $type);
            }
            if (! $showThematic) {
                $query->where('slug', '!=', self::THEMATIC_CATEGORY_SLUG);
            }

            return $query->orderBy('sort_order')->orderBy('id')->get();
        });
    }

    private function hasThematicWatchfaces(Request $request): bool
    {
        $query = Watchface::whereHas('categories', function ($categories) {
            $categories->where('slug', self::THEMATIC_CATEGORY_SLUG);
        });

        return $this->visibleCategoryWatchfaces($query, $request)->exists();
    }

    private function visibleCategoryWatchfaces($query, Request $request)
    {
        $query->where('status', 'published')
            ->whereNull('banned_at')
            ->whereHas('developer', function ($developer) {
                $developer->whereNull('developer_banned_at');
            });

        return $this->filterByCompatibility(WatchfaceLocale::scopeVisibleInCountry($query), $request);
    }

    /**
     * Топ по score (затухающие продажи + новизна), не «вечный» хит.
     */
    public function top(Request $request)
    {
        $page = max((int) $request->query('page', 1), 1);
        $limitParam = $request->query('limit');
        if ($limitParam === null) {
            $limit = 200;
        } else {
            $limit = (int) $limitParam;
            if ($limit <= 0) {
                $limit = 200;
            } else {
                $limit = min($limit, 200);
            }
        }

        $query = $this->publishedQuery()
            ->with(['files.upload', 'categories', 'translations', 'prices']);

        $query = $this->filterByCompatibility($query, $request);
        $query = $this->applyWatchfaceRanking($query);

        // На 1-й странице с небольшим limit — пул шире + слоты новизны для разнообразия.
        $diversify = $page === 1 && $limit <= 40;
        if ($diversify) {
            $query->limit(max($limit * 3, 30));
        } else {
            $query->forPage($page, $limit);
        }

        $cacheKey = $this->cacheKey('top', $request, [
            'page' => $page,
            'limit' => $limit,
            'mix' => $diversify ? 'v1' : 'raw',
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($query, $limit, $diversify) {
            $items = $query->get();
            if ($diversify) {
                $items = $this->diversifyTopCollection($items, $limit);
            }

            return $items
                ->map(function ($watchface) {
                    return $this->formatWatchface($watchface);
                })
                ->values();
        });
    }

    /**
     * Новейшие публикации
     */
    public function new(Request $request)
    {
        $page = max((int) $request->query('page', 1), 1);
        $limitParam = $request->query('limit');
        if ($limitParam === null) {
            $limit = 200;
        } else {
            $limit = (int) $limitParam;
            if ($limit <= 0) {
                $limit = 200;
            } else {
                $limit = min($limit, 200);
            }
        }

        $query = $this->publishedQuery()
            ->whereNotNull('first_published_at')
            ->with(['files.upload', 'categories', 'translations', 'prices'])
            ->withCount(['statsDownloads as downloads_count']);

        // Фильтрация по совместимости с часами
        $query = $this->filterByCompatibility($query, $request);

        // Сортировка по дате и времени первой публикации (сначала недавно опубликованные)
        $query->orderByDesc('first_published_at');

        $cacheKey = $this->cacheKey('new', $request, ['page' => $page, 'limit' => $limit]);

        return Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($query, $page, $limit) {
            return $query->forPage($page, $limit)
                ->get()
                ->map(function ($watchface) {
                    return $this->formatWatchface($watchface);
                });
        });
    }

    /**
     * Скидки
     */
    public function discounts(Request $request)
    {
        $now = now();

        $query = $this->publishedQuery()
            ->whereNotNull('discount_price')
            ->where('discount_price', '>', 0)
            ->where(function ($q) use ($now) {
                $q->whereNull('discount_start_at')
                    ->orWhere('discount_start_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('discount_end_at')
                    ->orWhere('discount_end_at', '>=', $now);
            })
            ->with(['files.upload', 'categories', 'translations', 'prices']);

        // Фильтрация по совместимости с часами
        $query = $this->filterByCompatibility($query, $request);

        // Свежие скидки сверху (по дате начала акции)
        $query->orderByDesc('discount_start_at')
            ->orderByDesc('id');

        $page = max((int) $request->query('page', 1), 1);
        $limitParam = $request->query('limit');
        if ($limitParam === null) {
            $limit = 200;
        } else {
            $limit = (int) $limitParam;
            if ($limit <= 0) {
                $limit = null;
            } else {
                $limit = min($limit, 200);
            }
        }

        $cacheKey = $this->cacheKey('discounts', $request, ['page' => $page, 'limit' => $limit ?? 'all']);

        return Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($query, $page, $limit) {
            if ($limit !== null) {
                $query->forPage($page, $limit);
            }

            return $query->get()
                ->filter(function (Watchface $watchface) {
                    return $watchface->hasActiveDiscount();
                })
                ->values()
                ->map(function ($watchface) {
                    return $this->formatWatchface($watchface);
                });
        });
    }

    /**
     * Бесплатные циферблаты
     */
    public function free(Request $request)
    {
        $page = max((int) $request->query('page', 1), 1);
        $limitParam = $request->query('limit');
        if ($limitParam === null) {
            $limit = 200;
        } else {
            $limit = (int) $limitParam;
            if ($limit <= 0) {
                $limit = 200;
            } else {
                $limit = min($limit, 200);
            }
        }

        $query = $this->publishedQuery()
            ->where(function ($q) {
                $q->where('is_free', true)
                    ->orWhere('price', '<=', 0);
            })
            ->with(['files.upload', 'categories', 'translations', 'prices'])
            ->withCount(['statsDownloads as downloads_count']);

        $query = $this->filterByCompatibility($query, $request);

        $cacheKey = $this->cacheKey('free', $request, ['page' => $page, 'limit' => $limit]);

        return Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($query, $page, $limit) {
            $driver = DB::getDriverName();
            $nowSql = DB::connection()->getPdo()->quote(now()->toDateTimeString());
            if ($driver === 'sqlite') {
                $dlAge = "(julianday({$nowSql}) - julianday(watchface_downloads.created_at)) * 24.0";
            } else {
                $dlAge = "TIMESTAMPDIFF(SECOND, watchface_downloads.created_at, {$nowSql}) / 3600.0";
            }
            $dlAgeClamped = "CASE WHEN ({$dlAge}) < 0 THEN 0 ELSE ({$dlAge}) END";
            $decayedDownloads = "
                SELECT COALESCE(SUM(EXP(-({$dlAgeClamped}) / 48.0)), 0)
                FROM watchface_downloads
                WHERE watchface_downloads.watchface_id = watchfaces.id
                  AND (
                    watchface_downloads.user_id IS NULL
                    OR watchface_downloads.user_id NOT IN (
                        SELECT user_id FROM user_roles WHERE role = 'blogger'
                    )
                  )
            ";
            $pubAge = $driver === 'sqlite'
                ? "(julianday({$nowSql}) - julianday(COALESCE(watchfaces.first_published_at, watchfaces.created_at))) * 24.0"
                : "TIMESTAMPDIFF(SECOND, COALESCE(watchfaces.first_published_at, watchfaces.created_at), {$nowSql}) / 3600.0";
            $pubAgeClamped = "CASE WHEN ({$pubAge}) < 0 THEN 0 ELSE ({$pubAge}) END";

            return $query
                ->orderByRaw("(
                    ({$decayedDownloads})
                    + (2.0 / POW(({$pubAgeClamped}) + 24.0, 0.7))
                ) DESC")
                ->orderByDesc('watchfaces.id')
                ->forPage($page, $limit)
                ->get()
                ->map(function ($watchface) {
                    return $this->formatWatchface($watchface);
                });
        });
    }

    /**
     * Поиск
     */
    public function search(Request $request)
    {
        $query = $this->publishedQuery()
            ->with(['files.upload', 'categories', 'translations', 'prices']);

        $searchTerm = $request->input('q');
        if ($searchTerm) {
            $query->where(function ($q) use ($searchTerm) {
                $q->where('title', 'like', '%'.$searchTerm.'%')
                    ->orWhere('description', 'like', '%'.$searchTerm.'%')
                    ->orWhereHas('translations', function ($translations) use ($searchTerm) {
                        $translations->where('title', 'like', '%'.$searchTerm.'%')
                            ->orWhere('description', 'like', '%'.$searchTerm.'%');
                    });
            });
        }

        // Фильтрация по совместимости с часами
        $query = $this->filterByCompatibility($query, $request);

        $query = $this->applyWatchfaceRanking($query);

        $cacheKey = $this->cacheKey('search', $request, ['q' => $searchTerm]);

        return Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($query) {
            return $query->get()
                ->map(function ($watchface) {
                    return $this->formatWatchface($watchface);
                });
        });
    }

    /**
     * По категории
     */
    public function byCategory(Request $request, $slug)
    {
        if ($slug === 'discounts') {
            return $this->discounts($request);
        }

        if ($slug === 'free') {
            return $this->free($request);
        }

        if ($slug === 'top') {
            return $this->top($request);
        }

        if ($slug === 'new') {
            return $this->new($request);
        }

        $category = Category::where('slug', $slug)->firstOrFail();

        $page = max((int) $request->query('page', 1), 1);
        $limitParam = $request->query('limit');
        if ($limitParam === null) {
            $limit = 200;
        } else {
            $limit = (int) $limitParam;
            if ($limit <= 0) {
                $limit = null;
            } else {
                $limit = min($limit, 200);
            }
        }

        $query = $this->visibleCategoryWatchfaces($category->watchfaces(), $request);
        $thematicVisible = $slug === self::THEMATIC_CATEGORY_SLUG ? (clone $query)->exists() : null;
        $query->with(['files.upload', 'categories', 'translations', 'prices']);

        $query->addSelect([
            'purchases_users_count' => WatchfaceSale::selectRaw('COUNT(DISTINCT user_id)')
                ->whereColumn('watchface_id', 'watchfaces.id')
                ->whereNull('refunded_at')
                ->whereNotNull('user_id'),
        ]);

        $excludeIds = $this->parseExcludeIds($request);
        if ($excludeIds !== []) {
            $query->whereNotIn('watchfaces.id', $excludeIds);
        }

        $query = $this->applyWatchfaceRanking($query);

        $cacheKey = $this->cacheKey('category', $request, [
            'slug' => $slug,
            'thematic_visible' => $thematicVisible,
            'page' => $page,
            'limit' => $limit ?? 'all',
            'exclude' => $excludeIds !== [] ? implode(',', $excludeIds) : '',
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($query, $page, $limit) {
            if ($limit !== null) {
                $query->forPage($page, $limit);
            }

            return $query->get()
                ->map(function ($watchface) {
                    return $this->formatWatchface($watchface);
                });
        });
    }

    /**
     * Страница товара
     */
    public function show(Request $request, $slug)
    {
        $watchfaceQuery = Watchface::where('slug', $slug)
            ->with([
                'files.upload',
                'categories',
                'translations',
                'countries',
                'prices',
                'developer:id,name,brand_name,contact_email,developer_banned_at,logo_upload_id',
                'developer.logo',
            ])
            ->withCount([
                'statsDownloads as downloads_count',
                'likes as likes_count',
            ]);

        $watchfaceQuery->addSelect([
            'purchases_users_count' => WatchfaceSale::selectRaw('COUNT(DISTINCT user_id)')
                ->whereColumn('watchface_id', 'watchfaces.id')
                ->whereNull('refunded_at')
                ->whereNotNull('user_id'),
        ]);

        $watchface = $watchfaceQuery->first();

        if (! $watchface) {
            return response()->json([
                'error' => 'not_found',
                'message' => 'Не найдено',
            ], 404);
        }

        // Снять просроченную скидку в БД (как в Dev Console), чтобы цена и витрина не расходились с правилами МСК
        if ($watchface->clearStoredDiscountIfExpired()) {
            CatalogCache::bump();
        }

        $developer = $watchface->developer;
        $developerBanned = $developer && $developer->developer_banned_at;
        $developerDeletedByAdmin = $developer
            && $developer->developer_banned_at
            && $developer->developer_ban_reason === 'Разработчик удален администратором.';
        $isPubliclyVisible = $watchface->status === 'published'
            && $watchface->banned_at === null
            && ! $developerBanned;

        if (! $isPubliclyVisible) {
            $user = $request->user() ?? Auth::guard('sanctum')->user();
            $hasAccess = false;

            if ($user) {
                $hasAccess = WatchfaceInstallAccess::hasComplimentaryAccess($user, $watchface)
                    || WatchfaceSale::active()
                        ->where('watchface_id', $watchface->id)
                        ->where('user_id', $user->id)
                        ->exists();

                if (! $hasAccess) {
                    $hasAccess = WatchfaceDownload::where('watchface_id', $watchface->id)
                        ->where('user_id', $user->id)
                        ->exists()
                        || WatchfaceInstallation::where('watchface_id', $watchface->id)
                            ->where('user_id', $user->id)
                            ->exists();
                }

                if (! $hasAccess && $watchface->developer_id === $user->id) {
                    $hasAccess = true;
                }
            }

            if (! $hasAccess) {
                return response()->json([
                    'error' => 'not_found',
                    'message' => 'Не найдено',
                ], 404);
            }
        }

        if ($isPubliclyVisible && ! WatchfaceLocale::isVisibleInCountry($watchface)) {
            return response()->json([
                'error' => 'not_found',
                'message' => 'Не найдено',
            ], 404);
        }

        $watchface = $this->maskInactiveDiscount($watchface);

        $developerInfo = null;
        if ($developer && ! $developerDeletedByAdmin) {
            $logoUrl = null;
            if ($developer->logo && $developer->logo->filename) {
                $logoUrl = $this->getFileUrl($developer->logo->filename, request());
            }
            $developerInfo = [
                'id' => $developer->id,
                'name' => $developer->name,
                'brand_name' => $developer->brand_name,
                'contact_email' => $developer->contact_email,
                'logo_url' => $logoUrl,
                'banned_at' => optional($developer->developer_banned_at)?->toIso8601String(),
                'ban_reason' => $developer->developer_ban_reason,
                // Добавляем поле user для проверки в Android приложении
                'user' => [
                    'id' => $developer->id,
                    'name' => $developer->name,
                    'brand_name' => $developer->brand_name,
                    'slug' => $developer->slug ?? null,
                ],
            ];
        }

        $result = $this->formatWatchfaceDetail($watchface);
        $result['developer'] = $developerInfo;

        $viewer = $request->user() ?? Auth::guard('sanctum')->user();
        if ($viewer) {
            $result['liked'] = $watchface->likes()
                ->where('user_id', $viewer->id)
                ->exists();
        } else {
            $result['liked'] = false;
        }

        return $result;
    }

    /**
     * Циферблаты разработчика
     */
    public function byDeveloper(Request $request, $id)
    {
        // Получаем информацию о разработчике
        $developer = User::with(['logo'])->find($id);

        if (! $developer) {
            return response()->json(['error' => 'Разработчик не найден'], 404);
        }

        if ($developer->developer_banned_at && $developer->developer_ban_reason === 'Разработчик удален администратором.') {
            return response()->json(['error' => 'Разработчик не найден'], 404);
        }

        // Получаем URL логотипа
        $logoUrl = null;
        if ($developer->logo && $developer->logo->filename) {
            $logoUrl = $this->getFileUrl($developer->logo->filename, $request);
        }

        // Получаем циферблаты
        $query = $this->publishedQuery()
            ->where('developer_id', $id)
            ->with(['files.upload', 'categories', 'translations', 'prices']);

        // Фильтрация по совместимости с часами
        $query = $this->filterByCompatibility($query, $request);

        $query = $this->applyWatchfaceRanking($query);

        $cacheKey = $this->cacheKey('developer', $request, ['developer_id' => $id]);
        $watchfaces = Cache::remember($cacheKey, self::CACHE_TTL_SHORT, function () use ($query) {
            return $query
                ->get()
                ->map(function ($watchface) {
                    return $this->formatWatchface($watchface);
                });
        });

        // Не кешируем: уникальный (user_id, developer_id), счётчик актуален после подписки/отписки
        $subscribersCount = (int) Subscription::where('developer_id', $id)->count();

        return response()->json([
            'developer' => [
                'id' => $developer->id,
                'name' => $developer->name,
                'brand_name' => $developer->brand_name,
                'contact_email' => $developer->contact_email,
                'telegram_username' => $developer->telegram_username,
                'logo_url' => $logoUrl,
                'banned_at' => optional($developer->developer_banned_at)?->toIso8601String(),
                'ban_reason' => $developer->developer_ban_reason,
                'subscribers_count' => $subscribersCount,
            ],
            'watchfaces' => $watchfaces,
        ]);
    }

    /**
     * Фильтрация по совместимости с часами
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function filterByCompatibility($query, Request $request)
    {
        // Получаем версию SDK часов из запроса (от Android приложения)
        $deviceSdk = $request->input('device_sdk'); // API level часов
        $deviceWearOsVersion = $request->input('device_wear_os_version'); // Версия Wear OS часов (опционально)

        if ($deviceSdk !== null) {
            $deviceSdk = (int) $deviceSdk;

            // Фильтруем: min_sdk приложения должен быть <= SDK часов
            // И если есть max_sdk, то он должен быть >= SDK часов
            $query->where(function ($q) use ($deviceSdk) {
                $q->where(function ($subQ) use ($deviceSdk) {
                    // Если min_sdk не указан, считаем совместимым (старые приложения)
                    $subQ->whereNull('min_sdk')
                        ->orWhere('min_sdk', '<=', $deviceSdk);
                });

                // Если есть max_sdk, проверяем, что он >= SDK часов
                $q->where(function ($subQ) use ($deviceSdk) {
                    $subQ->whereNull('max_sdk')
                        ->orWhere('max_sdk', '>=', $deviceSdk);
                });
            });
        }

        return $query;
    }

    /**
     * Получить список разработчиков с опубликованными циферблатами
     */
    public function developers()
    {
        $request = request();
        $includeWatchfaces = $request->boolean('include_watchfaces');
        $cacheKey = $this->cacheKey('developers', $request, [
            'include_watchfaces' => $includeWatchfaces ? 2 : false,
            'asset_base_url' => $this->getFileBaseUrl($request),
        ]);
        $developers = Cache::remember($cacheKey, self::CACHE_TTL_MEDIUM, function () use ($request, $includeWatchfaces) {
            // pluck внутри remember — иначе на каждом cache-hit лишний тяжёлый запрос
            $developerIds = Watchface::where('status', 'published')
                ->whereNull('banned_at')
                ->whereNotNull('developer_id')
                ->whereHas('developer', function ($q) {
                    $q->whereNull('developer_banned_at');
                })
                ->distinct()
                ->pluck('developer_id');

            $weekAgo = now()->subDays(7);

            $developers = User::query()
                ->whereIn('id', $developerIds)
                ->whereNull('developer_banned_at')
                ->with(['logo'])
                ->select('users.*')
                ->withCount([
                    'watchfaces as watchfaces_count' => function ($q) {
                        $q->where('status', 'published')->whereNull('banned_at');
                    },
                ])
                ->selectSub(function ($sub) use ($weekAgo) {
                    $sub->from('watchface_sales')
                        ->join('watchfaces', 'watchfaces.id', '=', 'watchface_sales.watchface_id')
                        ->whereColumn('watchfaces.developer_id', 'users.id')
                        ->where('watchface_sales.created_at', '>=', $weekAgo)
                        ->where(function ($q) {
                            $q->whereNull('watchface_sales.is_admin_grant')
                                ->orWhere('watchface_sales.is_admin_grant', false);
                        })
                        ->where('watchfaces.status', 'published')
                        ->whereNull('watchfaces.banned_at')
                        ->selectRaw('COUNT(*)');
                }, 'weekly_sales')
                ->selectSub(function ($sub) {
                    $sub->from('watchface_downloads')
                        ->join('watchfaces', 'watchfaces.id', '=', 'watchface_downloads.watchface_id')
                        ->whereColumn('watchfaces.developer_id', 'users.id')
                        ->where('watchfaces.status', 'published')
                        ->whereNull('watchfaces.banned_at')
                        ->selectRaw('COUNT(*)');
                }, 'downloads_total')
                ->selectSub(function ($sub) {
                    $sub->from('watchface_ratings')
                        ->join('watchfaces', 'watchfaces.id', '=', 'watchface_ratings.watchface_id')
                        ->whereColumn('watchfaces.developer_id', 'users.id')
                        ->where('watchfaces.status', 'published')
                        ->whereNull('watchfaces.banned_at')
                        ->selectRaw('AVG(watchface_ratings.rating)');
                }, 'rating_avg')
                ->selectSub(function ($sub) {
                    $sub->from('watchface_views')
                        ->join('watchfaces', 'watchfaces.id', '=', 'watchface_views.watchface_id')
                        ->whereColumn('watchfaces.developer_id', 'users.id')
                        ->where('watchfaces.status', 'published')
                        ->whereNull('watchfaces.banned_at')
                        ->selectRaw('COUNT(*)');
                }, 'views_total')
                ->orderByDesc(DB::raw('COALESCE(weekly_sales, 0)'))
                ->orderByDesc(DB::raw('COALESCE(downloads_total, 0)'))
                ->orderByDesc(DB::raw('COALESCE(rating_avg, 0)'))
                ->orderByDesc(DB::raw('COALESCE(views_total, 0)'))
                ->orderByDesc('watchfaces_count')
                ->orderByDesc('created_at')
                ->when(! $includeWatchfaces, fn ($query) => $query->take(20))
                ->get()
                ->map(function ($user) use ($request) {
                    $logoUrl = null;
                    if ($user->logo && $user->logo->filename) {
                        $logoUrl = $this->getFileUrl($user->logo->filename, $request);
                    }

                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                        'brand_name' => $user->brand_name,
                        'contact_email' => $user->contact_email,
                        'telegram_username' => $user->telegram_username,
                        'logo_url' => $logoUrl,
                        'watchfaces_count' => (int) ($user->watchfaces_count ?? 0),
                        'weekly_sales' => (int) ($user->weekly_sales ?? 0),
                        'downloads_total' => (int) ($user->downloads_total ?? 0),
                        'views_total' => (int) ($user->views_total ?? 0),
                        'rating_avg' => $user->rating_avg !== null ? round((float) $user->rating_avg, 2) : null,
                    ];
                })
                ->filter(function ($developer) {
                    return $developer['watchfaces_count'] > 0;
                })
                ->values();

            if (! $includeWatchfaces || $developers->isEmpty()) {
                return $developers;
            }

            $ranked = $this->filterByCompatibility($this->publishedQuery(), $request)
                ->whereIn('watchfaces.developer_id', $developers->pluck('id'))
                ->select('watchfaces.id as ranked_id')
                ->selectRaw('COUNT(*) OVER (PARTITION BY watchfaces.developer_id) as visible_watchfaces_count')
                ->selectRaw('ROW_NUMBER() OVER (PARTITION BY watchfaces.developer_id ORDER BY ('.$this->watchfaceRankingScore().') DESC, watchfaces.id DESC) as developer_rank');

            $previews = $this->publishedQuery()
                ->joinSub($ranked, 'ranked', 'watchfaces.id', '=', 'ranked.ranked_id')
                ->where('ranked.developer_rank', '<=', 10)
                ->addSelect('ranked.visible_watchfaces_count')
                ->with(['files.upload', 'categories', 'translations', 'prices'])
                ->orderBy('ranked.developer_rank')
                ->get()
                ->groupBy('developer_id');

            $subscriberCounts = Subscription::query()
                ->whereIn('developer_id', $previews->keys())
                ->selectRaw('developer_id, COUNT(*) as subscribers_count')
                ->groupBy('developer_id')
                ->pluck('subscribers_count', 'developer_id');

            return $developers->filter(fn (array $developer) => $previews->has($developer['id']))
                ->map(function (array $developer) use ($previews, $subscriberCounts) {
                    $watchfaces = $previews[$developer['id']];
                    $developer['watchfaces_count'] = (int) $watchfaces->first()->visible_watchfaces_count;
                    $developer['subscribers_count'] = (int) ($subscriberCounts[$developer['id']] ?? 0);
                    $developer['popular_watchfaces'] = $watchfaces->map(fn (Watchface $watchface) => $this->formatWatchface($watchface));

                    return $developer;
                })->values();
        });

        return $developers;
    }

    public function banners(Request $request)
    {
        $cacheKey = $this->cacheKey('banners', $request, [
            'version' => $this->bannerCacheVersion(),
            'wf_stats' => 2,
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_MEDIUM, function () {
            $banners = Banner::where('is_active', true)
                ->orderBy('slot')
                ->orderBy('sort_order')
                ->get();

            return $banners->map(function (Banner $banner) {
                return $this->bannerFormatter->format($banner, true);
            })->values();
        });
    }

    public function banner(Request $request, string $slug)
    {
        $page = max((int) $request->query('page', 1), 1);
        $limitParam = $request->query('limit');
        $limit = null;
        if ($limitParam !== null) {
            $limit = (int) $limitParam;
            if ($limit <= 0) {
                $limit = null;
            } else {
                $limit = min($limit, 200);
            }
        }

        $cacheKey = $this->cacheKey('banner', $request, [
            'slug' => $slug,
            'version' => $this->bannerCacheVersion(),
            'wf_stats' => 2,
            'page' => $page,
            'limit' => $limit ?? 'all',
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_MEDIUM, function () use ($slug, $page, $limit) {
            $banner = Banner::where('slug', $slug)->firstOrFail();

            return $this->bannerFormatter->format($banner, false, $page, $limit);
        });
    }

    /**
     * Ранжирование «Популярные» / категории / поиск — под эффективность покупок.
     *
     * score = Σ price×exp(-часов_с_покупки/72)
     *       + 0.25×Σ exp(-часов_с_скачивания/48)
     *       + 3/(часов_с_публикации+24)^0.7
     *       + 0.2×ln(1+покупок_всего)
     *       + 0.15×(rating_avg/5)×ln(1+rating_count)
     *
     * Продажи: без возвратов и без is_admin_grant. Скачивания: без блогеров.
     */
    private function applyWatchfaceRanking($query)
    {
        return $query
            ->withCount([
                'statsDownloads as downloads_count',
                'views as views_count',
            ])
            ->withAvg('ratings as rating_avg', 'rating')
            ->withCount('ratings as rating_count')
            ->orderByRaw('('.$this->watchfaceRankingScore().') DESC')
            ->orderByDesc('watchfaces.id');
    }

    private function watchfaceRankingScore(): string
    {
        $driver = DB::getDriverName();
        // Литерал, не bindings: CASE WHEN дублирует выражение возраста и ломает число `?` на MySQL.
        $nowSql = DB::connection()->getPdo()->quote(now()->toDateTimeString());

        if ($driver === 'sqlite') {
            $saleAgeHours = "(julianday({$nowSql}) - julianday(watchface_sales.created_at)) * 24.0";
            $downloadAgeHours = "(julianday({$nowSql}) - julianday(watchface_downloads.created_at)) * 24.0";
            $publishedAgeHours = "(julianday({$nowSql}) - julianday(COALESCE(watchfaces.first_published_at, watchfaces.created_at))) * 24.0";
        } else {
            $saleAgeHours = "TIMESTAMPDIFF(SECOND, watchface_sales.created_at, {$nowSql}) / 3600.0";
            $downloadAgeHours = "TIMESTAMPDIFF(SECOND, watchface_downloads.created_at, {$nowSql}) / 3600.0";
            $publishedAgeHours = "TIMESTAMPDIFF(SECOND, COALESCE(watchfaces.first_published_at, watchfaces.created_at), {$nowSql}) / 3600.0";
        }

        $saleAgeClamped = "CASE WHEN ({$saleAgeHours}) < 0 THEN 0 ELSE ({$saleAgeHours}) END";
        $downloadAgeClamped = "CASE WHEN ({$downloadAgeHours}) < 0 THEN 0 ELSE ({$downloadAgeHours}) END";
        $publishedAgeClamped = "CASE WHEN ({$publishedAgeHours}) < 0 THEN 0 ELSE ({$publishedAgeHours}) END";

        $decayedSalesSql = "
            SELECT COALESCE(SUM(COALESCE(watchface_sales.price, 0) * EXP(-({$saleAgeClamped}) / 72.0)), 0)
            FROM watchface_sales
            WHERE watchface_sales.watchface_id = watchfaces.id
              AND watchface_sales.refunded_at IS NULL
              AND (watchface_sales.is_admin_grant IS NULL OR watchface_sales.is_admin_grant = 0)
        ";

        $decayedDownloadsSql = "
            SELECT COALESCE(SUM(EXP(-({$downloadAgeClamped}) / 48.0)), 0)
            FROM watchface_downloads
            WHERE watchface_downloads.watchface_id = watchfaces.id
              AND (
                watchface_downloads.user_id IS NULL
                OR watchface_downloads.user_id NOT IN (
                    SELECT user_id FROM user_roles WHERE role = 'blogger'
                )
              )
        ";

        $lifetimeSalesCountSql = '
            SELECT COUNT(*)
            FROM watchface_sales
            WHERE watchface_sales.watchface_id = watchfaces.id
              AND watchface_sales.refunded_at IS NULL
              AND (watchface_sales.is_admin_grant IS NULL OR watchface_sales.is_admin_grant = 0)
        ';

        $ratingAvgSql = '(SELECT AVG(watchface_ratings.rating) FROM watchface_ratings WHERE watchface_ratings.watchface_id = watchfaces.id)';
        $ratingCountSql = '(SELECT COUNT(*) FROM watchface_ratings WHERE watchface_ratings.watchface_id = watchfaces.id)';

        return "
            ({$decayedSalesSql})
            + 0.25 * ({$decayedDownloadsSql})
            + (3.0 / POW(({$publishedAgeClamped}) + 24.0, 0.7))
            + 0.2 * LN(1 + ({$lifetimeSalesCountSql}))
            + 0.15 * (COALESCE({$ratingAvgSql}, 0) / 5.0) * LN(1 + COALESCE({$ratingCountSql}, 0))
        ";

    }

    /**
     * На главной: топ-6 по score, в позициях 7 и 9 — свежие (≤5 дней), без дублей.
     *
     * @param  \Illuminate\Support\Collection<int, Watchface>  $ranked
     * @return \Illuminate\Support\Collection<int, Watchface>
     */
    private function diversifyTopCollection($ranked, int $limit)
    {
        $scoreOrder = $ranked->values();
        if ($scoreOrder->count() <= $limit) {
            return $scoreOrder->take($limit);
        }

        $fresh = $scoreOrder->filter(function (Watchface $w) {
            $published = $w->first_published_at ?? $w->created_at;
            if (! $published) {
                return false;
            }

            return $published->gt(now()->subDays(5));
        })->values();

        $result = collect();
        $used = [];
        $si = 0;
        $fi = 0;

        for ($pos = 0; $pos < $limit; $pos++) {
            $preferFresh = in_array($pos, [6, 8], true);
            if ($preferFresh) {
                while ($fi < $fresh->count() && isset($used[$fresh[$fi]->id])) {
                    $fi++;
                }
                if ($fi < $fresh->count()) {
                    $w = $fresh[$fi++];
                    $result->push($w);
                    $used[$w->id] = true;

                    continue;
                }
            }

            while ($si < $scoreOrder->count() && isset($used[$scoreOrder[$si]->id])) {
                $si++;
            }
            if ($si >= $scoreOrder->count()) {
                break;
            }
            $w = $scoreOrder[$si++];
            $result->push($w);
            $used[$w->id] = true;
        }

        return $result;
    }

    /**
     * @return list<int>
     */
    private function parseExcludeIds(Request $request): array
    {
        $raw = $request->query('exclude_ids', '');
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $parts = preg_split('/[,\s]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        $ids = [];
        foreach ($parts as $part) {
            $id = (int) $part;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Получить URL файла
     */
    private function getFileUrl($filename, $request)
    {
        if (! $filename) {
            return null;
        }

        // Если файл уже является полным URL, возвращаем его
        if (filter_var($filename, FILTER_VALIDATE_URL)) {
            return $filename;
        }

        return $this->getFileBaseUrl($request).'/storage/uploads/'.$filename;
    }

    private function getFileBaseUrl(Request $request): string
    {
        // Проверяем заголовки прокси для определения реального хоста
        $host = $request->header('X-Forwarded-Host')
            ?: $request->header('Host')
            ?: $request->getHost();

        // Проверяем Origin или Referer для определения домена фронтенда
        $origin = $request->header('Origin') ?: $request->header('Referer');
        if ($origin) {
            $parsed = parse_url($origin);
            if (isset($parsed['host'])) {
                $host = $parsed['host'];
            }
        }

        // Определяем протокол
        $protocol = 'https';
        if ($request->header('X-Forwarded-Proto') === 'https' ||
            $request->isSecure() ||
            str_contains($host, 'watchapps.ru')) {
            $protocol = 'https';
        } elseif ($request->header('X-Forwarded-Proto') === 'http') {
            $protocol = 'http';
        }

        // Для production доменов всегда используем правильный домен
        if (str_contains($host, 'dev.watchapps.ru')) {
            return 'https://dev.watchapps.ru';
        }

        if (str_contains($host, 'watchapps.ru') && ! str_contains($host, 'dev.')) {
            return 'https://watchapps.ru';
        }

        $port = $request->getPort();

        return $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '');
    }

    private function cacheKey(string $prefix, Request $request, array $extra = []): string
    {
        // Origin/Referer не влияют на данные каталога — не включаем (иначе кэш дробится).
        $params = array_filter(array_merge([
            'page' => $request->query('page'),
            'limit' => $request->query('limit'),
            'type' => $request->query('type'),
            'device_sdk' => $request->input('device_sdk'),
            'device_wear_os_version' => $request->input('device_wear_os_version'),
            'lang' => WatchfaceLocale::fromRequest($request),
            'country' => WatchfaceLocale::resolvedCountry(WatchfaceLocale::countryFromRequest($request)),
            'catalog_v' => CatalogCache::version(),
        ], $extra), static fn ($value) => $value !== null && $value !== '');

        ksort($params);

        return 'catalog:'.$prefix.':'.sha1(json_encode($params));
    }

    private function bannerCacheVersion(): int
    {
        return (int) Cache::get('banner:version', 1);
    }
}
