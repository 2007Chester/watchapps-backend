<?php

namespace Tests\Feature;

use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AodScreenshotAttachTest extends TestCase
{
    use RefreshDatabase;

    public function test_developer_can_attach_aod_screenshots(): void
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        Sanctum::actingAs($developer);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'AOD Face',
            'slug' => 'aod-face-'.uniqid(),
            'description' => 'test',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'draft',
        ]);

        $upload = Upload::create([
            'user_id' => $developer->id,
            'filename' => 'aod-test.png',
            'original_name' => 'aod.png',
            'mime' => 'image/png',
            'size' => 100,
        ]);

        $this->postJson("/api/dev/watchfaces/{$watchface->id}/files", [
            'files' => [
                [
                    'upload_id' => $upload->id,
                    'type' => 'aod_screenshot',
                    'sort_order' => 300,
                ],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('watchface_files', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'type' => 'aod_screenshot',
        ]);
    }

    public function test_developer_can_reorder_aod_screenshots(): void
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);
        Sanctum::actingAs($developer);

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'AOD Face 2',
            'slug' => 'aod-face-2-'.uniqid(),
            'description' => 'test',
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'draft',
        ]);

        $uploads = [];
        $files = [];
        foreach ([0, 1] as $i) {
            $upload = Upload::create([
                'user_id' => $developer->id,
                'filename' => "aod-{$i}.png",
                'original_name' => "aod-{$i}.png",
                'mime' => 'image/png',
                'size' => 100,
            ]);
            $uploads[] = $upload;
            $files[] = WatchfaceFile::create([
                'watchface_id' => $watchface->id,
                'upload_id' => $upload->id,
                'type' => 'aod_screenshot',
                'sort_order' => 300 + $i,
            ]);
        }

        $this->postJson("/api/dev/watchfaces/{$watchface->id}/aod-screenshots/reorder", [
            'order' => [
                ['id' => $files[0]->id, 'sort_order' => 301],
                ['id' => $files[1]->id, 'sort_order' => 300],
            ],
        ])->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(301, $files[0]->fresh()->sort_order);
        $this->assertSame(300, $files[1]->fresh()->sort_order);
    }
}
