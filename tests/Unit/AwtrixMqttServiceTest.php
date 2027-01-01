<?php

namespace Tests\Unit;

use App\Services\AwtrixMqttService;
use Tests\TestCase;

class AwtrixMqttServiceTest extends TestCase
{
    public function test_normalize_prefix_rejects_slashes(): void
    {
        $service = new AwtrixMqttService;
        $result = $service->normalizePrefix('bad/prefix');

        $this->assertNotNull($result['error']);
    }

    public function test_normalize_prefix_allows_valid_prefix(): void
    {
        $service = new AwtrixMqttService;
        $result = $service->normalizePrefix('awtrix_dev_1');

        $this->assertNull($result['error']);
        $this->assertSame('awtrix_dev_1', $result['prefix']);
    }
}
