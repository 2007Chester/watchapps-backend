<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CatalogDiscountsOrderTest extends TestCase
{
    use RefreshDatabase;

    private function createPublishedDiscountedWatchface(User $developer, array $attrs = []): Watchface
    {
        $watchface = Watchface::create(array_merge([
            'developer_id' => $developer->id,
            'title' => 'Discount Face',
            'slug' => 'discount-face-'.uniqid(),
            'description' => 'test',
            'price' => 200,
            'discount_price' => 100,
            'discount_start_at' => now()->subDays(2),
            'discount_end_at' => now()->addDays(5),
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
            'first_published_at' => now()->subMonth(),
        ], $attrs));

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => 'wff-'.$watchface->id.'.bin',
            'original_name' => 'face.wff',
            'mime' => 'application/octet-stream',
            'size' => 10,
        ]);

        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'type' => 'wff',
            'validation_status' => 'valid',
            'validation_token' => 'token-'.$watchface->id,
        ]);

        return $watchface->fresh();
    }

    public function test_discounts_are_ordered_by_discount_start_at_desc(): void
    {
        Cache::flush();

        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $older = $this->createPublishedDiscountedWatchface($developer, [
            'title' => 'Older Discount',
            'discount_start_at' => now()->subDays(5),
            'discount_end_at' => now()->addDays(5),
        ]);

        $newer = $this->createPublishedDiscountedWatchface($developer, [
            'title' => 'Newer Discount',
            'discount_start_at' => now()->subDay(),
            'discount_end_at' => now()->addDays(5),
            'first_published_at' => now()->subMonths(2),
        ]);

        $response = $this->getJson('/api/catalog/discounts');
        $response->assertOk();

        $payload = $response->json();
        $items = is_array($payload) && array_is_list($payload)
            ? $payload
            : ($payload['data'] ?? []);

        $ids = collect($items)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => in_array($id, [$older->id, $newer->id], true))
            ->values()
            ->all();

        $this->assertSame([$newer->id, $older->id], $ids);
    }
}
