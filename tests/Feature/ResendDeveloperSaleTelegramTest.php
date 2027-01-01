<?php

namespace Tests\Feature;

use App\Models\TelegramChat;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ResendDeveloperSaleTelegramTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_sends_only_unnotified_sales_without_force(): void
    {
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.proxy' => null,
            'services.telegram.api_base_url' => 'https://api.telegram.org',
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => []], 200),
        ]);

        $developer = User::factory()->create();
        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Retry Face',
            'slug' => 'retry-face-'.uniqid(),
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

        $notified = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 70,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-1',
            'developer_revenue' => 49,
            'platform_revenue' => 21,
            'developer_notified_at' => now()->subHour(),
        ]);

        $pending = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 100,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-2',
            'developer_revenue' => 70,
            'platform_revenue' => 30,
            'developer_notified_at' => null,
        ]);

        $notifiedAt = $notified->developer_notified_at->copy();

        $this->artisan('watchapps:resend-sale-telegram')
            ->assertSuccessful();

        $this->assertTrue($notifiedAt->equalTo($notified->fresh()->developer_notified_at));
        $this->assertNotNull($pending->fresh()->developer_notified_at);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/sendMessage')
                && str_contains((string) $request['text'], 'Retry Face');
        });
    }
}
