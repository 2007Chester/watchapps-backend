<?php

namespace App\Http\Controllers;

use App\Models\Banner;
use App\Services\BannerFormatter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BannerController extends Controller
{
    private const CACHE_TTL_MEDIUM = 600;

    public function __construct(private BannerFormatter $formatter) {}

    public function index(Request $request)
    {
        // Кэшируем уже отформатированный ответ: format(preview) тянет циферблаты из БД.
        $cacheKey = $this->cacheKey('banners_formatted', $request, [
            'preview' => 1,
            'day' => now()->format('Y-m-d'), // суточное перемешивание превью
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_MEDIUM, function () {
            return Banner::where('is_active', true)
                ->orderBy('slot')
                ->orderBy('sort_order')
                ->get()
                ->map(fn (Banner $banner) => $this->formatter->format($banner, true))
                ->values();
        });
    }

    public function show(Request $request, string $slug)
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
            'page' => $page,
            'limit' => $limit ?? 'all',
            'day' => now()->format('Y-m-d'),
        ]);

        return Cache::remember($cacheKey, self::CACHE_TTL_MEDIUM, function () use ($slug, $page, $limit) {
            $banner = Banner::where('slug', $slug)->firstOrFail();

            return $this->formatter->format($banner, false, $page, $limit);
        });
    }

    private function cacheKey(string $prefix, Request $request, array $extra = []): string
    {
        $version = $this->bannerCacheVersion();
        $params = array_filter(array_merge([
            'host' => $request->header('Host'),
            'version' => $version,
        ], $extra), static fn ($value) => $value !== null && $value !== '');

        ksort($params);

        return 'banner:v4:'.$prefix.':'.sha1(json_encode($params));
    }

    private function bannerCacheVersion(): int
    {
        return (int) Cache::get('banner:version', 1);
    }
}
