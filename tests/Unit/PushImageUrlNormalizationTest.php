<?php

namespace Tests\Unit;

use App\Services\NotificationService;
use ReflectionMethod;
use Tests\TestCase;

class PushImageUrlNormalizationTest extends TestCase
{
    public function test_normalize_rewrites_storage_path_to_asset_base(): void
    {
        config(['app.frontend_url' => 'https://watchapps.ru']);

        $url = $this->normalize('http://localhost/storage/uploads/icon-abc.png');

        $this->assertSame('https://watchapps.ru/storage/uploads/icon-abc.png', $url);
    }

    public function test_normalize_rejects_localhost_without_storage_path(): void
    {
        $this->assertNull($this->normalize('http://localhost/foo.png'));
    }

    public function test_normalize_encodes_spaces_in_upload_filename(): void
    {
        config(['app.frontend_url' => 'https://watchapps.ru']);

        $url = $this->normalize(
            'https://watchapps.ru/storage/uploads/1779771919_Screenshot_20260524_220813_One UI Watch Home.png'
        );

        $this->assertSame(
            'https://watchapps.ru/storage/uploads/1779771919_Screenshot_20260524_220813_One%20UI%20Watch%20Home.png',
            $url
        );
    }

    private function normalize(?string $url): ?string
    {
        $service = app(NotificationService::class);
        $method = new ReflectionMethod(NotificationService::class, 'normalizePushImageUrl');
        $method->setAccessible(true);

        return $method->invoke($service, $url);
    }
}
