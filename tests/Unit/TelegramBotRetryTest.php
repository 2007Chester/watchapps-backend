<?php

namespace Tests\Unit;

use App\Models\TelegramChat;
use App\Services\TelegramApiTransport;
use App\Services\TelegramBotService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramBotRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_send_message_retries_ssl_reset_then_succeeds(): void
    {
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.proxy' => null,
            'services.telegram.api_base_url' => 'https://api.telegram.org',
        ]);

        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            if ($attempts < 3) {
                throw new ConnectionException(
                    'cURL error 35: OpenSSL SSL_connect: Connection reset by peer in connection to api.telegram.org:443'
                );
            }

            return Http::response(['ok' => true, 'result' => []], 200);
        });

        $chat = new TelegramChat([
            'chat_id' => 396206755,
            'bot_type' => 'sales',
            'is_active' => true,
        ]);

        $bot = new TelegramBotService('test-token', 'sales');
        $bot->sendDirectMessage($chat, 'test sale', null, false);

        $this->assertSame(3, $attempts);
        $this->assertSame('direct', app(TelegramApiTransport::class)->workingTransport());
    }

    public function test_falls_back_from_proxy_to_direct_on_ssl_reset(): void
    {
        config([
            'services.telegram.bot_token' => 'test-token',
            'services.telegram.proxy' => 'http://127.0.0.1:2080',
            'services.telegram.api_base_url' => 'https://api.telegram.org',
        ]);

        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            if ($attempts < 4) {
                throw new ConnectionException(
                    'cURL error 35: OpenSSL SSL_connect: Connection reset by peer in connection to api.telegram.org:443'
                );
            }

            return Http::response(['ok' => true, 'result' => []], 200);
        });

        $chat = new TelegramChat([
            'chat_id' => 396206755,
            'bot_type' => 'sales',
            'is_active' => true,
        ]);

        $bot = new TelegramBotService('test-token', 'sales');
        $bot->sendDirectMessage($chat, 'test sale', null, false);

        $this->assertSame(4, $attempts);
        $this->assertSame('direct', app(TelegramApiTransport::class)->workingTransport());
    }
}
