<?php

namespace Tests\Unit;

use App\Services\TelegramApiTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramMultipartTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_post_multipart_retries_connection_errors_and_reopens_file(): void
    {
        config([
            'services.telegram.proxy' => null,
            'services.telegram.api_base_url' => 'https://api.telegram.org',
        ]);

        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir.'/telegram_multipart_test.png';
        file_put_contents($path, 'fake-png');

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

        $transport = app(TelegramApiTransport::class);
        $json = $transport->postMultipart(
            'test-token',
            'sendPhoto',
            ['chat_id' => 1, 'caption' => 'hi'],
            [
                'name' => 'photo',
                'path' => $path,
                'filename' => 'telegram_multipart_test.png',
            ],
            10
        );

        $this->assertTrue((bool) ($json['ok'] ?? false));
        $this->assertSame(3, $attempts);
        $this->assertSame('direct', $transport->workingTransport());

        @unlink($path);
    }
}
