<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VipSubscription;
use App\Services\VipSubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VipSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.tinkoff.terminal_key' => 'test_terminal',
            'services.tinkoff.password' => 'test_password',
            'services.vip.price_month_rub' => 100,
            'services.vip.price_year_rub' => 840,
            'services.vip.price_rub' => 100,
        ]);
    }

    public function test_is_vip_respects_expires_at(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->subDay(),
        ]);
        $this->assertFalse($user->isVip());

        $user->forceFill(['vip_expires_at' => now()->addDay()])->save();
        $this->assertTrue($user->fresh()->isVip());

        $user->forceFill(['vip_expires_at' => null])->save();
        $this->assertTrue($user->fresh()->isVip());
    }

    public function test_subscribe_init_returns_payment_url(): void
    {
        Http::fake([
            'securepay.tinkoff.ru/v2/Init' => Http::response([
                'Success' => true,
                'PaymentId' => 'pay-vip-1',
                'PaymentURL' => 'https://securepay.tinkoff.ru/pay/vip',
            ], 200),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/vip/subscribe', ['consent' => true]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment_url', 'https://securepay.tinkoff.ru/pay/vip');

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/v2/Init')) {
                return false;
            }
            $data = $request->data();

            return ($data['Recurrent'] ?? null) === 'Y'
                && ($data['OperationInitiatorType'] ?? null) === '1'
                && ! empty($data['CustomerKey'])
                && ($data['NotificationURL'] ?? null) === 'https://watchapps.ru/api/payments/tinkoff/callback';
        });

        $this->assertDatabaseHas('vip_subscriptions', [
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_PENDING,
            'customer_key' => 'user-'.$user->id,
            'amount_kopecks' => 10000,
            'plan' => VipSubscription::PLAN_MONTH,
        ]);
    }

    public function test_subscribe_year_plan(): void
    {
        Http::fake([
            'securepay.tinkoff.ru/v2/Init' => Http::response([
                'Success' => true,
                'PaymentId' => 'pay-vip-year',
                'PaymentURL' => 'https://securepay.tinkoff.ru/pay/vip-year',
            ], 200),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/vip/subscribe', [
            'consent' => true,
            'plan' => 'year',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('plan', 'year');

        $this->assertDatabaseHas('vip_subscriptions', [
            'user_id' => $user->id,
            'plan' => VipSubscription::PLAN_YEAR,
            'amount_kopecks' => 84000,
            'status' => VipSubscription::STATUS_PENDING,
        ]);
    }

    public function test_activate_year_plan_adds_one_year(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        $orderId = 'vip-user-'.$user->id.'-'.time();

        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_PENDING,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_YEAR,
            'customer_key' => 'user-'.$user->id,
            'parent_order_id' => $orderId,
            'amount_kopecks' => 84000,
            'currency' => 'RUB',
        ]);

        app(VipSubscriptionService::class)->handlePaymentSuccess(
            $orderId,
            'pay-year',
            'rebill-year',
            84000
        );

        $user->refresh();
        $this->assertTrue($user->isVip());
        $this->assertTrue($user->vip_expires_at->greaterThan(now()->addMonths(11)));

        $sub = VipSubscription::where('user_id', $user->id)->first();
        $this->assertSame(VipSubscription::PLAN_YEAR, $sub->plan);
        $this->assertSame(VipSubscription::STATUS_ACTIVE, $sub->status);
    }

    public function test_subscribe_requires_consent(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // Явный отказ — 422.
        $this->postJson('/api/vip/subscribe', ['consent' => false])
            ->assertStatus(422);
    }

    public function test_subscribe_month_without_consent_field_still_works(): void
    {
        Http::fake([
            'securepay.tinkoff.ru/v2/Init' => Http::response([
                'Success' => true,
                'PaymentId' => 'pay-vip-month',
                'PaymentURL' => 'https://securepay.tinkoff.ru/pay/vip-month',
            ], 200),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        // Как старый Android при выборе месяца: consent/plan — дефолты DTO, в JSON не уходят.
        $this->postJson('/api/vip/subscribe', [])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('plan', 'month')
            ->assertJsonPath('payment_url', 'https://securepay.tinkoff.ru/pay/vip-month');

        $this->assertDatabaseHas('vip_subscriptions', [
            'user_id' => $user->id,
            'plan' => VipSubscription::PLAN_MONTH,
            'amount_kopecks' => 10000,
        ]);
    }

    public function test_activate_from_callback_mock(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        $orderId = 'vip-user-'.$user->id.'-'.time();

        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_PENDING,
            'provider' => 'tinkoff',
            'customer_key' => 'user-'.$user->id,
            'parent_order_id' => $orderId,
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
        ]);

        app(VipSubscriptionService::class)->handlePaymentSuccess(
            $orderId,
            'pay-123',
            'rebill-456',
            10000
        );

        $user->refresh();
        $this->assertTrue($user->isVip());
        $this->assertNotNull($user->vip_expires_at);
        $this->assertTrue($user->vip_expires_at->isFuture());

        $sub = VipSubscription::where('user_id', $user->id)->first();
        $this->assertSame(VipSubscription::STATUS_ACTIVE, $sub->status);
        $this->assertSame('rebill-456', $sub->rebill_id);
    }

    public function test_vip_activation_notifies_telegram_once(): void
    {
        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        config([
            'services.telegram.bot_token' => 'test-sales-token',
            'services.telegram.api_base_url' => 'https://api.telegram.org',
        ]);

        $admin = User::factory()->create();
        \App\Models\UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        \App\Models\TelegramChat::create([
            'chat_id' => 999001,
            'bot_type' => 'sales',
            'type' => 'private',
            'title' => 'Admin',
            'username' => '@admin_vip',
            'developer_id' => $admin->id,
            'developer_confirmed_at' => now(),
            'sales_reports_enabled' => true,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'is_vip' => false,
            'email' => 'vip.buyer@example.com',
        ]);
        $orderId = 'vip-user-'.$user->id.'-tgnotify';

        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_PENDING,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_MONTH,
            'customer_key' => 'user-'.$user->id,
            'parent_order_id' => $orderId,
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
        ]);

        $svc = app(VipSubscriptionService::class);
        $svc->handlePaymentSuccess($orderId, 'pay-tg-1', 'rebill-tg-1', 10000);
        $svc->handlePaymentSuccess($orderId, 'pay-tg-1', 'rebill-tg-1', 10000);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $data = $request->data();

            return str_contains((string) ($data['text'] ?? ''), 'Новая покупка VIP-подписки')
                && str_contains((string) ($data['text'] ?? ''), 'vip.buyer@example.com')
                && (string) ($data['chat_id'] ?? '') === '999001';
        });

        $this->assertSame(
            $orderId,
            VipSubscription::where('user_id', $user->id)->value('telegram_notified_order_id')
        );
    }

    public function test_vip_activation_notifies_max_once(): void
    {
        Http::fake([
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        config([
            'services.max.sales_bot_token' => 'test-max-sales-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
        ]);

        $admin = User::factory()->create();
        \App\Models\UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        \App\Models\MaxChat::create([
            'chat_id' => '888001',
            'bot_type' => 'sales',
            'type' => 'private',
            'title' => 'Admin',
            'username' => '@admin_vip_max',
            'developer_id' => $admin->id,
            'developer_confirmed_at' => now(),
            'sales_reports_enabled' => true,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'is_vip' => false,
            'email' => 'vip.max.buyer@example.com',
        ]);
        $orderId = 'vip-user-'.$user->id.'-maxnotify';

        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_PENDING,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_MONTH,
            'customer_key' => 'user-'.$user->id,
            'parent_order_id' => $orderId,
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
        ]);

        $svc = app(VipSubscriptionService::class);
        $svc->handlePaymentSuccess($orderId, 'pay-max-1', 'rebill-max-1', 10000);
        $svc->handlePaymentSuccess($orderId, 'pay-max-1', 'rebill-max-1', 10000);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'platform-api.max.ru/messages')
                && str_contains((string) ($request['text'] ?? ''), 'Новая покупка VIP-подписки')
                && str_contains((string) ($request['text'] ?? ''), 'vip.max.buyer@example.com');
        });

        $this->assertSame(
            $orderId,
            VipSubscription::where('user_id', $user->id)->value('max_notified_order_id')
        );
    }

    public function test_cancel_at_period_end_keeps_vip_until_period_end(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addDays(20),
        ]);
        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'provider' => 'tinkoff',
            'customer_key' => 'user-'.$user->id,
            'rebill_id' => 'rebill-1',
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
            'current_period_start' => now()->subDays(10),
            'current_period_end' => now()->addDays(20),
        ]);

        Sanctum::actingAs($user);
        $this->postJson('/api/vip/cancel')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.vip_cancel_at_period_end', true);

        $this->assertTrue($user->fresh()->isVip());
        $sub = VipSubscription::where('user_id', $user->id)->first();
        $this->assertTrue($sub->cancel_at_period_end);
    }

    public function test_charge_skipped_when_cancelled(): void
    {
        Http::fake();

        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->subHour(),
        ]);
        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'provider' => 'tinkoff',
            'customer_key' => 'user-'.$user->id,
            'rebill_id' => 'rebill-skip',
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
            'current_period_start' => now()->subMonth(),
            'current_period_end' => now()->subHour(),
            'cancel_at_period_end' => true,
            'cancelled_at' => now()->subDay(),
        ]);

        $stats = app(VipSubscriptionService::class)->processDueCharges();

        $this->assertSame(1, $stats['expired']);
        $this->assertSame(0, $stats['charged']);
        Http::assertNothingSent();

        $user->refresh();
        $this->assertFalse($user->isVip());
        $this->assertSame(
            VipSubscription::STATUS_EXPIRED,
            VipSubscription::where('user_id', $user->id)->value('status')
        );
    }

    public function test_auth_user_includes_vip_fields(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'provider' => 'tinkoff',
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
            'current_period_end' => now()->addMonth(),
            'cancel_at_period_end' => false,
        ]);

        Sanctum::actingAs($user);
        $this->getJson('/api/auth/user')
            ->assertOk()
            ->assertJsonPath('is_vip', true)
            ->assertJsonPath('vip_status', VipSubscription::STATUS_ACTIVE)
            ->assertJsonPath('vip_cancel_at_period_end', false);
    }

    public function test_get_subscription_status(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/vip/subscription')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.price_rub', 100)
            ->assertJsonPath('data.is_vip', false)
            ->assertJsonPath('data.plans.0.id', 'month')
            ->assertJsonPath('data.plans.0.price_rub', 100)
            ->assertJsonPath('data.plans.1.id', 'year')
            ->assertJsonPath('data.plans.1.price_rub', 840)
            ->assertJsonPath('data.plans.1.discount_percent', 30);
    }

    public function test_tinkoff_vip_callback_returns_ok_and_activates(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        $orderId = 'vip-user-'.$user->id.'-'.time();
        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_PENDING,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_MONTH,
            'customer_key' => 'user-'.$user->id,
            'parent_order_id' => $orderId,
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
        ]);

        $payload = [
            'TerminalKey' => 'test_terminal',
            'OrderId' => $orderId,
            'Success' => true,
            'Status' => 'CONFIRMED',
            'PaymentId' => 'pay-vip-cb-1',
            'ErrorCode' => '0',
            'Amount' => 10000,
            'RebillId' => 'rebill-vip-1',
        ];
        $payload['Token'] = $this->makeTinkoffToken($payload);

        $response = $this->postJson('/api/payments/tinkoff/callback', $payload, [
            'X-Forwarded-For' => '1.2.3.4',
        ]);

        $response->assertOk();
        $this->assertSame('OK', $response->getContent());

        $user->refresh();
        $this->assertTrue($user->isVip());
        $this->assertDatabaseHas('vip_subscriptions', [
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'rebill_id' => 'rebill-vip-1',
        ]);
    }

    public function test_admin_vip_subscriptions_list_shows_auto_renewal_status(): void
    {
        $admin = User::factory()->create();
        \App\Models\UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $renewUser = User::factory()->create(['email' => 'renew@test.local']);
        $cancelUser = User::factory()->create(['email' => 'cancel@test.local']);

        VipSubscription::create([
            'user_id' => $renewUser->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_MONTH,
            'customer_key' => 'user-'.$renewUser->id,
            'rebill_id' => 'rebill-renew',
            'parent_order_id' => 'vip-user-'.$renewUser->id.'-renew',
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
            'cancel_at_period_end' => false,
        ]);

        VipSubscription::create([
            'user_id' => $cancelUser->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_MONTH,
            'customer_key' => 'user-'.$cancelUser->id,
            'rebill_id' => 'rebill-cancel',
            'parent_order_id' => 'vip-user-'.$cancelUser->id.'-cancel',
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
            'cancel_at_period_end' => true,
            'cancelled_at' => now()->subHour(),
        ]);

        $response = $this->getJson('/api/admin/vip-subscriptions?q=cancel@test.local');
        $response->assertOk();

        $items = collect($response->json('months'))->flatMap(fn ($m) => $m['items'] ?? []);
        $cancelled = $items->firstWhere('buyer.email', 'cancel@test.local');
        $this->assertNotNull($cancelled);
        $this->assertTrue($cancelled['cancel_at_period_end']);
        $this->assertFalse($cancelled['will_auto_renew']);
        $this->assertSame('Автоплатёж отменён', $cancelled['auto_renewal_label']);

        $renewResponse = $this->getJson('/api/admin/vip-subscriptions?q=renew@test.local');
        $renewItems = collect($renewResponse->json('months'))->flatMap(fn ($m) => $m['items'] ?? []);
        $renewing = $renewItems->firstWhere('buyer.email', 'renew@test.local');
        $this->assertNotNull($renewing);
        $this->assertFalse($renewing['cancel_at_period_end']);
        $this->assertTrue($renewing['will_auto_renew']);
        $this->assertSame('Автопродление включено', $renewing['auto_renewal_label']);
    }

    public function test_admin_refund_immediately_revokes_vip(): void
    {
        Http::fake([
            'securepay.tinkoff.ru/v2/Cancel' => Http::response([
                'Success' => true,
                'Status' => 'REFUNDED',
            ], 200),
            'securepay.tinkoff.ru/v2/Refund' => Http::response([
                'Success' => true,
                'Status' => 'REFUNDED',
            ], 200),
        ]);

        $admin = User::factory()->create();
        \App\Models\UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        $orderId = 'vip-user-'.$user->id.'-refundtest';

        $sub = VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_MONTH,
            'customer_key' => 'user-'.$user->id,
            'rebill_id' => 'rebill-keep',
            'parent_order_id' => $orderId,
            'parent_payment_id' => 'pay-vip-1',
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        \App\Models\TinkoffCallback::create([
            'order_id' => $orderId,
            'payment_id' => 'pay-vip-1',
            'status' => 'CONFIRMED',
            'amount' => 10000,
            'success' => true,
            'payload' => ['OrderId' => $orderId, 'PaymentId' => 'pay-vip-1'],
        ]);

        $this->postJson('/api/admin/vip-subscriptions/'.$sub->id.'/refund', [
            'reason' => 'Тестовый возврат VIP',
            'confirm' => true,
            'confirm_phrase' => 'ВОЗВРАТ',
        ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $user->refresh();
        $sub->refresh();

        $this->assertFalse($user->isVip());
        $this->assertTrue($user->vip_expires_at->lessThanOrEqualTo(now()->addMinute()));
        $this->assertNotNull($sub->refunded_at);
        $this->assertSame('Тестовый возврат VIP', $sub->refund_reason);
        $this->assertNull($sub->rebill_id);
        $this->assertSame(VipSubscription::STATUS_CANCELLED, $sub->status);
    }

    public function test_handle_payment_refund_revokes_vip(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        $orderId = 'vip-user-'.$user->id.'-cb-refund';

        VipSubscription::create([
            'user_id' => $user->id,
            'status' => VipSubscription::STATUS_ACTIVE,
            'provider' => 'tinkoff',
            'plan' => VipSubscription::PLAN_MONTH,
            'customer_key' => 'user-'.$user->id,
            'rebill_id' => 'rebill-x',
            'parent_order_id' => $orderId,
            'amount_kopecks' => 10000,
            'currency' => 'RUB',
            'current_period_end' => now()->addMonth(),
        ]);

        app(VipSubscriptionService::class)->handlePaymentRefund($orderId, 'REFUNDED');

        $user->refresh();
        $this->assertFalse($user->isVip());
        $sub = VipSubscription::where('user_id', $user->id)->first();
        $this->assertNotNull($sub->refunded_at);
        $this->assertNull($sub->rebill_id);
    }

    private function makeTinkoffToken(array $payload): string
    {
        $data = [];
        foreach ($payload as $key => $value) {
            if (strcasecmp($key, 'Token') === 0 || is_array($value)) {
                continue;
            }
            $data[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        $data['Password'] = 'test_password';
        ksort($data, SORT_STRING);

        return hash('sha256', implode('', $data));
    }
}
