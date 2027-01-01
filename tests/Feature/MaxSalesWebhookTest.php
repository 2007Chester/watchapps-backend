<?php

namespace Tests\Feature;

use App\Models\MaxChat;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MaxSalesWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_bot_started_with_token_links_and_sends_welcome(): void
    {
        config([
            'services.max.sales_bot_token' => 'max-sales-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
            'services.max.bot_start_payload' => 'verify',
        ]);

        Http::fake([
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        $developer = User::factory()->create([
            'brand_name' => 'TestBrand',
            'max_link_token_hash' => hash('sha256', 'abcToken123456789012345'),
            'max_link_token_expires_at' => now()->addMinutes(15),
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $response = $this->postJson('/api/max/sales-webhook', [
            'update_type' => 'bot_started',
            'timestamp' => (int) (microtime(true) * 1000),
            'chat_id' => 555001,
            'user' => [
                'user_id' => 555001,
                'name' => 'Dev',
            ],
            'payload' => 'verify_abcToken123456789012345',
        ]);

        $response->assertOk()->assertJson(['ok' => true]);

        $chat = MaxChat::where('chat_id', '555001')->where('bot_type', 'sales')->first();
        $this->assertNotNull($chat);
        $this->assertSame($developer->id, $chat->developer_id);
        $this->assertTrue((bool) $chat->sales_reports_enabled);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/messages')
                && str_contains((string) ($request['text'] ?? ''), 'Привет')
                && str_contains((string) ($request['text'] ?? ''), 'TestBrand')
                && str_contains((string) ($request['text'] ?? ''), 'MAX');
        });
    }

    public function test_bot_started_without_token_sends_greeting(): void
    {
        config([
            'services.max.sales_bot_token' => 'max-sales-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
        ]);

        Http::fake([
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        $this->postJson('/api/max/sales-webhook', [
            'update_type' => 'bot_started',
            'timestamp' => (int) (microtime(true) * 1000),
            'chat_id' => 555002,
            'user' => ['user_id' => 555002],
        ])->assertOk();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/messages')
                && str_contains((string) ($request['text'] ?? ''), 'Привет')
                && str_contains((string) ($request['text'] ?? ''), 'Подключить');
        });
    }
}
