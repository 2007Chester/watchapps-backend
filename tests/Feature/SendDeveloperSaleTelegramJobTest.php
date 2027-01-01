<?php

namespace Tests\Feature;

use App\Jobs\SendDeveloperSaleTelegramJob;
use App\Models\TelegramChat;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SendDeveloperSaleTelegramJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_flow_dispatches_job_for_unnotified_sale(): void
    {
        Queue::fake();

        $developer = User::factory()->create();
        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Paid Face',
            'slug' => 'paid-face-'.uniqid(),
            'price' => 100,
            'is_free' => false,
            'status' => 'published',
        ]);

        $sale = WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 100,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-'.time(),
            'developer_revenue' => 70,
            'platform_revenue' => 30,
            'confirmed_at' => now(),
        ]);

        \App\Support\DeveloperSaleTelegramNotifier::dispatchIfNeeded($sale);

        Queue::assertPushed(SendDeveloperSaleTelegramJob::class, fn ($job) => true);
    }

    public function test_notify_marks_sale_only_after_successful_send(): void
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
            'title' => 'Notify Face',
            'slug' => 'notify-face-'.uniqid(),
            'price' => 120,
            'is_free' => false,
            'status' => 'published',
        ]);

        TelegramChat::create([
            'chat_id' => 555001,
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
            'price' => 120,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-99',
            'developer_revenue' => 84,
            'platform_revenue' => 36,
            'confirmed_at' => now(),
        ]);

        $this->assertNull($sale->developer_notified_at);

        $sent = app(\App\Services\TelegramBotService::class)->notifyDeveloperSale($sale);

        $this->assertTrue($sent);
        $this->assertNotNull($sale->fresh()->developer_notified_at);
    }
}
