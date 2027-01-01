<?php

namespace Tests\Feature;

use App\Jobs\SendBannerActivationNotificationsJob;
use App\Jobs\SendBannerApplicationsOpenNotificationsJob;
use App\Models\Banner;
use App\Models\BannerWatchfaceApplication;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfacePriceBaseline;
use App\Services\TelegramBotService;
use App\Support\BannerApplicationsNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class BannerWatchfaceApplicationTest extends TestCase
{
    use RefreshDatabase;

    private function makeDeveloper(): User
    {
        $user = User::factory()->create([
            'brand_name' => 'Studio',
            'developer_verified_by_admin' => true,
        ]);
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        return $user;
    }

    private function makeAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    private function makeWatchface(User $developer): Watchface
    {
        return Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face',
            'slug' => 'face-'.uniqid(),
            'description' => 'desc',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
    }

    private function makeBanner(bool $accepts = true): Banner
    {
        return Banner::create([
            'title' => 'Подборка',
            'slug' => 'banner-'.uniqid(),
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => false,
            'accepts_applications' => $accepts,
            'sort_order' => 1,
        ]);
    }

    public function test_developer_can_submit_application_to_open_banner(): void
    {
        $developer = $this->makeDeveloper();
        $watchface = $this->makeWatchface($developer);
        $banner = $this->makeBanner(true);

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyBannerApplicationModeration')->once();
            $mock->shouldReceive('isEnabled')->andReturn(false);
        });

        $response = $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $watchface->id,
                'message' => 'Прошу добавить',
            ]);

        $response->assertCreated()
            ->assertJsonPath('application.status', 'pending');

        $this->assertDatabaseHas('banner_watchface_applications', [
            'banner_id' => $banner->id,
            'watchface_id' => $watchface->id,
            'developer_id' => $developer->id,
            'status' => 'pending',
        ]);
    }

    public function test_cannot_submit_to_closed_banner(): void
    {
        $developer = $this->makeDeveloper();
        $watchface = $this->makeWatchface($developer);
        $banner = $this->makeBanner(false);

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $watchface->id,
            ])
            ->assertStatus(422);
    }

    public function test_admin_approve_attaches_watchface(): void
    {
        $developer = $this->makeDeveloper();
        $admin = $this->makeAdmin();
        $watchface = $this->makeWatchface($developer);
        $banner = $this->makeBanner(true);

        $application = BannerWatchfaceApplication::create([
            'banner_id' => $banner->id,
            'watchface_id' => $watchface->id,
            'developer_id' => $developer->id,
            'status' => BannerWatchfaceApplication::STATUS_PENDING,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/banner-applications/'.$application->id.'/approve')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('banner_watchface', [
            'banner_id' => $banner->id,
            'watchface_id' => $watchface->id,
        ]);
        $this->assertDatabaseHas('banner_watchface_applications', [
            'id' => $application->id,
            'status' => 'approved',
        ]);
    }

    public function test_admin_reject_sets_status(): void
    {
        $developer = $this->makeDeveloper();
        $admin = $this->makeAdmin();
        $watchface = $this->makeWatchface($developer);
        $banner = $this->makeBanner(true);

        $application = BannerWatchfaceApplication::create([
            'banner_id' => $banner->id,
            'watchface_id' => $watchface->id,
            'developer_id' => $developer->id,
            'status' => BannerWatchfaceApplication::STATUS_PENDING,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/banner-applications/'.$application->id.'/reject', [
                'reason' => 'Не подходит',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('banner_watchface_applications', [
            'id' => $application->id,
            'status' => 'rejected',
            'admin_comment' => 'Не подходит',
        ]);
        $this->assertDatabaseMissing('banner_watchface', [
            'banner_id' => $banner->id,
            'watchface_id' => $watchface->id,
        ]);
    }

    public function test_open_banners_lists_only_accepting(): void
    {
        $developer = $this->makeDeveloper();
        $open = $this->makeBanner(true);
        $closed = $this->makeBanner(false);

        $response = $this->actingAs($developer, 'sanctum')
            ->getJson('/api/dev/banner-applications/open-banners')
            ->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($open->id, $ids);
        $this->assertNotContains($closed->id, $ids);
    }

    public function test_creating_banner_with_applications_dispatches_notice_even_if_inactive(): void
    {
        Bus::fake();
        $admin = $this->makeAdmin();
        $until = now()->addDays(5)->toDateString();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/banners', [
                'title' => 'Осенняя подборка',
                'slot' => Banner::SLOT_AFTER_TOP,
                'is_active' => false,
                'accepts_applications' => true,
                'applications_until' => $until,
            ])
            ->assertCreated()
            ->assertJsonPath('banner.applications_until', $until)
            ->assertJsonPath('banner.is_active', false);

        Bus::assertDispatched(SendBannerApplicationsOpenNotificationsJob::class);
        Bus::assertNotDispatched(SendBannerActivationNotificationsJob::class);
    }

    public function test_creating_banner_without_applications_does_not_notify_developers(): void
    {
        Bus::fake();
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/banners', [
                'title' => 'Закрытая',
                'slot' => Banner::SLOT_AFTER_NEW,
                'is_active' => false,
                'accepts_applications' => false,
                'applications_until' => now()->addDay()->toDateString(),
            ])
            ->assertCreated()
            ->assertJsonPath('banner.applications_until', null);

        Bus::assertNotDispatched(SendBannerApplicationsOpenNotificationsJob::class);
    }

    public function test_expired_application_window_is_closed(): void
    {
        $developer = $this->makeDeveloper();
        $watchface = $this->makeWatchface($developer);
        $banner = $this->makeBanner(true);
        $banner->forceFill(['applications_until' => now()->subDay()->toDateString()])->save();

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $watchface->id,
            ])
            ->assertStatus(422);

        $ids = collect(
            $this->actingAs($developer, 'sanctum')
                ->getJson('/api/dev/banner-applications/open-banners')
                ->json('data')
        )->pluck('id')->all();

        $this->assertNotContains($banner->id, $ids);
    }

    public function test_notice_mentions_deadline_or_open_ended_and_where_to_apply(): void
    {
        $dated = new Banner([
            'title' => 'Зима',
            'applications_until' => '2026-12-01',
        ]);
        $open = new Banner([
            'title' => 'Лето',
            'applications_until' => null,
        ]);

        $this->assertStringContainsString('01.12.2026', BannerApplicationsNotice::body($dated));
        $this->assertStringContainsString('любое время, пока висит баннер', BannerApplicationsNotice::body($open));
        $this->assertStringContainsString(BannerApplicationsNotice::APPLY_URL, BannerApplicationsNotice::body($dated));
        $this->assertStringContainsString(BannerApplicationsNotice::APPLY_URL, BannerApplicationsNotice::body($open));

        $limited = new Banner([
            'title' => 'Лето',
            'applications_per_developer' => 2,
        ]);
        $this->assertStringContainsString('до 2', BannerApplicationsNotice::body($limited));
    }

    public function test_creating_banner_without_developer_notice_does_not_dispatch(): void
    {
        Bus::fake();
        $admin = $this->makeAdmin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/banners', [
                'title' => 'Тихая подборка',
                'slot' => Banner::SLOT_AFTER_TOP,
                'is_active' => false,
                'accepts_applications' => true,
                'applications_per_developer' => 3,
                'notify_developers_on_applications' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('banner.applications_per_developer', 3)
            ->assertJsonPath('banner.notify_developers_on_applications', false);

        Bus::assertNotDispatched(SendBannerApplicationsOpenNotificationsJob::class);
    }

    public function test_enabling_developer_notice_on_existing_banner_dispatches_once(): void
    {
        Bus::fake();
        $admin = $this->makeAdmin();
        $banner = $this->makeBanner(false);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/admin/banners/'.$banner->id, [
                'accepts_applications' => true,
                'notify_developers_on_applications' => true,
            ])
            ->assertOk()
            ->assertJsonPath('banner.notify_developers_on_applications', true);

        Bus::assertDispatched(SendBannerApplicationsOpenNotificationsJob::class);

        Bus::fake();

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/admin/banners/'.$banner->id, [
                'title' => 'Подборка с заявками',
            ])
            ->assertOk();

        Bus::assertNotDispatched(SendBannerApplicationsOpenNotificationsJob::class);
    }

    public function test_developer_cannot_exceed_application_limit(): void
    {
        $developer = $this->makeDeveloper();
        $first = $this->makeWatchface($developer);
        $second = $this->makeWatchface($developer);
        $banner = $this->makeBanner(true);
        $banner->forceFill(['applications_per_developer' => 1])->save();

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyBannerApplicationModeration')->once();
            $mock->shouldReceive('isEnabled')->andReturn(false);
        });

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $first->id,
            ])
            ->assertCreated();

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $second->id,
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('banner_watchface_applications', [
            'banner_id' => $banner->id,
            'watchface_id' => $second->id,
        ]);
    }

    public function test_rejected_application_does_not_use_limit_slot(): void
    {
        $developer = $this->makeDeveloper();
        $rejectedFace = $this->makeWatchface($developer);
        $nextFace = $this->makeWatchface($developer);
        $banner = $this->makeBanner(true);
        $banner->forceFill(['applications_per_developer' => 1])->save();

        BannerWatchfaceApplication::create([
            'banner_id' => $banner->id,
            'watchface_id' => $rejectedFace->id,
            'developer_id' => $developer->id,
            'status' => BannerWatchfaceApplication::STATUS_REJECTED,
        ]);

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyBannerApplicationModeration')->once();
            $mock->shouldReceive('isEnabled')->andReturn(false);
        });

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $nextFace->id,
            ])
            ->assertCreated();
    }

    public function test_rejection_frees_one_slot_when_limit_is_two(): void
    {
        $developer = $this->makeDeveloper();
        $admin = $this->makeAdmin();
        $first = $this->makeWatchface($developer);
        $second = $this->makeWatchface($developer);
        $replacement = $this->makeWatchface($developer);
        $banner = $this->makeBanner(true);
        $banner->forceFill(['applications_per_developer' => 2])->save();

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyBannerApplicationModeration')->times(3);
            $mock->shouldReceive('isEnabled')->andReturn(false);
            $mock->shouldReceive('deleteModerationMessage')->zeroOrMoreTimes();
        });

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $first->id,
            ])
            ->assertCreated();
        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $second->id,
            ])
            ->assertCreated();

        $open = $this->actingAs($developer, 'sanctum')
            ->getJson('/api/dev/banner-applications/open-banners')
            ->assertOk()
            ->json('data.0');
        $this->assertSame(2, $open['applications_used']);
        $this->assertSame(0, $open['applications_remaining']);

        $rejected = BannerWatchfaceApplication::query()
            ->where('watchface_id', $first->id)
            ->firstOrFail();
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/banner-applications/'.$rejected->id.'/reject', [
                'reason' => 'Не подходит',
            ])
            ->assertOk();

        $openAfter = collect(
            $this->actingAs($developer, 'sanctum')
                ->getJson('/api/dev/banner-applications/open-banners')
                ->json('data')
        )->firstWhere('id', $banner->id);
        $this->assertSame(1, $openAfter['applications_used']);
        $this->assertSame(1, $openAfter['applications_remaining']);
        $this->assertNotContains($first->id, $openAfter['occupied_watchface_ids']);
        $this->assertContains($second->id, $openAfter['occupied_watchface_ids']);

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $first->id,
            ])
            ->assertCreated();

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $replacement->id,
            ])
            ->assertStatus(422);
    }

    public function test_black_friday_rules_block_unsuitable_watchfaces(): void
    {
        $developer = $this->makeDeveloper();
        $banner = $this->makeBanner(true);
        $banner->update([
            'application_terms' => 'Скидка от 50% на 7 дней, цена без изменений сутки.',
            'applications_min_discount_percent' => 50,
            'applications_min_discount_days' => 7,
            'applications_price_stable_hours' => 24,
            'applications_price_locked_since' => null,
        ]);

        $suitable = $this->makeDiscountedWatchface($developer, 200, 50, 7);
        WatchfacePriceBaseline::create([
            'watchface_id' => $suitable->id,
            'price' => 200,
            'recorded_on' => '2026-11-12',
        ]);
        $smallDiscount = $this->makeDiscountedWatchface($developer, 200, 40, 7);
        $shortDiscount = $this->makeDiscountedWatchface($developer, 200, 50, 3);
        $repriced = $this->makeDiscountedWatchface($developer, 200, 50, 7);
        WatchfacePriceBaseline::create([
            'watchface_id' => $repriced->id,
            'price' => 180,
            'recorded_on' => '2026-11-12',
            'changed_at' => now()->subHours(2),
        ]);

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyBannerApplicationModeration')->once();
            $mock->shouldReceive('isEnabled')->andReturn(false);
        });

        $open = $this->actingAs($developer, 'sanctum')
            ->getJson('/api/dev/banner-applications/open-banners')
            ->assertOk()
            ->json('data.0');
        $this->assertSame('Скидка от 50% на 7 дней, цена без изменений сутки.', $open['application_terms']);
        $rules = collect($open['watchface_rules'])->keyBy('id');
        $this->assertTrue($rules[$suitable->id]['eligible']);
        $this->assertFalse($rules[$smallDiscount->id]['eligible']);
        $this->assertFalse($rules[$shortDiscount->id]['eligible']);
        $this->assertFalse($rules[$repriced->id]['eligible']);

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $smallDiscount->id,
            ])
            ->assertStatus(422);

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $repriced->id,
            ])
            ->assertStatus(422);

        $this->actingAs($developer, 'sanctum')
            ->postJson('/api/dev/banner-applications', [
                'banner_id' => $banner->id,
                'watchface_id' => $suitable->id,
            ])
            ->assertCreated();

        WatchfacePriceBaseline::query()->where('watchface_id', $suitable->id)->update([
            'changed_at' => now()->subHour(),
        ]);
        $application = BannerWatchfaceApplication::query()->where('watchface_id', $suitable->id)->firstOrFail();
        $this->actingAs($this->makeAdmin(), 'sanctum')
            ->postJson('/api/admin/banner-applications/'.$application->id.'/approve')
            ->assertStatus(422);
        $this->assertDatabaseMissing('banner_watchface', [
            'banner_id' => $banner->id,
            'watchface_id' => $suitable->id,
        ]);
    }

    private function makeDiscountedWatchface(User $developer, int $price, int $percent, int $days = 7): Watchface
    {
        return Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face '.$percent,
            'slug' => 'face-'.uniqid(),
            'description' => 'desc',
            'price' => $price,
            'discount_price' => (int) round($price * (1 - $percent / 100)),
            'discount_percent' => $percent,
            'discount_start_at' => now('Europe/Moscow')->startOfDay(),
            'discount_end_at' => now('Europe/Moscow')->startOfDay()->addDays($days),
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
    }
}
