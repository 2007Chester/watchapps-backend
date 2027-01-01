<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Subscription;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogWatchfaceRankingTest extends TestCase
{
    use RefreshDatabase;

    private function createPublishedWatchface(User $developer, array $attrs = []): Watchface
    {
        $watchface = Watchface::create(array_merge([
            'developer_id' => $developer->id,
            'title' => 'Rank Face',
            'slug' => 'rank-face-'.uniqid(),
            'description' => 'test',
            'price' => 199,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
            'first_published_at' => now()->subDays(10),
        ], $attrs));

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => 'wff-'.$watchface->id.'.bin',
            'original_name' => 'face.wff',
            'mime' => 'application/octet-stream',
            'size' => 10,
        ]);

        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'type' => 'wff',
            'validation_status' => 'valid',
            'validation_token' => 'token-'.$watchface->id,
        ]);

        return $watchface->fresh();
    }

    private function addSale(Watchface $watchface, float $price, $createdAt): void
    {
        $buyer = User::factory()->create();
        $sale = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $watchface->developer_id,
            'price' => $price,
            'currency' => 'RUB',
            'order_id' => 'ord-'.uniqid(),
            'developer_revenue' => $price * 0.7,
            'platform_revenue' => $price * 0.3,
            'platform_fee_percent' => 30,
            'confirmed_at' => $createdAt,
        ]);
        $sale->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();
    }

    public function test_top_prefers_recent_sales_over_old_sales_and_lifetime_downloads(): void
    {
        $developer = User::factory()->create(['brand_name' => 'Rank Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $oldHit = $this->createPublishedWatchface($developer, [
            'title' => 'Old Hit',
            'slug' => 'old-hit-'.uniqid(),
            'first_published_at' => now()->subDays(40),
        ]);
        Watchface::query()->whereKey($oldHit->id)->update([
            'created_at' => now()->subDays(40),
            'updated_at' => now()->subDays(40),
        ]);

        // Много старых продаж и вечные скачивания — раньше держали топ
        for ($i = 0; $i < 5; $i++) {
            $this->addSale($oldHit, 300, now()->subDays(20));
        }
        for ($i = 0; $i < 50; $i++) {
            $dl = WatchfaceDownload::create([
                'watchface_id' => $oldHit->id,
                'user_id' => User::factory()->create()->id,
                'ip' => '1.1.1.'.$i,
            ]);
            $dl->forceFill([
                'created_at' => now()->subDays(30),
                'updated_at' => now()->subDays(30),
            ])->save();
        }

        $rising = $this->createPublishedWatchface($developer, [
            'title' => 'Rising',
            'slug' => 'rising-'.uniqid(),
            'first_published_at' => now()->subDays(5),
        ]);
        Watchface::query()->whereKey($rising->id)->update([
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);
        $this->addSale($rising, 199, now()->subHours(2));
        $this->addSale($rising, 199, now()->subHours(1));

        $response = $this->getJson('/api/catalog/top?limit=50');
        $response->assertOk();
        $ids = collect($response->json())->pluck('id')->all();

        $this->assertSame($rising->id, $ids[0], 'Свежие продажи должны быть выше старого хита');
        $this->assertContains($oldHit->id, $ids);
    }

    public function test_top_gives_novelty_boost_to_fresh_watchface(): void
    {
        $developer = User::factory()->create(['brand_name' => 'Novelty Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $stale = $this->createPublishedWatchface($developer, [
            'title' => 'Stale',
            'slug' => 'stale-'.uniqid(),
            'first_published_at' => now()->subDays(60),
            'price' => 100,
        ]);
        Watchface::query()->whereKey($stale->id)->update([
            'created_at' => now()->subDays(60),
            'updated_at' => now()->subDays(60),
        ]);
        $this->addSale($stale, 100, now()->subDays(25));

        $fresh = $this->createPublishedWatchface($developer, [
            'title' => 'Fresh',
            'slug' => 'fresh-'.uniqid(),
            'first_published_at' => now()->subHours(6),
            'price' => 100,
        ]);

        $response = $this->getJson('/api/catalog/top?limit=50');
        $response->assertOk();
        $ids = collect($response->json())->pluck('id')->all();

        $this->assertSame($fresh->id, $ids[0]);
    }

    public function test_category_uses_same_ranking(): void
    {
        $developer = User::factory()->create(['brand_name' => 'Cat Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $category = Category::create([
            'name' => 'Test Cat',
            'slug' => 'test-cat-'.uniqid(),
            'type' => 'watchface',
            'sort_order' => 1,
        ]);

        $low = $this->createPublishedWatchface($developer, [
            'slug' => 'cat-low-'.uniqid(),
            'first_published_at' => now()->subDays(14),
        ]);
        $high = $this->createPublishedWatchface($developer, [
            'slug' => 'cat-high-'.uniqid(),
            'first_published_at' => now()->subDays(14),
        ]);
        $category->watchfaces()->attach([$low->id, $high->id]);

        $this->addSale($high, 250, now()->subHours(3));

        $response = $this->getJson('/api/catalog/category/'.$category->slug.'?limit=50');
        $response->assertOk();
        $ids = collect($response->json())->pluck('id')->all();

        $this->assertSame($high->id, $ids[0]);
    }

    public function test_developer_previews_rank_and_limit_each_brand_independently(): void
    {
        $developer = User::factory()->create();
        $otherDeveloper = User::factory()->create();
        $popular = $this->createPublishedWatchface($developer);
        $this->addSale($popular, 199, now());

        foreach (range(1, 10) as $unused) {
            $this->createPublishedWatchface($developer);
        }

        foreach (User::factory()->count(2)->create() as $subscriber) {
            Subscription::create(['user_id' => $subscriber->id, 'developer_id' => $developer->id]);
        }

        $otherFace = $this->createPublishedWatchface($otherDeveloper);
        $this->createPublishedWatchface($otherDeveloper, ['status' => 'draft']);

        $response = $this->getJson('/api/catalog/developers?include_watchfaces=1')->assertOk();
        $sections = collect($response->json())->keyBy('id');
        $previews = collect($sections[$developer->id]['popular_watchfaces'])->pluck('id')->all();
        $expected = $this->getJson("/api/developer/{$developer->id}/watchfaces")->assertOk()->json('watchfaces');

        $this->assertCount(10, $previews);
        $this->assertSame(11, $sections[$developer->id]['watchfaces_count']);
        $this->assertSame(2, $sections[$developer->id]['subscribers_count']);
        $this->assertSame(1, $sections[$otherDeveloper->id]['watchfaces_count']);
        $this->assertSame(0, $sections[$otherDeveloper->id]['subscribers_count']);
        $this->assertSame($popular->id, $previews[0]);
        $this->assertSame(array_column(array_slice($expected, 0, 10), 'id'), $previews);
        $this->assertSame([$otherFace->id], array_column($sections[$otherDeveloper->id]['popular_watchfaces'], 'id'));
        $this->getJson('/api/catalog/developers')->assertOk()->assertJsonMissingPath('0.popular_watchfaces');
    }

    public function test_developer_images_are_cached_for_the_request_asset_host(): void
    {
        $developer = User::factory()->create();
        $watchface = $this->createPublishedWatchface($developer);
        $image = Upload::create([
            'user_id' => $developer->id,
            'filename' => 'brand-image.png',
            'original_name' => 'brand-image.png',
            'mime' => 'image/png',
            'size' => 10,
        ]);
        $developer->update(['logo_upload_id' => $image->id]);
        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $image->id,
            'type' => 'icon',
        ]);

        foreach (['127.0.0.1', 'watchapps.ru'] as $host) {
            $url = "https://{$host}/storage/uploads/brand-image.png";
            $this->getJson("https://{$host}/api/catalog/developers?include_watchfaces=1")
                ->assertOk()
                ->assertJsonPath('0.logo_url', $url)
                ->assertJsonPath('0.popular_watchfaces.0.icon', $url);
        }
    }
}
