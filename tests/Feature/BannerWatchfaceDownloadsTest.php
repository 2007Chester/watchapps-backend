<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceSale;
use App\Services\BannerFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class BannerWatchfaceDownloadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_banner_watchfaces_include_downloads_count(): void
    {
        Cache::flush();

        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Banner Stats Face',
            'slug' => 'banner-stats-face-'.uniqid(),
            'description' => 'test',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => 'wff-banner-test.bin',
            'original_name' => 'face.wff',
            'mime' => 'application/octet-stream',
            'size' => 10,
        ]);

        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'type' => 'wff',
            'validation_status' => 'valid',
            'validation_token' => 'token-banner-test',
        ]);

        WatchfaceDownload::create([
            'watchface_id' => $watchface->id,
            'user_id' => User::factory()->create()->id,
            'ip' => '127.0.0.1',
        ]);
        WatchfaceDownload::create([
            'watchface_id' => $watchface->id,
            'user_id' => User::factory()->create()->id,
            'ip' => '127.0.0.1',
        ]);
        WatchfaceDownload::create([
            'watchface_id' => $watchface->id,
            'user_id' => null,
            'ip' => '10.0.0.1',
        ]);

        $banner = Banner::create([
            'title' => 'Тестовый баннер',
            'slug' => 'banner-downloads-test',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
        ]);
        $banner->watchfaces()->attach($watchface->id, ['position' => 0]);

        $formatted = app(BannerFormatter::class)->format($banner);
        $card = collect($formatted['watchfaces'])->firstWhere('id', $watchface->id);

        $this->assertNotNull($card);
        $this->assertSame(3, (int) $card['downloads_count']);

        $this->getJson('/api/catalog/banner/banner-downloads-test')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $watchface->id,
                'downloads_count' => 3,
            ]);
    }

    public function test_banner_paid_watchface_shows_purchases_as_downloads_count(): void
    {
        Cache::flush();

        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Paid Banner Face',
            'slug' => 'paid-banner-face-'.uniqid(),
            'description' => 'test',
            'price' => 199,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        $buyerA = User::factory()->create();
        $buyerB = User::factory()->create();
        WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyerA->id,
            'developer_id' => $developer->id,
            'price' => 199,
            'currency' => 'RUB',
            'confirmed_at' => now(),
        ]);
        WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyerB->id,
            'developer_id' => $developer->id,
            'price' => 199,
            'currency' => 'RUB',
            'confirmed_at' => now(),
        ]);

        // Скачивания есть, но для платных в карточке показываем число покупок
        WatchfaceDownload::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyerA->id,
            'ip' => '127.0.0.1',
        ]);

        $banner = Banner::create([
            'title' => 'Платный баннер',
            'slug' => 'banner-purchases-test',
            'slot' => Banner::SLOT_AFTER_NEW,
            'is_active' => true,
        ]);
        $banner->watchfaces()->attach($watchface->id, ['position' => 0]);

        $formatted = app(BannerFormatter::class)->format($banner);
        $card = collect($formatted['watchfaces'])->firstWhere('id', $watchface->id);

        $this->assertNotNull($card);
        $this->assertSame(2, (int) $card['downloads_count']);
    }

    public function test_banner_detail_supports_page_and_limit(): void
    {
        Cache::flush();

        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $banner = Banner::create([
            'title' => 'Пагинация баннера',
            'slug' => 'banner-pagination-test',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
        ]);

        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $watchface = Watchface::create([
                'developer_id' => $developer->id,
                'title' => "Banner Page Face {$i}",
                'slug' => 'banner-page-face-'.$i.'-'.uniqid(),
                'description' => 'test',
                'price' => 0,
                'is_free' => true,
                'type' => 'watchface',
                'status' => 'published',
            ]);
            $banner->watchfaces()->attach($watchface->id, ['position' => $i]);
            $ids[] = $watchface->id;
        }

        $page1 = $this->getJson('/api/catalog/banner/banner-pagination-test?page=1&limit=2')
            ->assertOk()
            ->json();

        $this->assertSame(5, (int) $page1['watchfaces_count']);
        $this->assertCount(2, $page1['watchfaces']);

        $page2 = $this->getJson('/api/catalog/banner/banner-pagination-test?page=2&limit=2')
            ->assertOk()
            ->json();

        $this->assertCount(2, $page2['watchfaces']);
        $this->assertNotEquals(
            $page1['watchfaces'][0]['id'],
            $page2['watchfaces'][0]['id']
        );

        $page3 = $this->getJson('/api/catalog/banner/banner-pagination-test?page=3&limit=2')
            ->assertOk()
            ->json();

        $this->assertCount(1, $page3['watchfaces']);
    }

    public function test_banner_watchfaces_are_shuffled_once_per_day(): void
    {
        Cache::flush();

        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $banner = Banner::create([
            'title' => 'Суточное перемешивание',
            'slug' => 'banner-daily-shuffle',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
        ]);

        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $watchface = Watchface::create([
                'developer_id' => $developer->id,
                'title' => "Shuffle Face {$i}",
                'slug' => 'shuffle-face-'.$i.'-'.uniqid(),
                'description' => 'test',
                'price' => 0,
                'is_free' => true,
                'type' => 'watchface',
                'status' => 'published',
            ]);
            $banner->watchfaces()->attach($watchface->id, ['position' => $i]);
            $ids[] = $watchface->id;
        }

        $formatter = app(BannerFormatter::class);

        Carbon::setTestNow(Carbon::parse('2026-11-12 15:00:00', config('app.timezone')));
        $manual = collect($formatter->format($banner->fresh())['watchfaces'])->pluck('id')->all();
        $this->assertSame($ids, $manual);

        $banner->forceFill(['shuffle_daily' => true])->save();

        Carbon::setTestNow(Carbon::parse('2026-11-12 15:00:00', config('app.timezone')));
        $dayOne = collect($formatter->format($banner->fresh())['watchfaces'])->pluck('id')->all();
        $dayOneAgain = collect($formatter->format($banner->fresh())['watchfaces'])->pluck('id')->all();

        Carbon::setTestNow(Carbon::parse('2026-11-13 09:00:00', config('app.timezone')));
        $dayTwo = collect($formatter->format($banner->fresh())['watchfaces'])->pluck('id')->all();
        $preview = collect($formatter->format($banner->fresh(), true)['watchfaces'])->pluck('id')->all();

        Carbon::setTestNow();

        $this->assertSame($dayOne, $dayOneAgain);
        $this->assertEqualsCanonicalizing($ids, $dayOne);
        $this->assertEqualsCanonicalizing($ids, $dayTwo);
        $this->assertNotSame($dayOne, $dayTwo);
        $this->assertNotSame($ids, $dayOne);
        $this->assertFalse($this->isRotation($dayOne, $dayTwo));
        $this->assertSame(array_slice($dayTwo, 0, BannerFormatter::PREVIEW_LIMIT), $preview);

        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-11-13 09:00:00', config('app.timezone')));
        $page1 = $this->getJson('/api/catalog/banner/banner-daily-shuffle?page=1&limit=4')
            ->assertOk()
            ->json('watchfaces');
        $page2 = $this->getJson('/api/catalog/banner/banner-daily-shuffle?page=2&limit=4')
            ->assertOk()
            ->json('watchfaces');
        Carbon::setTestNow();

        $this->assertSame(
            array_slice($dayTwo, 0, 4),
            collect($page1)->pluck('id')->all()
        );
        $this->assertSame(
            array_slice($dayTwo, 4, 4),
            collect($page2)->pluck('id')->all()
        );
    }

    /**
     * @param  list<int>  $left
     * @param  list<int>  $right
     */
    private function isRotation(array $left, array $right): bool
    {
        if (count($left) !== count($right) || $left === []) {
            return false;
        }

        $doubled = array_merge($left, $left);

        return array_slice($doubled, array_search($right[0], $left, true), count($right)) === $right;
    }
}
