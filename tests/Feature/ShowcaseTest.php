<?php

namespace Tests\Feature;

use App\Models\Showcase;
use App\Models\ShowcaseComment;
use App\Models\ShowcaseLike;
use App\Models\Upload;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use App\Services\ShowcaseModerationService;
use App\Services\ShowcaseRetentionService;
use App\Services\ShowcaseVideoMuteService;
use App\Services\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ShowcaseTest extends TestCase
{
    use RefreshDatabase;

    private function createWatchface(): Watchface
    {
        $developer = User::factory()->create(['brand_name' => 'Showcase Studio']);
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        return Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Showcase Face',
            'slug' => 'showcase-face-'.uniqid(),
            'description' => 'test',
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'published',
        ]);
    }

    private function createUpload(User $user, string $mime = 'image/jpeg'): Upload
    {
        Storage::fake('public');
        $filename = 'test-showcase-'.uniqid().'.jpg';
        $relative = 'uploads/'.$filename;
        $path = Storage::disk('public')->path($relative);
        @mkdir(dirname($path), 0777, true);

        $img = imagecreatetruecolor(1200, 1600);
        $color = imagecolorallocate($img, 40, 80, 120);
        imagefilledrectangle($img, 0, 0, 1199, 1599, $color);
        imagejpeg($img, $path, 92);
        imagedestroy($img);

        return Upload::create([
            'filename' => $filename,
            'original_name' => 'photo.jpg',
            'mime' => $mime,
            'size' => (int) filesize($path),
            'user_id' => $user->id,
        ]);
    }

    private function grantSale(User $user, Watchface $watchface): void
    {
        WatchfaceSale::create([
            'watchface_id' => $watchface->id,
            'user_id' => $user->id,
            'developer_id' => $watchface->developer_id,
            'price' => 100,
            'confirmed_at' => now(),
        ]);
    }

    public function test_cannot_create_showcase_without_purchase(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $upload = $this->createUpload($user);
        Sanctum::actingAs($user);

        $this->postJson('/api/showcases', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Мой обзор',
        ])->assertForbidden();
    }

    public function test_create_showcase_goes_pending(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $watchface);
        $upload = $this->createUpload($user);
        Sanctum::actingAs($user);

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyShowcaseModeration')->once();
        });

        $response = $this->postJson('/api/showcases', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Крутой циферблат',
        ]);

        $response->assertCreated()
            ->assertJsonPath('showcase.status', 'pending')
            ->assertJsonPath('showcase.caption', 'Крутой циферблат');

        $this->assertDatabaseHas('showcases', [
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'status' => 'pending',
        ]);
    }

    public function test_create_showcase_strips_video_audio(): void
    {
        if (trim((string) shell_exec('command -v ffmpeg 2>/dev/null')) === '') {
            $this->markTestSkipped('ffmpeg required');
        }

        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $watchface);

        Storage::fake('public');
        $filename = 'test-showcase-video-'.uniqid().'.mp4';
        $relative = 'uploads/'.$filename;
        $path = Storage::disk('public')->path($relative);
        @mkdir(dirname($path), 0777, true);

        $cmd = sprintf(
            'ffmpeg -y -f lavfi -i color=c=black:s=320x240:d=1 -f lavfi -i sine=f=440:d=1 -shortest -c:v libx264 -pix_fmt yuv420p -c:a aac %s 2>/dev/null',
            escapeshellarg($path)
        );
        exec($cmd, $out, $code);
        $this->assertSame(0, $code, 'ffmpeg generate failed');
        $this->assertFileExists($path);

        $beforeAudio = trim((string) shell_exec(sprintf(
            'ffprobe -v error -select_streams a -show_entries stream=index -of csv=p=0 %s 2>/dev/null',
            escapeshellarg($path)
        )));
        $this->assertNotSame('', $beforeAudio, 'source video must have audio');

        $upload = Upload::create([
            'filename' => $filename,
            'original_name' => 'clip.mp4',
            'mime' => 'video/mp4',
            'size' => filesize($path),
            'user_id' => $user->id,
        ]);

        Sanctum::actingAs($user);
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyShowcaseModeration')->once();
        });

        $this->postJson('/api/showcases', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Без звука',
        ])->assertCreated();

        $afterAudio = trim((string) shell_exec(sprintf(
            'ffprobe -v error -select_streams a -show_entries stream=index -of csv=p=0 %s 2>/dev/null',
            escapeshellarg($path)
        )));
        $this->assertSame('', $afterAudio);
        $upload->refresh();
        $this->assertSame('video/mp4', $upload->mime);
        $this->assertNotEmpty($upload->thumbnail_filename);
        $this->assertStringEndsWith(
            '.jpg',
            (string) $upload->thumbnail_filename,
            'video poster must be JPEG for Telegram/VK OG'
        );
        $this->assertTrue(
            Storage::disk('public')->exists('uploads/'.$upload->thumbnail_filename),
            'video poster thumbnail must exist'
        );
        $this->assertTrue(app(ShowcaseVideoMuteService::class)->muteUpload($upload->fresh()));
    }

    public function test_create_showcase_trims_long_video(): void
    {
        if (trim((string) shell_exec('command -v ffmpeg 2>/dev/null')) === '') {
            $this->markTestSkipped('ffmpeg required');
        }

        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $watchface);

        Storage::fake('public');
        $filename = 'test-showcase-long-'.uniqid().'.mp4';
        $relative = 'uploads/'.$filename;
        $path = Storage::disk('public')->path($relative);
        @mkdir(dirname($path), 0777, true);

        $cmd = sprintf(
            'ffmpeg -y -f lavfi -i color=c=blue:s=320x240:d=8 -c:v libx264 -pix_fmt yuv420p -an %s 2>/dev/null',
            escapeshellarg($path)
        );
        exec($cmd, $out, $code);
        $this->assertSame(0, $code, 'ffmpeg generate failed');

        $upload = Upload::create([
            'filename' => $filename,
            'original_name' => 'long.mp4',
            'mime' => 'video/mp4',
            'size' => filesize($path),
            'user_id' => $user->id,
        ]);

        Sanctum::actingAs($user);
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyShowcaseModeration')->once();
        });

        $this->postJson('/api/showcases', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Обрезка',
            'trim_start' => 1.0,
            'trim_end' => 4.0,
        ])->assertCreated();

        $upload->refresh();
        $finalPath = Storage::disk('public')->path('uploads/'.$upload->filename);
        $this->assertFileExists($finalPath);
        $duration = (float) trim((string) shell_exec(sprintf(
            'ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 %s 2>/dev/null',
            escapeshellarg($finalPath)
        )));
        $this->assertGreaterThan(2.0, $duration);
        $this->assertLessThan(4.2, $duration);
    }

    public function test_create_showcase_optimizes_heavy_image(): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD required');
        }

        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $watchface);

        $upload = $this->createUpload($user);
        $beforeSize = (int) $upload->size;

        Sanctum::actingAs($user);
        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyShowcaseModeration')->once();
        });

        $this->postJson('/api/showcases', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Лёгкое фото',
        ])->assertCreated();

        $upload->refresh();
        $this->assertTrue(
            in_array($upload->mime, ['image/webp', 'image/jpeg'], true),
            'image must be converted to webp/jpeg'
        );
        $this->assertNotNull($upload->optimized_filename);
        $this->assertLessThan($beforeSize, (int) $upload->size);
        $this->assertTrue(Storage::disk('public')->exists('uploads/'.$upload->optimized_filename));
    }

    public function test_homepage_showcases_returns_approved_when_enabled(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $watchface);
        $upload = $this->createUpload($user);

        $approved = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
            'likes_count' => 5,
        ]);
        Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($user)->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        $response = $this->getJson('/api/showcases/homepage');
        $response->assertOk()
            ->assertJsonPath('enabled', true);
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($approved->id, $ids);
        $this->assertCount(1, $ids);
    }

    public function test_popular_sort_prefers_recent_likes_over_old_likes(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $this->grantSale($author, $watchface);

        $oldPopular = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($author)->id,
            'status' => Showcase::STATUS_APPROVED,
            'likes_count' => 10,
            'moderated_at' => now()->subDays(20),
        ]);
        Showcase::query()->whereKey($oldPopular->id)->update([
            'created_at' => now()->subDays(20),
            'updated_at' => now()->subDays(20),
            'moderated_at' => now()->subDays(20),
        ]);

        $recentRising = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($author)->id,
            'status' => Showcase::STATUS_APPROVED,
            'likes_count' => 3,
            'moderated_at' => now()->subDays(2),
        ]);
        Showcase::query()->whereKey($recentRising->id)->update([
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
            'moderated_at' => now()->subDays(2),
        ]);

        // Старые лайки (5+ дней) почти не весят из‑за полураспада 36 ч
        for ($i = 0; $i < 10; $i++) {
            $like = ShowcaseLike::create([
                'user_id' => User::factory()->create()->id,
                'showcase_id' => $oldPopular->id,
            ]);
            $like->forceFill([
                'created_at' => now()->subDays(5),
                'updated_at' => now()->subDays(5),
            ])->save();
        }

        // Свежие лайки за последние сутки
        for ($i = 0; $i < 3; $i++) {
            ShowcaseLike::create([
                'user_id' => User::factory()->create()->id,
                'showcase_id' => $recentRising->id,
            ]);
        }

        $response = $this->getJson('/api/showcases?sort=popular');
        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertSame([$recentRising->id, $oldPopular->id], $ids);
    }

    public function test_popular_sort_gives_novelty_boost_to_fresh_showcases(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $this->grantSale($author, $watchface);

        $stale = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($author)->id,
            'status' => Showcase::STATUS_APPROVED,
            'likes_count' => 2,
        ]);
        Showcase::query()->whereKey($stale->id)->update([
            'created_at' => now()->subDays(30),
            'updated_at' => now()->subDays(30),
            'moderated_at' => now()->subDays(30),
        ]);
        for ($i = 0; $i < 2; $i++) {
            $like = ShowcaseLike::create([
                'user_id' => User::factory()->create()->id,
                'showcase_id' => $stale->id,
            ]);
            $like->forceFill([
                'created_at' => now()->subDays(25),
                'updated_at' => now()->subDays(25),
            ])->save();
        }

        $fresh = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($author)->id,
            'status' => Showcase::STATUS_APPROVED,
            'likes_count' => 0,
            'moderated_at' => now()->subHour(),
        ]);

        $response = $this->getJson('/api/showcases?sort=popular');
        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertSame([$fresh->id, $stale->id], $ids);
    }

    public function test_popular_and_homepage_mix_hits_with_latest(): void
    {
        $author = User::factory()->create();
        $wfHit = $this->createWatchface();
        $wfFresh = $this->createWatchface();
        $this->grantSale($author, $wfHit);
        $this->grantSale($author, $wfFresh);

        // Хиты (старые, много свежих лайков) — займут popular-слоты
        $hits = [];
        for ($i = 0; $i < 7; $i++) {
            $s = Showcase::create([
                'user_id' => $author->id,
                'watchface_id' => $wfHit->id,
                'upload_id' => $this->createUpload($author)->id,
                'status' => Showcase::STATUS_APPROVED,
                'likes_count' => 8,
                'moderated_at' => now()->subDays(10),
            ]);
            Showcase::query()->whereKey($s->id)->update([
                'created_at' => now()->subDays(10),
                'updated_at' => now()->subDays(10),
                'moderated_at' => now()->subDays(10),
            ]);
            for ($l = 0; $l < 8; $l++) {
                ShowcaseLike::create([
                    'user_id' => User::factory()->create()->id,
                    'showcase_id' => $s->id,
                ]);
            }
            $hits[] = $s->id;
        }

        // Свежие без лайков — не в топе score, но должны попасть в 30% latest
        $freshIds = [];
        for ($i = 0; $i < 5; $i++) {
            $s = Showcase::create([
                'user_id' => $author->id,
                'watchface_id' => $wfFresh->id,
                'upload_id' => $this->createUpload($author)->id,
                'status' => Showcase::STATUS_APPROVED,
                'likes_count' => 0,
                'moderated_at' => now()->subMinutes(5 - $i),
            ]);
            $freshIds[] = $s->id;
        }

        $limit = 10;
        $popularLimit = (int) max(1, round($limit * 0.7)); // 7
        $latestLimit = $limit - $popularLimit; // 3

        $homeIds = collect($this->getJson('/api/showcases/homepage?limit=10')->json('data'))
            ->pluck('id')
            ->all();
        $feedIds = collect($this->getJson('/api/showcases?sort=popular&per_page=10')->json('data'))
            ->pluck('id')
            ->all();

        $this->assertSame($homeIds, $feedIds, 'главная и «Популярные» (стр.1) — один mix');
        $this->assertCount(10, $homeIds);
        $this->assertCount(10, array_unique($homeIds), 'без дублей');

        $homeHits = array_values(array_intersect($homeIds, $hits));
        $homeFresh = array_values(array_intersect($homeIds, $freshIds));
        $this->assertCount($popularLimit, $homeHits);
        $this->assertCount($latestLimit, $homeFresh);
        // Первый — хит; свежие не свалены в хвост целиком
        $this->assertContains($homeIds[0], $hits);
        $this->assertNotSame(
            array_slice($homeIds, $popularLimit),
            $homeFresh,
            'свежие должны быть вплетены, а не только в конце'
        );
        $freshPositions = [];
        foreach ($homeIds as $idx => $id) {
            if (in_array($id, $freshIds, true)) {
                $freshPositions[] = $idx;
            }
        }
        $this->assertLessThan(7, min($freshPositions), 'хотя бы один свежий в первой половине ряда');
    }

    public function test_popular_second_page_does_not_repeat_first_page(): void
    {
        $author = User::factory()->create();
        $wfHit = $this->createWatchface();
        $wfFresh = $this->createWatchface();
        $this->grantSale($author, $wfHit);
        $this->grantSale($author, $wfFresh);

        for ($i = 0; $i < 8; $i++) {
            $s = Showcase::create([
                'user_id' => $author->id,
                'watchface_id' => $wfHit->id,
                'upload_id' => $this->createUpload($author)->id,
                'status' => Showcase::STATUS_APPROVED,
                'likes_count' => 6,
                'moderated_at' => now()->subDays(20),
            ]);
            Showcase::query()->whereKey($s->id)->update([
                'created_at' => now()->subDays(20),
                'updated_at' => now()->subDays(20),
                'moderated_at' => now()->subDays(20),
            ]);
            for ($l = 0; $l < 6; $l++) {
                ShowcaseLike::create([
                    'user_id' => User::factory()->create()->id,
                    'showcase_id' => $s->id,
                ]);
            }
        }

        for ($i = 0; $i < 4; $i++) {
            Showcase::create([
                'user_id' => $author->id,
                'watchface_id' => $wfFresh->id,
                'upload_id' => $this->createUpload($author)->id,
                'status' => Showcase::STATUS_APPROVED,
                'likes_count' => 0,
                'moderated_at' => now()->subMinutes(10 - $i),
            ]);
        }

        $first = collect($this->getJson('/api/showcases?sort=popular&per_page=10')->json('data'))
            ->pluck('id')
            ->all();
        $secondResponse = $this->getJson('/api/showcases?sort=popular&per_page=10&page=2');
        $secondResponse->assertOk();
        $second = collect($secondResponse->json('data'))->pluck('id')->all();

        $this->assertCount(10, array_unique($first));
        $this->assertCount(2, $second);
        $this->assertSame([], array_values(array_intersect($first, $second)));
        $this->assertSame(2, $secondResponse->json('meta.last_page'));
    }

    public function test_feed_shows_only_approved(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $watchface);
        $upload = $this->createUpload($user);

        $approved = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
        ]);
        Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($user)->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        $response = $this->getJson('/api/showcases');
        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($approved->id, $ids);
        $this->assertCount(1, $ids);
        $item = collect($response->json('data'))->firstWhere('id', $approved->id);
        $this->assertSame('Showcase Studio', $item['watchface']['brand'] ?? null);
        $this->assertArrayHasKey('icon', $item['watchface']);
    }

    public function test_view_increments_and_debounces(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
            'views_count' => 0,
        ]);

        $first = $this->postJson('/api/showcases/'.$showcase->id.'/view');
        $first->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('counted', true)
            ->assertJsonPath('views_count', 1);

        $second = $this->postJson('/api/showcases/'.$showcase->id.'/view');
        $second->assertOk()
            ->assertJsonPath('counted', false)
            ->assertJsonPath('views_count', 1);

        $this->assertSame(1, (int) $showcase->fresh()->views_count);

        $show = $this->getJson('/api/showcases/'.$showcase->id);
        $show->assertOk()->assertJsonPath('views_count', 1);
    }

    public function test_like_and_comment_on_approved_showcase(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $viewer = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
        ]);

        Sanctum::actingAs($viewer);

        $this->postJson("/api/showcases/{$showcase->id}/like/toggle")
            ->assertCreated()
            ->assertJson(['liked' => true, 'likes_count' => 1]);

        $this->assertDatabaseHas('showcase_likes', [
            'user_id' => $viewer->id,
            'showcase_id' => $showcase->id,
        ]);

        $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Отлично смотрится!',
        ])->assertCreated()
            ->assertJsonPath('comment.body', 'Отлично смотрится!');

        $this->assertEquals(1, ShowcaseComment::where('showcase_id', $showcase->id)->count());
        $this->assertEquals(1, $showcase->fresh()->comments_count);

        $commentId = ShowcaseComment::where('showcase_id', $showcase->id)->value('id');

        $this->putJson("/api/showcases/{$showcase->id}/comments/{$commentId}", [
            'body' => 'Обновлённый текст',
        ])->assertOk()
            ->assertJsonPath('comment.body', 'Обновлённый текст');

        $this->assertEquals('Обновлённый текст', ShowcaseComment::find($commentId)?->body);

        $this->deleteJson("/api/showcases/{$showcase->id}/comments/{$commentId}")
            ->assertOk()
            ->assertJsonPath('comments_count', 0);

        $this->assertEquals(0, ShowcaseComment::where('showcase_id', $showcase->id)->count());
        $this->assertEquals(0, $showcase->fresh()->comments_count);
    }

    public function test_user_cannot_edit_others_comment(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $stranger = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
        ]);

        $comment = ShowcaseComment::create([
            'showcase_id' => $showcase->id,
            'user_id' => $commenter->id,
            'body' => 'Чужой комментарий',
        ]);

        Sanctum::actingAs($stranger);
        $this->putJson("/api/showcases/{$showcase->id}/comments/{$comment->id}", [
            'body' => 'Взлом',
        ])->assertForbidden();

        $this->assertEquals('Чужой комментарий', $comment->fresh()->body);
    }

    public function test_user_cannot_delete_others_comment(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $stranger = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
            'comments_count' => 1,
        ]);

        $comment = ShowcaseComment::create([
            'showcase_id' => $showcase->id,
            'user_id' => $commenter->id,
            'body' => 'Чужой комментарий',
        ]);

        Sanctum::actingAs($stranger);
        $this->deleteJson("/api/showcases/{$showcase->id}/comments/{$comment->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('showcase_comments', [
            'id' => $comment->id,
            'deleted_at' => null,
        ]);
    }

    public function test_like_and_comment_notify_showcase_author(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create(['notify_showcase_engagement' => true]);
        $viewer = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
        ]);

        $notifications = Mockery::mock(\App\Services\NotificationService::class);
        $notifications->shouldReceive('notifyShowcaseLiked')->once()->with(
            Mockery::on(fn ($s) => (int) $s->id === (int) $showcase->id),
            Mockery::on(fn ($u) => (int) $u->id === (int) $viewer->id)
        );
        $notifications->shouldReceive('notifyShowcaseCommented')->once();
        $this->app->instance(\App\Services\NotificationService::class, $notifications);

        Sanctum::actingAs($viewer);
        $this->postJson("/api/showcases/{$showcase->id}/like/toggle")
            ->assertCreated()
            ->assertJsonPath('liked', true);

        $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Круто!',
        ])->assertCreated();
    }

    public function test_comment_replies_ordered_oldest_first_and_nested(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $replier = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
            'comments_count' => 0,
        ]);

        Sanctum::actingAs($commenter);
        $first = $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Первый',
        ])->assertCreated()->json('comment');

        Sanctum::actingAs($replier);
        $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Второй корневой',
        ])->assertCreated();

        Sanctum::actingAs($replier);
        $replyA = $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Ответ 1',
            'parent_id' => $first['id'],
        ])->assertCreated()->json('comment');

        $this->assertSame($first['id'], $replyA['parent_id']);

        $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Ответ 2',
            'parent_id' => $first['id'],
        ])->assertCreated();

        // Ответ на ответ → к корню
        $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Ответ 3',
            'parent_id' => $replyA['id'],
        ])->assertCreated()->assertJsonPath('comment.parent_id', $first['id']);

        $list = $this->getJson("/api/showcases/{$showcase->id}/comments")
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $list);
        $this->assertSame('Первый', $list[0]['body']);
        $this->assertSame('Второй корневой', $list[1]['body']);
        $this->assertCount(3, $list[0]['replies']);
        $this->assertSame('Ответ 1', $list[0]['replies'][0]['body']);
        $this->assertSame('Ответ 2', $list[0]['replies'][1]['body']);
        $this->assertSame('Ответ 3', $list[0]['replies'][2]['body']);
        $this->assertSame(3, $list[0]['replies_count']);
        $this->assertEquals(5, $showcase->fresh()->comments_count);
    }

    public function test_reply_notifies_parent_author(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create(['notify_showcase_engagement' => true]);
        $commenter = User::factory()->create(['notify_showcase_engagement' => true]);
        $replier = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
        ]);

        $parent = ShowcaseComment::create([
            'showcase_id' => $showcase->id,
            'user_id' => $commenter->id,
            'body' => 'Родитель',
        ]);

        $notifications = Mockery::mock(\App\Services\NotificationService::class);
        $notifications->shouldReceive('notifyShowcaseCommentReply')->once()->with(
            Mockery::on(fn ($s) => (int) $s->id === (int) $showcase->id),
            Mockery::on(fn ($u) => (int) $u->id === (int) $replier->id),
            Mockery::on(fn ($c) => (int) $c->id === (int) $parent->id),
            Mockery::type(ShowcaseComment::class)
        );
        $notifications->shouldReceive('notifyShowcaseCommented')->once();
        $this->app->instance(\App\Services\NotificationService::class, $notifications);

        Sanctum::actingAs($replier);
        $this->postJson("/api/showcases/{$showcase->id}/comments", [
            'body' => 'Ответ!',
            'parent_id' => $parent->id,
        ])->assertCreated();
    }

    public function test_delete_parent_removes_replies_and_updates_count(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $commenter = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
            'comments_count' => 3,
        ]);

        $parent = ShowcaseComment::create([
            'showcase_id' => $showcase->id,
            'user_id' => $commenter->id,
            'body' => 'Родитель',
        ]);
        ShowcaseComment::create([
            'showcase_id' => $showcase->id,
            'user_id' => $author->id,
            'parent_id' => $parent->id,
            'body' => 'Ответ 1',
        ]);
        ShowcaseComment::create([
            'showcase_id' => $showcase->id,
            'user_id' => $author->id,
            'parent_id' => $parent->id,
            'body' => 'Ответ 2',
        ]);

        Sanctum::actingAs($commenter);
        $this->deleteJson("/api/showcases/{$showcase->id}/comments/{$parent->id}")
            ->assertOk()
            ->assertJsonPath('comments_count', 0);

        $this->assertEquals(0, ShowcaseComment::where('showcase_id', $showcase->id)->count());
    }

    public function test_approve_notifies_watchface_developer(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        $notifications = Mockery::mock(\App\Services\NotificationService::class);
        $notifications->shouldReceive('notifyShowcaseModerationResult')->once();
        $notifications->shouldReceive('notifyDeveloperWatchfaceShowcase')->once()->with(
            Mockery::on(fn ($s) => (int) $s->id === (int) $showcase->id)
        );
        $this->app->instance(\App\Services\NotificationService::class, $notifications);

        $result = app(ShowcaseModerationService::class)->approve($showcase);
        $this->assertTrue($result['ok']);
    }

    public function test_moderation_approve_and_reject(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        $upload = $this->createUpload($user);

        \App\Models\UserDevice::create([
            'user_id' => $user->id,
            'device_type' => 'phone',
            'push_token' => 'fcm-token-showcase-1',
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        $push = \Mockery::mock(\App\Services\PushNotificationService::class);
        $push->shouldReceive('send')
            ->once()
            ->withArgs(function ($tokens, $title, $body, $image, $data) {
                return in_array('fcm-token-showcase-1', $tokens, true)
                    && ($data['type'] ?? null) === 'showcase_approved'
                    && ($data['navigate_to'] ?? null) === 'showcase';
            });
        $push->shouldReceive('send')
            ->once()
            ->withArgs(function ($tokens, $title, $body, $image, $data) {
                return ($data['type'] ?? null) === 'showcase_rejected'
                    && ($data['navigate_to'] ?? null) === 'my_showcases';
            });
        $this->app->instance(\App\Services\PushNotificationService::class, $push);

        $showcase = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        $service = app(ShowcaseModerationService::class);
        $approved = $service->approve($showcase, $admin);
        $this->assertTrue($approved['ok']);
        $this->assertEquals(Showcase::STATUS_APPROVED, $showcase->fresh()->status);

        $pending = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($user)->id,
            'status' => Showcase::STATUS_PENDING,
        ]);
        $rejected = $service->reject($pending, $admin, 'Не подходит');
        $this->assertTrue($rejected['ok']);
        $this->assertEquals(Showcase::STATUS_REJECTED, $pending->fresh()->status);
    }

    public function test_telegram_webhook_routes_showcase_callback(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $upload = $this->createUpload($user);

        $showcase = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        $mock = Mockery::mock(TelegramBotService::class);
        $mock->shouldReceive('isEnabled')->andReturn(true);
        $mock->shouldReceive('handleShowcaseCallback')
            ->once()
            ->andReturnUsing(function () use ($showcase) {
                return app(ShowcaseModerationService::class)->approve($showcase->fresh());
            });
        $this->app->instance(TelegramBotService::class, $mock);

        $this->postJson('/api/telegram/webhook', [
            'callback_query' => [
                'id' => 'cb1',
                'data' => 'showcase:approve:'.$showcase->id,
                'from' => ['id' => 1, 'username' => 'admin'],
                'message' => [
                    'message_id' => 10,
                    'chat' => ['id' => 999001, 'type' => 'private'],
                    'caption' => 'test',
                ],
            ],
        ])->assertOk();

        $this->assertEquals(Showcase::STATUS_APPROVED, $showcase->fresh()->status);
    }

    public function test_eligible_watchfaces_lists_purchases(): void
    {
        $watchface = $this->createWatchface();
        $other = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $watchface);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/showcases/eligible-watchfaces');
        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($watchface->id, $ids);
        $this->assertNotContains($other->id, $ids);
        $this->assertSame($watchface->id, $response->json('preferred_watchface_id'));
    }

    public function test_eligible_prefers_latest_installation(): void
    {
        $older = $this->createWatchface();
        $newer = $this->createWatchface();
        $user = User::factory()->create();
        $this->grantSale($user, $older);
        $this->grantSale($user, $newer);

        \App\Models\WatchfaceInstallation::create([
            'install_id' => 'inst-old-'.uniqid(),
            'user_id' => $user->id,
            'watchface_id' => $older->id,
            'status' => 'installed',
        ]);
        \App\Models\WatchfaceInstallation::create([
            'install_id' => 'inst-new-'.uniqid(),
            'user_id' => $user->id,
            'watchface_id' => $newer->id,
            'status' => 'installed',
        ]);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/showcases/eligible-watchfaces');
        $response->assertOk()
            ->assertJsonPath('preferred_watchface_id', $newer->id);
        $this->assertSame($newer->id, $response->json('data.0.id'));
    }

    public function test_developer_can_create_showcase_without_purchase(): void
    {
        $watchface = $this->createWatchface();
        $developer = User::find($watchface->developer_id);
        $upload = $this->createUpload($developer);
        Sanctum::actingAs($developer);

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyShowcaseModeration')->once();
        });

        $this->postJson('/api/showcases', [
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Демо от автора',
        ])->assertCreated()
            ->assertJsonPath('showcase.status', 'pending');
    }

    public function test_eligible_watchfaces_includes_developer_own(): void
    {
        $watchface = $this->createWatchface();
        $developer = User::find($watchface->developer_id);
        Sanctum::actingAs($developer);

        $response = $this->getJson('/api/showcases/eligible-watchfaces');
        $response->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();
        $this->assertContains($watchface->id, $ids);
    }

    public function test_author_can_delete_own_showcase(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $this->grantSale($author, $watchface);
        $upload = $this->createUpload($author);

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
        ]);

        Sanctum::actingAs($author);
        $this->deleteJson('/api/showcases/'.$showcase->id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Обзор удалён');

        $this->assertDatabaseMissing('showcases', ['id' => $showcase->id]);
    }

    public function test_author_can_see_own_pending_showcase(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();
        $upload = $this->createUpload($user);
        $showcase = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        Sanctum::actingAs($user);
        $this->getJson("/api/showcases/{$showcase->id}")
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger);
        $this->getJson("/api/showcases/{$showcase->id}")
            ->assertNotFound();
    }

    public function test_og_image_returns_jpeg_for_approved_showcase(): void
    {
        $watchface = $this->createWatchface();
        $author = User::factory()->create();
        $upload = $this->createUpload($author);

        // WebP poster — endpoint должен отдать JPEG (Telegram не рендерит WebP)
        if (function_exists('imagewebp')) {
            $webpName = 'test-showcase-poster-'.uniqid().'.webp';
            $webpPath = Storage::disk('public')->path('uploads/'.$webpName);
            $img = imagecreatetruecolor(320, 480);
            $color = imagecolorallocate($img, 10, 20, 30);
            imagefilledrectangle($img, 0, 0, 319, 479, $color);
            imagewebp($img, $webpPath, 80);
            imagedestroy($img);
            $upload->thumbnail_filename = $webpName;
            $upload->save();
        }

        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'status' => Showcase::STATUS_APPROVED,
        ]);

        $show = $this->getJson("/api/showcases/{$showcase->id}");
        $show->assertOk();
        $ogUrl = (string) $show->json('og_image_url');
        // Не /api/… — robots.txt Disallow: /api/, TelegramBot не скачает превью
        $this->assertStringNotContainsString('/api/', $ogUrl);
        $this->assertStringContainsString('/storage/uploads/', $ogUrl);
        $this->assertStringContainsString('_tg_share.jpg', $ogUrl);

        $response = $this->get("/api/showcases/{$showcase->id}/og-image");
        $response->assertOk();
        $this->assertStringContainsString('image/', (string) $response->headers->get('Content-Type'));
        $this->assertTrue(
            $showcase->fresh()->load('upload')->ogImageLocalPath() !== null
        );
    }

    public function test_share_short_url_returns_og_html_for_telegram(): void
    {
        $watchface = $this->createWatchface();
        $watchface->update(['title' => 'Share Face']);
        $author = User::factory()->create(['name' => 'Author']);
        $upload = $this->createUpload($author);
        $showcase = Showcase::create([
            'user_id' => $author->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => 'Тест с emoji 👷‍♂️',
            'status' => Showcase::STATUS_APPROVED,
        ]);

        $browser = $this->get("/t/{$showcase->id}");
        $browser->assertRedirect();

        $tg = $this->withHeaders([
            'User-Agent' => 'TelegramBot (like TwitterBot)',
        ])->get("/t/{$showcase->id}");

        $tg->assertOk();
        $tg->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertNull($tg->headers->get('X-Robots-Tag'));
        $body = $tg->getContent();
        $this->assertStringContainsString('og:image', $body);
        $this->assertStringContainsString('summary_large_image', $body);
        $this->assertStringContainsString('Share Face', $body);
        $this->assertStringNotContainsString('👷', $body);
        $this->assertStringContainsString('https://watchapps.ru/showcases/'.$showcase->id, $body);
        $this->assertStringContainsString('og:url', $body);
        // В og:image не должно быть &amp; — Telegram ломает такой URL
        preg_match_all('/property="og:image" content="([^"]+)"/', $body, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $img) {
            $this->assertStringNotContainsString('&amp;', $img, 'og:image URL must not contain &amp;');
        }
        $this->assertStringNotContainsString('noindex', $body);

        $jpg = $this->get("/t/{$showcase->id}.jpg");
        $jpg->assertOk();
        $this->assertStringContainsString('image/jpeg', (string) $jpg->headers->get('Content-Type'));

        // Алиас /s/{id}
        $this->withHeaders(['User-Agent' => 'TelegramBot (like TwitterBot)'])
            ->get("/s/{$showcase->id}")
            ->assertOk();
    }

    public function test_retention_keeps_latest_100_and_pending(): void
    {
        $watchface = $this->createWatchface();
        $user = User::factory()->create();

        $oldIds = [];
        for ($i = 0; $i < 5; $i++) {
            $oldIds[] = Showcase::create([
                'user_id' => $user->id,
                'watchface_id' => $watchface->id,
                'upload_id' => $this->createUpload($user)->id,
                'status' => Showcase::STATUS_APPROVED,
            ])->id;
        }

        $pendingOld = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $this->createUpload($user)->id,
            'status' => Showcase::STATUS_PENDING,
        ]);

        $keepIds = [];
        for ($i = 0; $i < ShowcaseRetentionService::KEEP_LIMIT; $i++) {
            $keepIds[] = Showcase::create([
                'user_id' => $user->id,
                'watchface_id' => $watchface->id,
                'upload_id' => $this->createUpload($user)->id,
                'status' => Showcase::STATUS_APPROVED,
            ])->id;
        }

        $deleted = app(ShowcaseRetentionService::class)->prune();

        $this->assertSame(5, $deleted);
        foreach ($oldIds as $id) {
            $this->assertDatabaseMissing('showcases', ['id' => $id]);
        }
        $this->assertDatabaseHas('showcases', ['id' => $pendingOld->id, 'status' => 'pending']);
        foreach ($keepIds as $id) {
            $this->assertDatabaseHas('showcases', ['id' => $id]);
        }
        $this->assertEquals(
            ShowcaseRetentionService::KEEP_LIMIT + 1,
            Showcase::query()->count()
        );
    }
}
