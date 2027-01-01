<?php

namespace Tests\Feature;

use App\Mail\DeveloperRevenuePayoutNotification;
use App\Models\DeveloperRevenuePayout;
use App\Models\MaxChat;
use App\Models\TelegramChat;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeveloperRevenuePayoutNotifyTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    public function test_unpaid_revenue_includes_only_unpaid_closed_months(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        Mail::fake();
        Http::fake();
        config(['watchapps.platform_fee' => 0.30]);

        $admin = $this->createAdmin();
        $developer = User::factory()->create([
            'brand_name' => 'Example Faces',
            'payment_details' => ['card_number' => '0000000000000001', 'bank_name' => 'Example Bank'],
            'payment_approved_by_admin' => true,
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Payout Test Face',
            'slug' => 'payout-test-face',
            'price' => 100,
            'status' => 'published',
        ]);

        foreach ([
            ['2026-08-01 00:00:00', 90, false, false],
            ['2026-09-01 00:00:00', 70, false, false],
            ['2026-11-30 23:59:59', 120, false, false],
            ['2026-11-01 00:00:00', 90, true, false],
            ['2026-11-02 00:00:00', 90, false, true],
            ['2026-12-01 00:00:00', 90, false, false],
        ] as $index => [$date, $revenue, $refunded, $adminGrant]) {
            $sale = new WatchfaceSale([
                'watchface_id' => $watchface->id,
                'developer_id' => $developer->id,
                'user_id' => $buyer->id,
                'price' => 100,
                'currency' => 'RUB',
                'order_id' => "payout-test-{$index}",
                'developer_revenue' => $revenue,
                'refunded_at' => $refunded ? now() : null,
                'is_admin_grant' => $adminGrant,
            ]);
            $sale->created_at = $date;
            $sale->save();
        }

        DeveloperRevenuePayout::create([
            'developer_id' => $developer->id,
            'month_key' => '2026-08',
            'paid_at' => now(),
            'paid_by_admin_id' => $admin->id,
        ]);

        Sanctum::actingAs($buyer);
        $this->getJson('/api/admin/developers/payouts')->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/developers/payouts')
            ->assertOk()
            ->assertExactJson(['data' => [[
                'id' => $developer->id,
                'brand' => 'Example Faces',
                'card_number' => '0000000000000001',
                'bank_name' => 'Example Bank',
                'payment_approved' => true,
                'developer_revenue' => 190,
                'month_keys' => ['2026-09', '2026-11'],
            ]]]);

        $url = "/api/admin/developers/{$developer->id}/revenue/paid-months";
        $this->postJson($url, ['month_keys' => ['2026-11', '2026-12']])->assertUnprocessable();
        $this->assertDatabaseCount('developer_revenue_payouts', 1);

        $months = ['month_keys' => ['2026-09', '2026-11']];
        $this->postJson($url, $months)->assertOk();
        $this->postJson($url, $months)->assertOk();

        Mail::assertSent(DeveloperRevenuePayoutNotification::class, 2);
        $this->assertDatabaseCount('developer_revenue_payouts', 3);
        $this->getJson('/api/admin/developers/payouts')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_mark_revenue_paid_notifies_email_telegram_and_max(): void
    {
        Mail::fake();

        config([
            'services.telegram.bot_token' => 'tg-token',
            'services.telegram.proxy' => null,
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.max.sales_bot_token' => 'max-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        $admin = $this->createAdmin();
        $developer = User::factory()->create(['email' => 'dev-payout@example.com']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        TelegramChat::create([
            'chat_id' => 900001,
            'bot_type' => 'sales',
            'type' => 'private',
            'developer_id' => $developer->id,
            'developer_confirmed_at' => now(),
            'sales_reports_enabled' => true,
            'is_active' => true,
        ]);

        MaxChat::create([
            'chat_id' => '900002',
            'bot_type' => 'sales',
            'type' => 'private',
            'developer_id' => $developer->id,
            'developer_confirmed_at' => now(),
            'sales_reports_enabled' => true,
            'is_active' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/developers/{$developer->id}/revenue/paid", [
            'month_key' => '2026-08',
        ])->assertOk()->assertJsonPath('success', true);

        Mail::assertSent(DeveloperRevenuePayoutNotification::class);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org')
            && str_contains($request->url(), 'sendMessage')
            && str_contains((string) $request['text'], 'Выплата дохода с WatchApps'));

        Http::assertSent(fn ($request) => str_contains($request->url(), 'platform-api.max.ru/messages')
            && str_contains((string) ($request['text'] ?? ''), 'Выплата дохода с WatchApps'));
    }

    public function test_second_mark_does_not_resend_notifications(): void
    {
        Mail::fake();
        Http::fake();

        config([
            'services.telegram.bot_token' => 'tg-token',
            'services.max.sales_bot_token' => 'max-token',
        ]);

        $admin = $this->createAdmin();
        $developer = User::factory()->create(['email' => 'dev-payout2@example.com']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/developers/{$developer->id}/revenue/paid", [
            'month_key' => '2026-08',
        ])->assertOk();

        Mail::assertSent(DeveloperRevenuePayoutNotification::class, 1);

        $this->postJson("/api/admin/developers/{$developer->id}/revenue/paid", [
            'month_key' => '2026-08',
        ])->assertOk();

        Mail::assertSent(DeveloperRevenuePayoutNotification::class, 1);
        Http::assertNothingSent();
    }
}
