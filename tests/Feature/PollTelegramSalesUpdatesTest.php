<?php

namespace Tests\Feature;

use App\Models\Showcase;
use App\Models\TelegramChat;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Services\TelegramSalesUpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PollTelegramSalesUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_poll_processes_showcase_approve_callback(): void
    {
        Cache::flush();
        config([
            'services.telegram.bot_token' => 'sales-token',
            'services.telegram.sales_use_polling' => true,
            'services.telegram.proxy' => null,
            'services.telegram.api_base_url' => 'https://api.telegram.org',
        ]);

        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        TelegramChat::create([
            'chat_id' => 111,
            'type' => 'private',
            'bot_type' => 'sales',
            'developer_id' => $admin->id,
            'is_active' => true,
            'sales_reports_enabled' => true,
        ]);

        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Face',
            'slug' => 'face-'.uniqid(),
            'description' => 't',
            'price' => 1,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
        Storage::fake('public');
        $filename = 'p.jpg';
        Storage::disk('public')->put('uploads/'.$filename, 'x');
        $upload = Upload::create([
            'filename' => $filename,
            'original_name' => 'p.jpg',
            'mime' => 'image/jpeg',
            'size' => 1,
            'user_id' => $admin->id,
        ]);
        $showcase = Showcase::create([
            'user_id' => $admin->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        Http::fake(function ($request) use ($showcase) {
            $url = $request->url();
            if (str_contains($url, 'getWebhookInfo')) {
                return Http::response(['ok' => true, 'result' => ['url' => '']], 200);
            }
            if (str_contains($url, 'getUpdates')) {
                return Http::response([
                    'ok' => true,
                    'result' => [[
                        'update_id' => 42,
                        'callback_query' => [
                            'id' => 'cb1',
                            'data' => 'showcase:approve:'.$showcase->id,
                            'from' => ['id' => 111, 'username' => 'admin'],
                            'message' => [
                                'message_id' => 9,
                                'chat' => ['id' => 111, 'type' => 'private'],
                                'caption' => 'test',
                            ],
                        ],
                    ]],
                ], 200);
            }
            if (str_contains($url, 'answerCallbackQuery') || str_contains($url, 'editMessage')) {
                return Http::response(['ok' => true, 'result' => true], 200);
            }

            return Http::response(['ok' => true, 'result' => []], 200);
        });

        $this->artisan('watchapps:poll-telegram-sales')->assertSuccessful();

        $this->assertEquals(Showcase::STATUS_APPROVED, $showcase->fresh()->status);
        $this->assertSame(43, (int) Cache::get(TelegramSalesUpdateService::OFFSET_CACHE_KEY));
    }
}
