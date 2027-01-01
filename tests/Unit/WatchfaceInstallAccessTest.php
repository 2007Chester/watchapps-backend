<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\Watchface;
use App\Support\WatchfaceInstallAccess;
use PHPUnit\Framework\TestCase;

class WatchfaceInstallAccessTest extends TestCase
{
    public function test_blogger_skips_purchase_for_any_watchface(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasAnyRole')
            ->willReturnCallback(fn (array $roles) => in_array('blogger', $roles, true));

        $watchface = new Watchface(['developer_id' => 999]);

        $this->assertTrue(WatchfaceInstallAccess::isBlogger($user));
        $this->assertTrue(WatchfaceInstallAccess::skipsPurchaseRequirement($user, $watchface));
    }

    public function test_regular_user_does_not_skip_purchase(): void
    {
        $user = $this->createMock(User::class);
        $user->method('hasAnyRole')->willReturn(false);

        $watchface = new Watchface(['developer_id' => 1]);

        $this->assertFalse(WatchfaceInstallAccess::skipsPurchaseRequirement($user, $watchface));
    }
}
