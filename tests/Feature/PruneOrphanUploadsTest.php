<?php

namespace Tests\Feature;

use App\Models\Banner;
use App\Models\ConstructorAsset;
use App\Models\ConstructorWork;
use App\Models\Upload;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneOrphanUploadsTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_filename_is_kept_when_another_upload_still_references_it(): void
    {
        Storage::fake('public');

        $developer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Змея',
            'slug' => 'zmeia-test-'.uniqid(),
            'description' => 'test',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        $filename = 'wff_normalized_shared_com.watchapps.app_face.apk';
        Storage::disk('public')->put('uploads/'.$filename, 'normalized-package');

        $live = Upload::create([
            'filename' => $filename,
            'original_name' => $filename,
            'mime' => 'application/zip',
            'size' => 20,
            'user_id' => $developer->id,
        ]);
        $orphan = Upload::create([
            'filename' => $filename,
            'original_name' => $filename,
            'mime' => 'application/zip',
            'size' => 20,
            'user_id' => $developer->id,
        ]);
        $live->forceFill(['created_at' => now()->subDays(40)])->save();
        $orphan->forceFill(['created_at' => now()->subDays(40)])->save();

        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $live->id,
            'type' => 'apk',
        ]);

        $this->artisan('watchapps:prune-orphan-uploads', ['--days' => 14])
            ->assertSuccessful();

        $this->assertDatabaseMissing('uploads', ['id' => $orphan->id]);
        $this->assertDatabaseHas('uploads', ['id' => $live->id, 'filename' => $filename]);
        Storage::disk('public')->assertExists('uploads/'.$filename);
    }

    public function test_unreferenced_unique_file_is_deleted(): void
    {
        Storage::fake('public');

        $filename = 'orphan-only-package.apk';
        Storage::disk('public')->put('uploads/'.$filename, 'orphan');

        $orphan = Upload::create([
            'filename' => $filename,
            'original_name' => $filename,
            'mime' => 'application/zip',
            'size' => 6,
        ]);
        $orphan->forceFill(['created_at' => now()->subDays(40)])->save();

        $this->artisan('watchapps:prune-orphan-uploads', ['--days' => 14])
            ->assertSuccessful();

        $this->assertDatabaseMissing('uploads', ['id' => $orphan->id]);
        Storage::disk('public')->assertMissing('uploads/'.$filename);
    }

    public function test_banner_image_upload_is_not_pruned(): void
    {
        Storage::fake('public');

        $filename = 'banner-cover_optimized.webp';
        Storage::disk('public')->put('uploads/'.$filename, 'banner');

        $upload = Upload::create([
            'filename' => 'banner-cover.png',
            'optimized_filename' => $filename,
            'original_name' => 'banner-cover.png',
            'mime' => 'image/webp',
            'size' => 6,
        ]);
        $upload->forceFill(['created_at' => now()->subDays(40)])->save();

        Banner::create([
            'title' => 'Подборка',
            'slug' => 'podborka-'.uniqid(),
            'slot' => 'after_top',
            'image_url' => 'https://watchapps.ru/storage/uploads/'.$filename,
            'is_active' => true,
        ]);

        $this->artisan('watchapps:prune-orphan-uploads', ['--days' => 14])
            ->assertSuccessful();

        $this->assertDatabaseHas('uploads', ['id' => $upload->id]);
        Storage::disk('public')->assertExists('uploads/'.$filename);
    }

    public function test_constructor_files_referenced_by_url_are_not_pruned(): void
    {
        Storage::fake('public');
        $disk = Storage::disk('public');
        $user = User::factory()->create();
        $names = ['asset.png', 'asset-preview.png', 'hand.png', 'work-preview.png', 'work-overlay.png'];
        foreach (array_merge($names, ['orphan.png']) as $name) {
            $disk->put('uploads/'.$name, 'image');
            touch($disk->path('uploads/'.$name), now()->subDays(40)->timestamp);
        }

        $upload = Upload::create([
            'filename' => 'work-overlay.png',
            'original_name' => 'work-overlay.png',
            'mime' => 'image/png',
            'size' => 5,
        ]);
        $upload->forceFill(['created_at' => now()->subDays(40)])->save();

        ConstructorAsset::create([
            'type' => 'hand',
            'subtype' => 'set',
            'name' => 'Набор',
            'slug' => 'test-hand-set',
            'file_url' => 'https://watchapps.ru/storage/uploads/asset.png',
            'preview_url' => '/storage/uploads/asset-preview.png',
            'meta' => ['hour_url' => '/storage/uploads/hand.png'],
        ]);
        ConstructorWork::create([
            'user_id' => $user->id,
            'name' => 'Циферблат',
            'preview_url' => '/storage/uploads/work-preview.png',
            'design' => ['icons' => [['customImageUrl' => '/storage/uploads/work-overlay.png']]],
        ]);

        $this->artisan('watchapps:prune-orphan-uploads')->assertSuccessful();
        $disk->assertExists(array_map(fn ($name) => 'uploads/'.$name, $names));
        $disk->assertMissing('uploads/orphan.png');
        $this->assertDatabaseHas('uploads', ['id' => $upload->id]);
    }
}
