<?php

namespace Tests\Feature;

use App\Http\Controllers\PurchaseController;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PurchaseTinkoffInitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.tinkoff.terminal_key' => 'test_terminal',
            'services.tinkoff.password' => 'test_password',
        ]);
    }

    private function createPaidWatchface(): Watchface
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        return Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Paid face',
            'slug' => 'paid-face-'.uniqid(),
            'description' => 'Desc',
            'price' => 199,
            'price_currency' => 'RUB',
            'price_input' => 199,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
    }

    public function test_purchase_init_returns_payment_url_with_unique_order_id(): void
    {
        Http::fake([
            'securepay.tinkoff.ru/v2/Init' => Http::response([
                'Success' => true,
                'PaymentId' => 'pay-wf-1',
                'PaymentURL' => 'https://securepay.tinkoff.ru/pay/wf-1',
            ], 200),
        ]);

        $watchface = $this->createPaidWatchface();
        $buyer = User::factory()->create(['email' => 'buyer@example.com']);
        Sanctum::actingAs($buyer);

        $response = $this->postJson('/api/purchase', [
            'watchface_id' => $watchface->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment_url', 'https://securepay.tinkoff.ru/pay/wf-1');

        $orderId = $response->json('order_id');
        $this->assertIsString($orderId);
        $this->assertMatchesRegularExpression(
            '/^wf-'.$watchface->id.'-user-'.$buyer->id.'-\d+$/',
            $orderId
        );

        Http::assertSent(function ($request) use ($orderId) {
            if (! str_contains($request->url(), '/v2/Init')) {
                return false;
            }
            $data = $request->data();

            return ($data['OrderId'] ?? null) === $orderId
                && ($data['NotificationURL'] ?? null) === 'https://watchapps.ru/api/payments/tinkoff/callback';
        });

        $this->assertDatabaseHas('tinkoff_callbacks', [
            'order_id' => $orderId,
            'payment_id' => 'pay-wf-1',
        ]);
    }

    public function test_duplicate_order_error_helpers_and_payment_url_reuse(): void
    {
        Http::fake([
            'securepay.tinkoff.ru/v2/Init' => Http::response([
                'Success' => true,
                'PaymentId' => 'pay-wf-2',
                'PaymentURL' => 'https://securepay.tinkoff.ru/pay/wf-2',
            ], 200),
        ]);

        $watchface = $this->createPaidWatchface();
        $buyer = User::factory()->create(['email' => 'buyer2@example.com']);
        Sanctum::actingAs($buyer);

        $first = $this->postJson('/api/purchase', ['watchface_id' => $watchface->id]);
        $first->assertOk()->assertJsonPath('success', true);
        $orderId = $first->json('order_id');
        $this->assertNotEmpty($orderId);

        $controller = app(PurchaseController::class);

        $findUrl = new \ReflectionMethod($controller, 'findExistingPaymentUrl');
        $findUrl->setAccessible(true);
        $this->assertSame(
            'https://securepay.tinkoff.ru/pay/wf-2',
            $findUrl->invoke($controller, $orderId)
        );

        $isDup = new \ReflectionMethod($controller, 'isTinkoffDuplicateOrderError');
        $isDup->setAccessible(true);
        $this->assertTrue($isDup->invoke($controller, [
            'Details' => 'Order_id уже существует в системе',
        ]));
        $this->assertTrue($isDup->invoke($controller, [
            'Message' => 'Order id already exists',
        ]));
        $this->assertFalse($isDup->invoke($controller, [
            'Details' => 'Недостаточно средств',
        ]));
    }

    public function test_rapid_purchases_reuse_pending_payment_url_without_second_init(): void
    {
        $initCalls = 0;
        Http::fake(function ($request) use (&$initCalls) {
            if (! str_contains($request->url(), '/v2/Init')) {
                return Http::response(['ok' => true], 200);
            }
            $initCalls++;

            return Http::response([
                'Success' => true,
                'PaymentId' => 'pay-reuse-1',
                'PaymentURL' => 'https://securepay.tinkoff.ru/pay/reuse-1',
            ], 200);
        });

        $watchface = $this->createPaidWatchface();
        $buyer = User::factory()->create(['email' => 'buyer3@example.com']);
        Sanctum::actingAs($buyer);

        $first = $this->postJson('/api/purchase', ['watchface_id' => $watchface->id]);
        $first->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment_url', 'https://securepay.tinkoff.ru/pay/reuse-1');

        $second = $this->postJson('/api/purchase', ['watchface_id' => $watchface->id]);
        $second->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('payment_url', 'https://securepay.tinkoff.ru/pay/reuse-1')
            ->assertJsonPath('order_id', $first->json('order_id'));

        $this->assertSame(1, $initCalls);
    }
}
