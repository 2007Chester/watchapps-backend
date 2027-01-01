<?php

namespace Tests\Feature;

use App\Jobs\SendDeveloperSaleMaxJob;
use App\Jobs\SendDeveloperSaleTelegramJob;
use App\Models\MaxChat;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SendDeveloperSaleMaxJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_flow_dispatches_max_job_for_unnotified_sale(): void
    {
        Queue::fake();

        $developer = User::factory()->create();
        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Paid Face',
            'slug' => 'paid-face-max-'.uniqid(),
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

        Queue::assertPushed(SendDeveloperSaleTelegramJob::class);
        Queue::assertPushed(SendDeveloperSaleMaxJob::class);
    }

    public function test_notify_marks_sale_only_after_successful_send(): void
    {
        config([
            'services.max.sales_bot_token' => 'test-max-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
        ]);

        Http::fake([
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        $developer = User::factory()->create();
        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Notify Face',
            'slug' => 'notify-face-max-'.uniqid(),
            'price' => 120,
            'is_free' => false,
            'status' => 'published',
        ]);

        MaxChat::create([
            'chat_id' => '777001',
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
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-max',
            'developer_revenue' => 84,
            'platform_revenue' => 36,
            'confirmed_at' => now(),
        ]);

        $this->assertNull($sale->developer_max_notified_at);

        $bot = new \App\Services\MaxBotService('', 'sales');
        $sent = $bot->notifyDeveloperSale($sale);

        $this->assertTrue($sent);
        $this->assertNotNull($sale->fresh()->developer_max_notified_at);
    }
}
