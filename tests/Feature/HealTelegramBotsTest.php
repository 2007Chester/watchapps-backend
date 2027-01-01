<?php

namespace Tests\Feature;

use App\Models\TelegramChat;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HealTelegramBotsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.telegram.bot_token' => 'sales-token',
            'services.telegram.broadcast_bot_token' => 'broadcast-token',
            'services.telegram.proxy' => null,
            'services.telegram.api_base_url' => 'https://api.telegram.org',
            'services.telegram.sales_webhook_url' => 'https://watchapps.ru/api/telegram/webhook',
            'services.telegram.broadcast_webhook_url' => 'https://watchapps.ru/api/telegram/broadcast-webhook',
            'services.telegram.sales_use_polling' => false,
            'app.url' => 'https://watchapps.ru',
        ]);
    }

    public function test_heal_restores_missing_webhook(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'getMe')) {
                return Http::response(['ok' => true, 'result' => ['id' => 1]], 200);
            }
            if (str_contains($url, 'getWebhookInfo')) {
                return Http::response([
                    'ok' => true,
                    'result' => ['url' => '', 'pending_update_count' => 0],
                ], 200);
            }
            if (str_contains($url, 'setWebhook')) {
                return Http::response(['ok' => true, 'result' => true], 200);
            }

            return Http::response(['ok' => true, 'result' => []], 200);
        });

        $this->artisan('watchapps:heal-telegram', ['--skip-resend' => true])
            ->assertSuccessful();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/setWebhook')
                && str_contains($request->url(), 'sales-token')
                && (string) $request['url'] === 'https://watchapps.ru/api/telegram/webhook';
        });
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/setWebhook')
                && str_contains($request->url(), 'broadcast-token');
        });
    }

    public function test_heal_resends_unnotified_sales_when_api_is_up(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'getWebhookInfo')) {
                return Http::response([
                    'ok' => true,
                    'result' => [
                        'url' => str_contains($url, 'sales-token')
                            ? 'https://watchapps.ru/api/telegram/webhook'
                            : 'https://watchapps.ru/api/telegram/broadcast-webhook',
                        'pending_update_count' => 0,
                    ],
                ], 200);
            }

            return Http::response(['ok' => true, 'result' => ['id' => 1]], 200);
        });

        $developer = User::factory()->create();
        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Heal Face',
            'slug' => 'heal-face-'.uniqid(),
            'price' => 70,
            'is_free' => false,
            'status' => 'published',
        ]);
        TelegramChat::create([
            'chat_id' => 111222,
            'bot_type' => 'sales',
            'type' => 'private',
            'title' => 'Dev',
            'username' => '@dev',
            'developer_id' => $developer->id,
            'developer_confirmed_at' => now(),
            'sales_reports_enabled' => true,
            'is_active' => true,
        ]);
        $sale = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 70,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-heal',
            'developer_revenue' => 49,
            'platform_revenue' => 21,
            'developer_notified_at' => null,
        ]);

        $this->artisan('watchapps:heal-telegram')
            ->assertSuccessful();

        $this->assertNotNull($sale->fresh()->developer_notified_at);
        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/sendMessage')
                && str_contains((string) $request['text'], 'Heal Face');
        });
    }
}
