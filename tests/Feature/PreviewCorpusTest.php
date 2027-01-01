<?php
namespace Tests\Feature;

use App\Jobs\RenderWffPreview;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Services\AnimatedIcon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PreviewCorpusTest extends TestCase
{
    use RefreshDatabase;

    public function test_apks_through_developer_preview_api(): void
    {
        $manifest = getenv('WFF_TEST_MANIFEST');
        if (!$manifest) {
            $this->markTestSkipped('Provide a local manifest with one numeric case ID and APK path per line.');
        }
        Http::preventStrayRequests();
        $disk = Storage::fake('public');
        config(['queue.default' => 'database']);
        $completed = 0;
        foreach (file($manifest, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            [$id, $path] = explode(' ', $line, 2);
            $this->assertMatchesRegularExpression('/^\d+$/D', $id);
            $user = User::factory()->create();
            UserRole::create(['user_id' => $user->id, 'role' => 'developer']);
            $name = 'fixture-'.$id.'.apk';
            $disk->put('uploads/'.$name, file_get_contents($path));
            $upload = Upload::create(['user_id' => $user->id, 'filename' => $name, 'original_name' => $name,
                'mime' => 'application/vnd.android.package-archive', 'size' => filesize($path)]);
            $endpoint = '/api/dev/animated-icons/from-apk/'.$upload->id;
            $other = User::factory()->create();
            UserRole::create(['user_id' => $other->id, 'role' => 'developer']);
            Sanctum::actingAs($other);
            $this->postJson($endpoint)->assertForbidden();
            Sanctum::actingAs($user);
            Queue::fake();
            $this->postJson($endpoint)->assertOk()->assertJsonPath('status', 'queued');
            $this->postJson($endpoint)->assertOk()->assertJsonPath('status', 'queued');
            Queue::assertPushedOn('wff-icons', RenderWffPreview::class);
            $job = Queue::pushed(RenderWffPreview::class)->sole();
            $job->handle();
            $res = $this->getJson($endpoint)->assertOk();
            fwrite(STDERR, "case $id ".$res->json('status')."\n");
            $res->assertJsonPath('status', 'ready');
            $icon = $res->json('name');
            AnimatedIcon::validateChange(['animated_icon' => $icon], $user->id, 'watchface');
            $this->postJson($endpoint)->assertOk()->assertJsonPath('name', $icon);
            Queue::assertPushed(RenderWffPreview::class, 1);
            Sanctum::actingAs($other);
            $this->getJson($endpoint)->assertForbidden();
            $completed++;
        }
        $this->assertGreaterThan(0, $completed);
    }
}
