<?php

namespace Tests\Unit;

use App\Services\MaxBotService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MaxProfileLinkNormalizeTest extends TestCase
{
    #[DataProvider('profileLinkProvider')]
    public function test_normalizes_max_profile_links(?string $input, ?string $expected): void
    {
        $service = new MaxBotService('test-token', 'sales');
        $this->assertSame($expected, $service->normalizeMaxProfileLink($input));
    }

    public static function profileLinkProvider(): array
    {
        $id = 'f9LHodD0cOJgFzXIMIKhBoWq3zB7w_hb5vSrChI3rSNrcC5GK__Iv30hSrs';

        return [
            'full https' => ["https://max.ru/u/{$id}", "https://max.ru/u/{$id}"],
            'without scheme' => ["max.ru/u/{$id}", "https://max.ru/u/{$id}"],
            'bare id' => [$id, "https://max.ru/u/{$id}"],
            'empty' => ['', null],
            'null' => [null, null],
            'telegram style' => ['@someone', null],
            'short junk' => ['abc', null],
        ];
    }
}
