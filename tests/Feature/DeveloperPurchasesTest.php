<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeveloperPurchasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_developer_purchases_index_does_not_hang_on_free_sales_without_order_id(): void
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $buyer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Purchases Test Face',
            'slug' => 'purchases-test-face-'.uniqid(),
            'price' => 100,
            'is_free' => false,
            'status' => 'published',
        ]);

        // Много бесплатных продаж без order_id — раньше вызывали N+1 LIKE по tinkoff_callbacks.
        for ($i = 0; $i < 30; $i++) {
            WatchfaceSale::create([
                'watchface_id' => $watchface->id,
                'user_id' => $buyer->id,
                'developer_id' => $developer->id,
                'price' => 0,
                'currency' => 'RUB',
                'order_id' => null,
                'created_at' => now()->subMinutes($i),
            ]);
        }

        WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $buyer->id,
            'developer_id' => $developer->id,
            'price' => 100,
            'currency' => 'RUB',
            'order_id' => 'wf-'.$watchface->id.'-user-'.$buyer->id.'-paid',
            'developer_revenue' => 70,
            'platform_revenue' => 30,
            'created_at' => now(),
        ]);

        Sanctum::actingAs($developer);

        $started = microtime(true);
        $response = $this->getJson('/api/dev/purchases');
        $elapsedMs = (microtime(true) - $started) * 1000;

        $response->assertOk()
            ->assertJsonStructure(['months']);

        $this->assertLessThan(
            2000,
            $elapsedMs,
            'Список покупок должен отвечать быстро без LIKE-резолва order_id'
        );

        $items = collect($response->json('months'))->flatMap(fn ($m) => $m['items'] ?? []);
        $this->assertCount(31, $items);
        $paid = $items->firstWhere('price', 100.0);
        $this->assertNotNull($paid);
        $this->assertTrue($paid['can_refund']);
        $this->assertSame(
            'wf-'.$watchface->id.'-user-'.$buyer->id.'-paid',
            $paid['order_id']
        );
    }
}
