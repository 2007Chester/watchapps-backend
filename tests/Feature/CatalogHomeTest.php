<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\Category;
use App\Models\User;
use App\Models\Watchface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CatalogHomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_home_returns_aggregate_payload(): void
    {
        $response = $this->getJson('/api/catalog/home?limit=10');

        $response->assertOk()
            ->assertJsonStructure([
                'categories',
                'top',
                'new',
                'discounts',
                'free',
                'developers',
                'banners',
                'showcases' => ['enabled', 'data'],
            ]);
    }

    public function test_thematic_category_requires_a_public_watchface_even_with_warm_caches(): void
    {
        $thematic = Category::create([
            'name' => 'Тематические',
            'slug' => 'tematicheskie',
            'type' => 'watchface',
        ]);
        Category::create([
            'name' => 'Обычная категория',
            'slug' => 'regular',
            'type' => 'watchface',
        ]);

        $watchface = Watchface::create([
            'developer_id' => User::factory()->create()->id,
            'title' => 'Thematic watchface',
            'slug' => 'thematic-watchface',
            'type' => 'watchface',
            'status' => 'draft',
            'price' => 0,
            'is_free' => true,
        ]);
        $categoriesUrl = '/api/catalog/categories?type=watchface';
        $homeUrl = '/api/catalog/home?limit=10';
        $categoryUrl = '/api/catalog/category/tematicheskie';

        $this->getJson($categoriesUrl)->assertOk()->assertJsonFragment(['slug' => 'regular'])
            ->assertJsonMissing(['slug' => 'tematicheskie']);
        $this->getJson($homeUrl)->assertOk()->assertJsonMissing(['slug' => 'tematicheskie']);

        $this->getJson($categoryUrl)->assertOk()->assertExactJson([]);

        $thematic->watchfaces()->attach($watchface->id);
        $this->getJson($categoriesUrl)->assertOk()->assertJsonMissing(['slug' => 'tematicheskie']);

        $watchface->update(['status' => 'published']);
        $this->getJson($categoriesUrl)->assertOk()->assertJsonFragment(['slug' => 'tematicheskie']);
        $this->getJson('/api/catalog/categories?type=all')->assertOk()
            ->assertJsonFragment(['slug' => 'tematicheskie']);
        $this->getJson($homeUrl)->assertOk()->assertJsonFragment(['slug' => 'tematicheskie']);
        $this->getJson($categoryUrl)->assertOk()->assertJsonFragment(['slug' => 'thematic-watchface']);

        $thematic->watchfaces()->detach($watchface->id);
        $this->getJson($categoryUrl)->assertOk()->assertExactJson([]);
        $this->getJson($categoriesUrl)->assertOk()->assertJsonMissing(['slug' => 'tematicheskie']);
        $this->getJson($homeUrl)->assertOk()->assertJsonMissing(['slug' => 'tematicheskie']);
    }

    public function test_home_banner_order_updates_when_banner_cache_version_changes(): void
    {
        Cache::forever('banner:version', 1);

        $first = Banner::create([
            'title' => 'Я Русский',
            'slug' => 'ya-russkiy',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
            'sort_order' => 0,
        ]);
        $second = Banner::create([
            'title' => 'Спортивные циферблаты',
            'slug' => 'sport',
            'slot' => Banner::SLOT_AFTER_TOP,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->assertSame(
            [$first->id, $second->id],
            collect($this->getJson('/api/catalog/home?limit=10')->json('banners'))->pluck('id')->all()
        );

        $first->update(['sort_order' => 1]);
        $second->update(['sort_order' => 0]);
        Cache::increment('banner:version');

        $this->assertSame(
            [$second->id, $first->id],
            collect($this->getJson('/api/catalog/home?limit=10')->json('banners'))->pluck('id')->all()
        );
    }
}
