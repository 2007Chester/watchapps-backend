<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PushUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_replace_reopen_delete_and_reject_invalid_or_foreign_upload(): void
    {
        Storage::fake('public');
        $owner = User::factory()->create();
        UserRole::create(['user_id' => $owner->id, 'role' => 'developer']);
        $type = ['type' => 'push_notification'];
        $upload = fn () => $this->postJson('/api/upload', $type + [
            'file' => UploadedFile::fake()->image('banner.png', 640, 320),
        ])->assertSuccessful()->json('id');
        Sanctum::actingAs(User::factory()->create());
        $foreign = $upload();
        Sanctum::actingAs($owner);
        $this->postJson('/api/upload', $type + [
            'file' => UploadedFile::fake()->createWithContent('invalid.png', 'invalid'),
        ])->assertUnprocessable();
        $id = $this->postJson('/api/dev/watchfaces', [
            'title' => 'Arc', 'description' => 'Sample', 'type' => 'watchface', 'price' => 0, 'is_free' => true,
            'countries' => ['RU'], 'translations' => ['ru' => ['title' => 'Arc', 'description' => 'Sample']],
        ])->assertOk()->json('watchface.id');
        $url = '/api/dev/watchfaces/'.$id;
        $attach = fn ($key) => $this->postJson($url.'/files', ['files' => [$type + ['upload_id' => $key, 'locale' => 'ru']]]);
        $attach($foreign)->assertNotFound();
        $files = Watchface::findOrFail($id)->files()->where('type', 'push_notification');
        for ($i = 0; $i < 2; $i++) {
            $key = $upload();
            $attach($key)->assertSuccessful();
            $this->getJson($url)->assertOk()->assertJsonFragment(['upload_id' => $key]);
            $this->assertSame(1, $files->count());
            $this->assertEquals($key, $files->first()->upload_id);
        }
        $this->deleteJson($url.'/files/'.$files->first()->id)->assertSuccessful();
        $this->assertSame(0, $files->count());
    }
}
