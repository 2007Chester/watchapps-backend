<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceRating;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogWatchfaceCardStatsTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_top_includes_downloads_and_rating_for_cards(): void
    {
        $developer = User::factory()->create(['brand_name' => 'Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Card Stats Face',
            'slug' => 'card-stats-face-'.uniqid(),
            'description' => 'test',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => 'wff-test.bin',
            'original_name' => 'face.wff',
            'mime' => 'application/octet-stream',
            'size' => 10,
        ]);

        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'type' => 'wff',
            'validation_status' => 'valid',
            'validation_token' => 'token-test',
        ]);

        WatchfaceRating::create([
            'watchface_id' => $watchface->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 5,
        ]);
        WatchfaceRating::create([
            'watchface_id' => $watchface->id,
            'user_id' => User::factory()->create()->id,
            'rating' => 4,
        ]);

        $this->getJson('/api/catalog/top?limit=50')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $watchface->id,
                'average_rating' => 4.5,
                'rating_count' => 2,
                'downloads_count' => 0,
            ]);
    }
}
