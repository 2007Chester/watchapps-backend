<?php

namespace Tests\Feature;

use App\Models\MaxChat;
use App\Models\Showcase;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MaxShowcaseModerationTest extends TestCase
{
    use RefreshDatabase;

    private function makePendingShowcase(): Showcase
    {
        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face',
            'slug' => 'face-'.uniqid(),
            'description' => 't',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
        $user = User::factory()->create();
        Storage::fake('public');
        $filename = 's-'.uniqid().'.jpg';
        Storage::disk('public')->put('uploads/'.$filename, 'img');
        $upload = Upload::create([
            'filename' => $filename,
            'original_name' => 'p.jpg',
            'mime' => 'image/jpeg',
            'size' => 10,
            'user_id' => $user->id,
        ]);

        return Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Тест MAX',
            'status' => Showcase::STATUS_PENDING,
        ]);
    }

    public function test_max_sales_webhook_approves_showcase_via_callback(): void
    {
        config([
            'services.max.sales_bot_token' => 'max-sales-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
        ]);

        Http::fake([
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);

        MaxChat::create([
            'chat_id' => '777001',
            'type' => 'dialog',
            'title' => 'Admin',
            'bot_type' => 'sales',
            'is_active' => true,
            'sales_reports_enabled' => true,
            'developer_id' => $admin->id,
        ]);

        $showcase = $this->makePendingShowcase();

        $this->postJson('/api/max/sales-webhook', [
            'update_type' => 'message_callback',
            'timestamp' => (int) (microtime(true) * 1000),
            'callback' => [
                'timestamp' => (int) (microtime(true) * 1000),
                'callback_id' => 'cb-approve-1',
                'user' => [
                    'user_id' => 777001,
                    'name' => 'Admin',
                ],
                'payload' => 'showcase:approve:'.$showcase->id,
            ],
            'message' => [
                'recipient' => [
                    'chat_id' => 777001,
                    'chat_type' => 'dialog',
                    'user_id' => 777001,
                ],
                'body' => [
                    'mid' => 'mid.test',
                    'text' => 'Новый обзор на модерацию #'.$showcase->id,
                ],
            ],
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertEquals(Showcase::STATUS_APPROVED, $showcase->fresh()->status);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/answers')
                && str_contains($request->url(), 'callback_id=cb-approve-1')
                && str_contains((string) ($request['notification'] ?? ''), 'одобрен');
        });

        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/messages')
                && str_contains($request->url(), 'message_id=mid.test');
        });
    }

    public function test_max_sales_webhook_rejects_showcase_via_callback(): void
    {
        config([
            'services.max.sales_bot_token' => 'max-sales-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
        ]);

        Http::fake([
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);

        MaxChat::create([
            'chat_id' => '777002',
            'type' => 'dialog',
            'title' => 'Admin',
            'bot_type' => 'sales',
            'is_active' => true,
            'sales_reports_enabled' => true,
            'developer_id' => $admin->id,
        ]);

        $showcase = $this->makePendingShowcase();

        $this->postJson('/api/max/sales-webhook', [
            'update_type' => 'message_callback',
            'callback' => [
                'callback_id' => 'cb-reject-1',
                'user' => ['user_id' => 777002],
                'payload' => 'showcase:reject:'.$showcase->id,
            ],
            'message' => [
                'recipient' => [
                    'chat_id' => 777002,
                    'chat_type' => 'dialog',
                ],
                'body' => [
                    'mid' => 'mid.reject',
                    'text' => 'Новый обзор #'.$showcase->id,
                ],
            ],
        ])->assertOk();

        $this->assertEquals(Showcase::STATUS_REJECTED, $showcase->fresh()->status);

        Http::assertSent(function ($request) {
            return $request->method() === 'DELETE'
                && str_contains($request->url(), '/messages')
                && str_contains($request->url(), 'message_id=mid.reject');
        });
    }

    public function test_non_admin_max_callback_is_denied(): void
    {
        config([
            'services.max.sales_bot_token' => 'max-sales-token',
            'services.max.api_url' => 'https://platform-api.max.ru',
        ]);

        Http::fake([
            'platform-api.max.ru/*' => Http::response(['ok' => true], 200),
        ]);

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        MaxChat::create([
            'chat_id' => '777003',
            'type' => 'dialog',
            'bot_type' => 'sales',
            'is_active' => true,
            'sales_reports_enabled' => true,
            'developer_id' => $developer->id,
        ]);

        $showcase = $this->makePendingShowcase();

        $this->postJson('/api/max/sales-webhook', [
            'update_type' => 'message_callback',
            'callback' => [
                'callback_id' => 'cb-denied',
                'user' => ['user_id' => 777003],
                'payload' => 'showcase:approve:'.$showcase->id,
            ],
            'message' => [
                'recipient' => ['chat_id' => 777003, 'chat_type' => 'dialog'],
                'body' => ['text' => 'x'],
            ],
        ])->assertOk();

        $this->assertEquals(Showcase::STATUS_PENDING, $showcase->fresh()->status);
    }
}
