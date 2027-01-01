<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WatchfaceDiscountUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function createDeveloperWithDiscountedWatchface(): array
    {
        $developer = User::factory()->create([
            'payment_details' => ['card' => '4111111111111111'],
        ]);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $tz = 'Europe/Moscow';
        $start = Carbon::now($tz)->startOfDay();
        $end = $start->copy()->addDays(7)->endOfDay();

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Discount Update Face',
            'slug' => 'discount-update-face-'.uniqid(),
            'description' => 'test',
            'price' => 100,
            'discount_price' => 70,
            'discount_percent' => 30,
            'discount_start_at' => $start,
            'discount_end_at' => $end,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        return compact('developer', 'watchface', 'start', 'end');
    }

    public function test_can_update_watchface_metadata_while_discount_active_without_sending_discount_fields(): void
    {
        ['developer' => $developer, 'watchface' => $watchface] = $this->createDeveloperWithDiscountedWatchface();
        Sanctum::actingAs($developer);

        $response = $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Updated With Active Discount',
            'description' => 'new description',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $watchface->refresh();
        $this->assertSame('Updated With Active Discount', $watchface->title);
        $this->assertSame(30, (int) $watchface->discount_percent);
        $this->assertTrue($watchface->hasActiveDiscount());
    }

    public function test_resubmitting_same_discount_dates_does_not_block_update(): void
    {
        ['developer' => $developer, 'watchface' => $watchface, 'start' => $start, 'end' => $end] =
            $this->createDeveloperWithDiscountedWatchface();
        Sanctum::actingAs($developer);

        $response = $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Same Discount Resubmit',
            'description' => 'desc',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'discount_percent' => 30,
            'discount_start_at' => $start->toDateString(),
            'discount_end_at' => $end->toDateString(),
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $watchface->refresh();
        $this->assertSame('Same Discount Resubmit', $watchface->title);
        $this->assertSame(30, (int) $watchface->discount_percent);
        $this->assertTrue($watchface->hasActiveDiscount());
    }

    public function test_resubmitting_same_discount_dates_does_not_reset_discount_notified_at(): void
    {
        ['developer' => $developer, 'watchface' => $watchface, 'start' => $start, 'end' => $end] =
            $this->createDeveloperWithDiscountedWatchface();

        $notifiedAt = Carbon::now()->subHour();
        $watchface->forceFill(['discount_notified_at' => $notifiedAt])->save();

        Sanctum::actingAs($developer);

        $response = $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Resubmit After Notify',
            'description' => 'desc',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'discount_percent' => 30,
            'discount_start_at' => $start->toDateString(),
            'discount_end_at' => $end->toDateString(),
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $watchface->refresh();
        $this->assertNotNull($watchface->discount_notified_at);
        $this->assertSame(
            $notifiedAt->copy()->setTimezone('UTC')->toDateTimeString(),
            $watchface->discount_notified_at->copy()->setTimezone('UTC')->toDateTimeString()
        );
    }

    public function test_changing_active_discount_values_is_still_forbidden(): void
    {
        ['developer' => $developer, 'watchface' => $watchface, 'start' => $start, 'end' => $end] =
            $this->createDeveloperWithDiscountedWatchface();
        Sanctum::actingAs($developer);

        $response = $this->putJson("/api/dev/watchfaces/{$watchface->id}", [
            'title' => 'Try Change Discount',
            'description' => 'desc',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'discount_percent' => 40,
            'discount_start_at' => $start->toDateString(),
            'discount_end_at' => $end->toDateString(),
        ]);

        $response->assertStatus(422);
        $this->assertSame(30, (int) $watchface->fresh()->discount_percent);
    }
}
