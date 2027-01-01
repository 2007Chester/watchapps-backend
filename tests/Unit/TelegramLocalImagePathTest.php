<?php

namespace Tests\Unit;

use App\Services\TelegramBotService;
use ReflectionMethod;
use Tests\TestCase;

class TelegramLocalImagePathTest extends TestCase
{
    public function test_resolve_local_path_decodes_url_encoded_spaces(): void
    {
        $filename = '1779771919_Screenshot_20260524_220813_One UI Watch Home_512.png';
        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $fullPath = $dir.'/'.$filename;
        if (! is_file($fullPath)) {
            file_put_contents($fullPath, 'png');
        }

        $service = new TelegramBotService('test-token', 'broadcast');
        $method = new ReflectionMethod(TelegramBotService::class, 'resolveLocalUploadPathFromUrl');
        $method->setAccessible(true);

        $url = 'https://watchapps.ru/storage/uploads/'.rawurlencode($filename);
        $resolved = $method->invoke($service, $url);

        $this->assertSame($fullPath, $resolved);

        if (is_file($fullPath) && filesize($fullPath) === 3) {
            unlink($fullPath);
        }
    }
}
