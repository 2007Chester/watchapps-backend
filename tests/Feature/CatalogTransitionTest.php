<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\CatalogTransitionEvent;
use App\Models\Category;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogTransitionTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    public function test_guest_can_track_transition(): void
    {
        $response = $this->postJson('/api/track/transition', [
            'event' => 'click',
            'target_type' => 'banner',
            'target_id' => 1,
            'target_key' => 'summer',
            'source_type' => 'home',
            'platform' => 'web',
        ]);

        $response->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseHas('catalog_transition_events', [
            'event' => 'click',
            'target_type' => 'banner',
            'target_id' => 1,
            'target_key' => 'summer',
            'source_type' => 'home',
            'platform' => 'web',
        ]);
    }

    public function test_android_platform_is_stored(): void
    {
        $this->postJson('/api/track/transition', [
            'event' => 'click',
            'target_type' => 'watchface',
            'target_key' => 'demo-wf',
            'platform' => 'android',
        ])->assertOk();

        $this->assertDatabaseHas('catalog_transition_events', [
            'target_key' => 'demo-wf',
            'platform' => 'android',
        ]);
    }

    public function test_missing_platform_inferred_from_okhttp_user_agent(): void
    {
        $this->withHeader('User-Agent', 'okhttp/4.12.0')
            ->postJson('/api/track/transition', [
                'event' => 'click',
                'target_type' => 'watchface',
                'target_key' => 'from-app',
            ])
            ->assertOk();

        $this->assertDatabaseHas('catalog_transition_events', [
            'target_key' => 'from-app',
            'platform' => 'android',
        ]);
    }

    public function test_track_requires_target_id_or_key(): void
    {
        $this->postJson('/api/track/transition', [
            'event' => 'open',
            'target_type' => 'category',
        ])->assertStatus(422);
    }

    public function test_admin_transitions_stats(): void
    {
        $admin = $this->createAdmin();
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $banner = Banner::create([
            'title' => 'Лето',
            'slug' => 'leto',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $category = Category::create([
            'name' => 'Спорт',
            'slug' => 'sport',
            'type' => 'watchface',
            'sort_order' => 1,
        ]);
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Тест',
            'slug' => 'test-wf',
            'description' => 'desc',
            'status' => 'published',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
        ]);

        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'banner',
            'target_id' => $banner->id,
            'target_key' => $banner->slug,
            'source_type' => 'home',
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'open',
            'target_type' => 'banner',
            'target_id' => $banner->id,
            'target_key' => $banner->slug,
            'source_type' => 'home',
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'category',
            'target_id' => $category->id,
            'target_key' => $category->slug,
            'source_type' => 'home',
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'catalog_section',
            'target_key' => 'top',
            'source_type' => 'home',
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'watchface',
            'target_id' => $watchface->id,
            'target_key' => $watchface->slug,
            'source_type' => 'banner',
            'source_id' => $banner->id,
            'source_key' => $banner->slug,
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'banner',
            'target_id' => $banner->id,
            'target_key' => $banner->slug,
            'source_type' => 'home',
            'platform' => 'android',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/transitions?period_days=30');
        $response->assertOk()
            ->assertJsonPath('summary.banner_clicks', 2)
            ->assertJsonPath('summary.banner_opens', 1)
            ->assertJsonPath('summary.category_clicks', 1)
            ->assertJsonPath('summary.section_clicks', 1)
            ->assertJsonPath('summary.watchface_clicks', 1)
            ->assertJsonPath('platform_totals.web', 5)
            ->assertJsonPath('platform_totals.android', 1);

        $webOnly = $this->getJson('/api/admin/transitions?period_days=30&platform=web');
        $webOnly->assertOk()
            ->assertJsonPath('platform', 'web')
            ->assertJsonPath('summary.banner_clicks', 1)
            ->assertJsonPath('summary.watchface_clicks', 1);

        $androidOnly = $this->getJson('/api/admin/transitions?period_days=30&platform=android');
        $androidOnly->assertOk()
            ->assertJsonPath('platform', 'android')
            ->assertJsonPath('summary.banner_clicks', 1)
            ->assertJsonPath('summary.watchface_clicks', 0);

        $banners = $response->json('banners');
        $this->assertNotEmpty($banners);
        $this->assertSame(1, $banners[0]['watchface_clicks_from']);

        $top = $response->json('top_watchfaces');
        $this->assertSame($watchface->id, $top[0]['id']);
        $this->assertSame($watchface->slug, $top[0]['slug']);
        $this->assertArrayHasKey('icon', $top[0]);
        $this->assertSame(1, $top[0]['by_source']['banner']);
        $this->assertNotEmpty($top[0]['sources']);
        $this->assertSame('banner', $top[0]['sources'][0]['type']);
        $this->assertSame($banner->id, $top[0]['sources'][0]['id']);
        $this->assertSame('Подборка «'.$banner->title.'»', $top[0]['sources'][0]['label']);
        $this->assertSame(1, $top[0]['sources'][0]['clicks']);
    }

    public function test_top_watchfaces_sources_show_category_and_banner_names(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Source Labels Face',
            'slug' => 'source-labels-face-'.uniqid(),
            'description' => 'test',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        $banner = Banner::create([
            'title' => 'Летняя подборка',
            'slug' => 'summer-sources-'.uniqid(),
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $category = Category::create([
            'name' => 'Спорт',
            'slug' => 'sport-sources-'.uniqid(),
            'type' => 'watchface',
            'sort_order' => 1,
        ]);

        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'watchface',
            'target_id' => $watchface->id,
            'target_key' => $watchface->slug,
            'source_type' => 'banner',
            'source_id' => $banner->id,
            'source_key' => $banner->slug,
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'watchface',
            'target_id' => $watchface->id,
            'target_key' => $watchface->slug,
            'source_type' => 'category',
            'source_id' => $category->id,
            'source_key' => $category->slug,
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'watchface',
            'target_id' => $watchface->id,
            'target_key' => $watchface->slug,
            'source_type' => 'catalog_section',
            'source_key' => 'top',
            'platform' => 'web',
        ]);

        Sanctum::actingAs($admin);

        $top = $this->getJson('/api/admin/transitions?period_days=30&platform=web')
            ->assertOk()
            ->json('top_watchfaces');

        $this->assertSame($watchface->id, $top[0]['id']);
        $labels = collect($top[0]['sources'])->pluck('label')->all();
        $this->assertContains('Подборка «Летняя подборка»', $labels);
        $this->assertContains('Категория «Спорт»', $labels);
        $this->assertContains('Популярные', $labels);
    }

    public function test_app_store_button_clicks_appear_in_admin_stats(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);

        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'app_store',
            'target_key' => 'header',
            'source_type' => 'other',
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'app_store',
            'target_key' => 'header',
            'source_type' => 'other',
            'platform' => 'web',
        ]);
        CatalogTransitionEvent::create([
            'event' => 'click',
            'target_type' => 'app_store',
            'target_key' => 'footer',
            'source_type' => 'other',
            'platform' => 'web',
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/transitions?period_days=30&platform=web');
        $response->assertOk()
            ->assertJsonPath('summary.app_store_clicks', 3);

        $placements = collect($response->json('app_store'))->keyBy('key');
        $this->assertSame(2, $placements['header']['clicks']);
        $this->assertSame(1, $placements['footer']['clicks']);
        $this->assertSame('Шапка', $placements['header']['title']);
        $this->assertSame('Подвал', $placements['footer']['title']);
    }

    public function test_android_platform_is_accepted(): void
    {
        $this->postJson('/api/track/transition', [
            'event' => 'click',
            'target_type' => 'watchface',
            'target_id' => 42,
            'target_key' => 'face',
            'source_type' => 'home',
            'platform' => 'android',
        ])->assertOk();

        $this->assertDatabaseHas('catalog_transition_events', [
            'target_type' => 'watchface',
            'target_id' => 42,
            'platform' => 'android',
        ]);
    }

    public function test_admin_stats_attribute_purchase_after_watchface_click(): void
    {
        $admin = $this->createAdmin();
        $buyer = User::factory()->create();
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $banner = Banner::create([
            'title' => 'Акция',
            'slug' => 'akcia',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face',
            'slug' => 'face-buy',
            'description' => 'desc',
            'status' => 'published',
            'price' => 199,
            'is_free' => false,
            'type' => 'watchface',
        ]);

        $clickAt = Carbon::now()->subHours(2);
        $paidAt = Carbon::now()->subHour();

        $click = new CatalogTransitionEvent([
            'event' => 'click',
            'target_type' => 'watchface',
            'target_id' => $watchface->id,
            'target_key' => $watchface->slug,
            'source_type' => 'banner',
            'source_id' => $banner->id,
            'source_key' => $banner->slug,
            'platform' => 'web',
            'user_id' => $buyer->id,
        ]);
        $click->timestamps = false;
        $click->created_at = $clickAt;
        $click->updated_at = $clickAt;
        $click->save();

        $sale = new WatchfaceSale([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 199,
            'currency' => 'RUB',
            'order_id' => 'wf-test-buy-1',
            'developer_revenue' => 139.3,
            'platform_revenue' => 59.7,
            'platform_fee_percent' => 0.3,
            'confirmed_at' => $paidAt,
            'is_admin_grant' => false,
        ]);
        $sale->timestamps = false;
        $sale->created_at = $paidAt;
        $sale->updated_at = $paidAt;
        $sale->save();

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/admin/transitions?period_days=30&platform=web');
        $response->assertOk()
            ->assertJsonPath('summary.watchface_clicks', 1)
            ->assertJsonPath('summary.watchface_purchases', 1)
            ->assertJsonPath('summary.purchase_attribution_hours', 24);

        $top = $response->json('top_watchfaces');
        $this->assertSame(1, $top[0]['purchases']);
        $this->assertSame(1.0, (float) $top[0]['purchase_conversion']);

        $banners = $response->json('banners');
        $this->assertSame(1, $banners[0]['purchases_from']);
    }
}
