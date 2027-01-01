<?php

namespace Tests\Feature;

use App\Models\ConstructorAsset;
use App\Models\User;
use App\Models\UserRole;
use App\Services\WatchfaceConstructorCompilerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

class ConstructorAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_list_constructor_assets(): void
    {
        $this->getJson('/api/constructor/assets')->assertStatus(401);
        $this->getJson('/api/admin/constructor-assets')->assertStatus(401);
    }

    public function test_user_sees_only_active_assets(): void
    {
        $activeSlug = 'bg-active-'.uniqid();
        $hiddenSlug = 'bg-hidden-'.uniqid();
        ConstructorAsset::create([
            'type' => 'background',
            'name' => 'Активный',
            'slug' => $activeSlug,
            'file_url' => 'https://example.com/a.png',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        ConstructorAsset::create([
            'type' => 'background',
            'name' => 'Скрытый',
            'slug' => $hiddenSlug,
            'file_url' => 'https://example.com/b.png',
            'is_active' => false,
            'sort_order' => 2,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $items = $this->getJson('/api/constructor/assets')
            ->assertOk()
            ->json('items');
        $slugs = collect($items)->pluck('slug');
        $this->assertTrue($slugs->contains($activeSlug));
        $this->assertFalse($slugs->contains($hiddenSlug));

        $this->getJson('/api/constructor/assets?type=font')
            ->assertOk()
            ->assertJsonMissing(['slug' => $activeSlug]);
    }

    public function test_catalog_returns_absolute_file_urls(): void
    {
        $slug = 'bg-rel-'.uniqid();
        ConstructorAsset::create([
            'type' => 'background',
            'name' => 'Rel',
            'slug' => $slug,
            'file_url' => '/storage/uploads/ctor_bg_test.png',
            'preview_url' => '/storage/uploads/ctor_bg_test.png',
            'is_active' => true,
            'requires_vip' => false,
            'sort_order' => 1,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $items = $this->getJson('/api/constructor/assets?type=background')
            ->assertOk()
            ->json('items');

        $item = collect($items)->firstWhere('slug', $slug);
        $this->assertNotNull($item);
        $this->assertMatchesRegularExpression('#^https?://.+#', (string) $item['file_url']);
        $this->assertStringContainsString('/storage/uploads/ctor_bg_test.png', (string) $item['file_url']);
        $this->assertMatchesRegularExpression('#^https?://.+#', (string) $item['preview_url']);
    }

    public function test_non_admin_cannot_manage_assets(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/admin/constructor-assets', [
            'type' => 'icon',
            'name' => 'Тест',
            'file_url' => 'https://example.com/i.png',
        ])->assertStatus(403);
    }

    public function test_admin_can_create_asset_without_name(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $create = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'hand',
            'subtype' => 'hour',
            'file_url' => 'https://example.com/hour-auto.png',
            'is_active' => true,
        ]);

        $create->assertCreated();
        $name = $create->json('item.name');
        $this->assertIsString($name);
        $this->assertStringStartsWith('Стрелка ', $name);
        $this->assertNotEmpty($create->json('item.slug'));
    }

    public function test_admin_can_crud_constructor_assets(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $create = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'hand',
            'subtype' => 'hour',
            'name' => 'Классическая часовая',
            'file_url' => 'https://example.com/hour.png',
            'preview_url' => 'https://example.com/hour-prev.png',
            'meta' => ['pivot' => 'center'],
            'is_active' => true,
        ]);

        $create->assertCreated()
            ->assertJsonPath('item.type', 'hand')
            ->assertJsonPath('item.subtype', 'hour')
            ->assertJsonPath('item.name', 'Классическая часовая')
            ->assertJsonPath('item.requires_vip', false);

        $id = $create->json('item.id');
        $slug = $create->json('item.slug');
        $this->assertNotEmpty($slug);
        $this->assertDatabaseHas('constructor_assets', [
            'id' => $id,
            'slug' => $slug,
            'requires_vip' => false,
        ]);

        $this->getJson('/api/admin/constructor-assets?type=hand')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->putJson('/api/admin/constructor-assets/'.$id, [
            'name' => 'Часовая v2',
            'is_active' => false,
            'requires_vip' => true,
        ])->assertOk()
            ->assertJsonPath('item.name', 'Часовая v2')
            ->assertJsonPath('item.is_active', false)
            ->assertJsonPath('item.requires_vip', true);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->getJson('/api/constructor/assets?type=hand')
            ->assertOk()
            ->assertJsonCount(0, 'items');

        Sanctum::actingAs($admin);
        $this->deleteJson('/api/admin/constructor-assets/'.$id)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('constructor_assets', ['id' => $id]);
    }

    public function test_public_catalog_shows_vip_assets_with_flag_for_non_vip(): void
    {
        $freeSlug = 'bg-free-'.uniqid();
        $vipSlug = 'bg-vip-'.uniqid();
        ConstructorAsset::create([
            'type' => 'background',
            'name' => 'Обычный',
            'slug' => $freeSlug,
            'file_url' => 'https://example.com/free.png',
            'is_active' => true,
            'requires_vip' => false,
            'sort_order' => 10,
        ]);
        ConstructorAsset::create([
            'type' => 'background',
            'name' => 'VIP фон',
            'slug' => $vipSlug,
            'file_url' => 'https://example.com/vip.png',
            'is_active' => true,
            'requires_vip' => true,
            'sort_order' => 1,
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $items = $this->getJson('/api/constructor/assets?type=background')
            ->assertOk()
            ->json('items');
        $bySlug = collect($items)->keyBy('slug');
        $this->assertTrue($bySlug->has($freeSlug));
        $this->assertTrue($bySlug->has($vipSlug));
        $this->assertFalse((bool) $bySlug[$freeSlug]['requires_vip']);
        $this->assertTrue((bool) $bySlug[$vipSlug]['requires_vip']);

        // VIP с бейджем всегда после бесплатных (даже при меньшем sort_order)
        $ordered = collect($items)->pluck('slug')->values()->all();
        $this->assertLessThan(
            array_search($vipSlug, $ordered, true),
            array_search($freeSlug, $ordered, true)
        );

        $user->is_vip = true;
        $user->save();

        $itemsVip = $this->getJson('/api/constructor/assets?type=background')
            ->assertOk()
            ->json('items');
        $slugsVip = collect($itemsVip)->pluck('slug');
        $this->assertTrue($slugsVip->contains($freeSlug));
        $this->assertTrue($slugsVip->contains($vipSlug));
    }

    public function test_admin_background_is_normalized_to_circular_450(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $uploads = storage_path('app/public/uploads');
        if (! is_dir($uploads)) {
            mkdir($uploads, 0755, true);
        }
        $srcName = 'raw_bg_'.uniqid('', true).'.png';
        $srcPath = $uploads.'/'.$srcName;
        $img = imagecreatetruecolor(640, 480);
        imagefill($img, 0, 0, imagecolorallocate($img, 10, 20, 30));
        imagepng($img, $srcPath);
        imagedestroy($img);

        $create = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'background',
            'name' => 'Нормализованный фон',
            'file_url' => '/storage/uploads/'.$srcName,
            'is_active' => true,
        ]);

        $create->assertCreated();
        $fileUrl = $create->json('item.file_url');
        $this->assertIsString($fileUrl);
        $this->assertStringContainsString('ctor_bg_', $fileUrl);

        $outPath = storage_path('app/public/uploads/'.basename($fileUrl));
        $this->assertFileExists($outPath);
        $size = getimagesize($outPath);
        $this->assertSame(450, $size[0] ?? 0);
        $this->assertSame(450, $size[1] ?? 0);
        $this->assertSame('image/png', $size['mime'] ?? null);

        @unlink($srcPath);
        @unlink($outPath);
    }

    public function test_admin_icon_is_normalized_to_transparent_50(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $uploads = storage_path('app/public/uploads');
        if (! is_dir($uploads)) {
            mkdir($uploads, 0755, true);
        }
        $srcName = 'raw_icon_'.uniqid('', true).'.png';
        $srcPath = $uploads.'/'.$srcName;
        $img = imagecreatetruecolor(300, 200);
        $white = imagecolorallocate($img, 255, 255, 255);
        $green = imagecolorallocate($img, 0, 180, 0);
        imagefill($img, 0, 0, $white);
        imagefilledellipse($img, 150, 100, 80, 80, $green);
        imagepng($img, $srcPath);
        imagedestroy($img);

        $create = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'icon',
            'name' => 'Нормализованная иконка',
            'file_url' => '/storage/uploads/'.$srcName,
            'is_active' => true,
        ]);

        $create->assertCreated();
        $fileUrl = $create->json('item.file_url');
        $this->assertIsString($fileUrl);
        $this->assertStringContainsString('ctor_icon_', $fileUrl);

        $outPath = storage_path('app/public/uploads/'.basename($fileUrl));
        $this->assertFileExists($outPath);
        $size = getimagesize($outPath);
        $this->assertSame(50, $size[0] ?? 0);
        $this->assertSame(50, $size[1] ?? 0);
        $this->assertSame('image/png', $size['mime'] ?? null);

        @unlink($srcPath);
        @unlink($outPath);
    }

    public function test_admin_indices_is_normalized_to_transparent_450(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $uploads = storage_path('app/public/uploads');
        if (! is_dir($uploads)) {
            mkdir($uploads, 0755, true);
        }
        $srcName = 'raw_indices_'.uniqid('', true).'.png';
        $srcPath = $uploads.'/'.$srcName;
        $img = imagecreatetruecolor(900, 600);
        $white = imagecolorallocate($img, 255, 255, 255);
        $blue = imagecolorallocate($img, 30, 80, 220);
        imagefill($img, 0, 0, $white);
        imagefilledellipse($img, 450, 300, 200, 200, $blue);
        imagepng($img, $srcPath);
        imagedestroy($img);

        $create = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'indices',
            'name' => 'Нормализованные индексы',
            'file_url' => '/storage/uploads/'.$srcName,
            'is_active' => true,
        ]);

        $create->assertCreated();
        $fileUrl = $create->json('item.file_url');
        $this->assertIsString($fileUrl);
        $this->assertStringContainsString('ctor_indices_', $fileUrl);

        $outPath = storage_path('app/public/uploads/'.basename($fileUrl));
        $this->assertFileExists($outPath);
        $size = getimagesize($outPath);
        $this->assertSame(450, $size[0] ?? 0);
        $this->assertSame(450, $size[1] ?? 0);
        $this->assertSame('image/png', $size['mime'] ?? null);

        @unlink($srcPath);
        @unlink($outPath);
    }

    public function test_admin_can_create_font_with_weights_meta(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/constructor-assets', [
            'type' => 'font',
            'name' => 'My Display',
            'slug' => 'my-display',
            'file_url' => 'https://example.com/fonts/my-display.ttf',
            'meta' => [
                'weights' => [
                    'normal' => 'https://example.com/fonts/my-display.ttf',
                    'bold' => 'https://example.com/fonts/my-display-bold.ttf',
                ],
            ],
        ])->assertCreated()
            ->assertJsonPath('item.slug', 'my-display')
            ->assertJsonPath('item.meta.weights.bold', 'https://example.com/fonts/my-display-bold.ttf');
    }

    public function test_compiler_downloads_catalog_font_by_slug(): void
    {
        $uploadsDir = storage_path('app/public/uploads');
        if (! is_dir($uploadsDir)) {
            mkdir($uploadsDir, 0755, true);
        }
        $src = resource_path('watchface-constructor/fonts/ctor_orbitron.ttf');
        $this->assertFileExists($src);
        $filename = 'ctor_catalog_demo_'.uniqid('', true).'.ttf';
        $local = $uploadsDir.'/'.$filename;
        $this->assertTrue(copy($src, $local));

        ConstructorAsset::create([
            'type' => ConstructorAsset::TYPE_FONT,
            'name' => 'Catalog Demo',
            'slug' => 'catalog-demo',
            'file_url' => '/storage/uploads/'.$filename,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'ensureDigitalTimeFonts');
        $method->setAccessible(true);

        $base = sys_get_temp_dir().'/ctor_catalog_font_'.uniqid('', true);
        $this->assertTrue(mkdir($base, 0755, true));

        $result = $method->invoke($service, $base, [
            'widgets' => [[
                'enabled' => true,
                'type' => 'time',
                'fontFamily' => 'catalog-demo',
            ]],
        ]);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertFileExists($base.'/res/font/ctor_catalog_demo.ttf');
        $this->assertContains('ctor_catalog_demo', $result['resources']);

        @unlink($base.'/res/font/ctor_catalog_demo.ttf');
        @rmdir($base.'/res/font');
        @rmdir($base.'/res');
        @rmdir($base);
        @unlink($local);
    }

    public function test_admin_can_create_hand_set_from_three_urls(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $makeHand = static function (string $name, int $thick, array $rgb) use ($dir): string {
            // Узкий ассет — как типичная загрузка; сервер кладёт на подложку 450×450.
            $path = $dir.'/'.$name;
            $img = imagecreatetruecolor(62, 450);
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $t = imagecolorallocatealpha($img, 0, 0, 0, 127);
            imagefill($img, 0, 0, $t);
            imagealphablending($img, true);
            $col = imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
            imagesetthickness($img, $thick);
            imageline($img, 31, 225, 31, 40, $col);
            imagepng($img, $path);
            imagedestroy($img);

            return '/storage/uploads/'.$name;
        };
        $h = $makeHand('handset_h_'.uniqid().'.png', 8, [220, 40, 40]);
        $m = $makeHand('handset_m_'.uniqid().'.png', 5, [40, 220, 40]);
        $s = $makeHand('handset_s_'.uniqid().'.png', 2, [40, 40, 220]);

        $create = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'hand',
            'subtype' => 'set',
            'name' => 'Классический набор',
            'hour_url' => $h,
            'minute_url' => $m,
            'second_url' => $s,
            'is_active' => true,
        ]);

        $create->assertCreated()
            ->assertJsonPath('item.subtype', 'set');

        $metaHour = (string) $create->json('item.meta.hour_url');
        $metaMinute = (string) $create->json('item.meta.minute_url');
        $metaSecond = (string) $create->json('item.meta.second_url');
        $this->assertStringContainsString('ctor_hand_', $metaHour);
        $this->assertStringContainsString('ctor_hand_', $metaMinute);
        $this->assertStringContainsString('ctor_hand_', $metaSecond);
        $this->assertNotSame(
            \App\Models\ConstructorAsset::absolutePublicUrl($h),
            $metaHour,
            'Часовая должна быть пересохранена на подложку 450×450'
        );

        $fileUrl = (string) $create->json('item.file_url');
        $previewUrl = (string) $create->json('item.preview_url');
        $this->assertStringContainsString('ctor_handset_', $fileUrl);
        $this->assertStringContainsString('ctor_handset_', $previewUrl);

        $this->postJson('/api/admin/constructor-assets', [
            'type' => 'hand',
            'subtype' => 'set',
            'file_url' => 'https://example.com/only.png',
        ])->assertStatus(422);

        $otherFile = $makeHand('hand_other_'.uniqid().'.png', 4, [200, 200, 40]);
        $other = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'hand',
            'subtype' => 'other',
            'file_url' => $otherFile,
        ]);
        $other->assertCreated()
            ->assertJsonPath('item.subtype', 'other');
        $otherUrl = (string) $other->json('item.file_url');
        $this->assertStringContainsString('ctor_hand_', $otherUrl);
        $otherPath = storage_path('app/public/uploads/'.basename(parse_url($otherUrl, PHP_URL_PATH) ?: ''));
        $this->assertFileExists($otherPath);
        $otherSize = @getimagesize($otherPath);
        $this->assertSame(150, $otherSize[0] ?? 0);
        $this->assertSame(150, $otherSize[1] ?? 0);
    }

    public function test_admin_can_toggle_requires_vip_on_hand_set_without_recompose(): void
    {
        $admin = User::factory()->create();
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin']);
        Sanctum::actingAs($admin);

        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $makeHand = static function (string $name, int $thick, array $rgb) use ($dir): string {
            $path = $dir.'/'.$name;
            $img = imagecreatetruecolor(62, 450);
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $t = imagecolorallocatealpha($img, 0, 0, 0, 127);
            imagefill($img, 0, 0, $t);
            imagealphablending($img, true);
            $col = imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
            imagesetthickness($img, $thick);
            imageline($img, 31, 225, 31, 40, $col);
            imagepng($img, $path);
            imagedestroy($img);

            return '/storage/uploads/'.$name;
        };
        $h = $makeHand('handset_vip_h_'.uniqid().'.png', 8, [220, 40, 40]);
        $m = $makeHand('handset_vip_m_'.uniqid().'.png', 5, [40, 220, 40]);
        $s = $makeHand('handset_vip_s_'.uniqid().'.png', 2, [40, 40, 220]);

        $create = $this->postJson('/api/admin/constructor-assets', [
            'type' => 'hand',
            'subtype' => 'set',
            'name' => 'Набор VIP/всем',
            'hour_url' => $h,
            'minute_url' => $m,
            'second_url' => $s,
            'is_active' => true,
            'requires_vip' => false,
        ]);
        $create->assertCreated()->assertJsonPath('item.requires_vip', false);
        $id = (int) $create->json('item.id');
        $fileUrlBefore = (string) $create->json('item.file_url');

        $toVip = $this->putJson('/api/admin/constructor-assets/'.$id, [
            'requires_vip' => true,
        ]);
        $toVip->assertOk()
            ->assertJsonPath('item.requires_vip', true)
            ->assertJsonPath('item.file_url', $fileUrlBefore);

        $toAll = $this->putJson('/api/admin/constructor-assets/'.$id, [
            'requires_vip' => false,
        ]);
        $toAll->assertOk()
            ->assertJsonPath('item.requires_vip', false)
            ->assertJsonPath('item.file_url', $fileUrlBefore);
    }
}
