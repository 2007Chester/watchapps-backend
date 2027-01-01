<?php

namespace Tests\Feature;

use App\Models\ConstructorWork;
use App\Models\User;
use App\Models\Watchface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ConstructorWorksTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_constructor_works(): void
    {
        $this->getJson('/api/constructor/works')->assertStatus(401);
    }

    public function test_listing_regenerates_a_missing_saved_preview(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $work = ConstructorWork::create([
            'user_id' => $user->id,
            'name' => 'Мой циферблат',
            'design' => ['background' => '#1a1a2e'],
            'preview_url' => 'https://watchapps.ru/storage/uploads/ctor_preview_client_v2_missing.png',
        ]);

        $previewUrl = $this->getJson('/api/constructor/works')->assertOk()->json('items.0.preview_url');

        $this->assertNotSame($work->preview_url, $previewUrl);
        $this->assertSame($previewUrl, $work->fresh()->preview_url);
        Storage::disk('public')->assertExists('uploads/'.basename(parse_url($previewUrl, PHP_URL_PATH)));
    }

    public function test_user_can_crud_constructor_works(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $design = [
            'name' => 'Тест',
            'layerOrder' => ['image_0', 'indices_0', 'hand_hour_0', 'hand_minute_0', 'widget_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 225],
                'customImageUrl' => '',
                'width' => 450,
                'height' => 450,
                'lockAspectRatio' => true,
                'rotationCenter' => ['x' => 225, 'y' => 225],
                'rotationAngle' => 0,
            ]],
            'indicesLayers' => [[
                'id' => 'indices_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'radius' => 42,
                'customImageUrl' => '',
            ]],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 225],
                'customImageUrl' => '',
                'style' => 'line',
            ]],
            'handMinutes' => [[
                'id' => 'hand_minute_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 225],
                'customImageUrl' => '',
                'style' => 'line',
            ]],
            'widgets' => [[
                'id' => 'widget_0',
                'enabled' => true,
                'type' => 'time',
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 120],
                'width' => 120,
                'height' => 40,
                'customImageUrl' => '',
            ]],
        ];

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Мой циферблат',
            'design' => $design,
        ]);

        $create->assertCreated()
            ->assertJsonPath('item.name', 'Мой циферблат');

        $id = $create->json('item.id');
        $this->assertNotNull($id);
        $this->assertDatabaseHas('constructor_works', [
            'id' => $id,
            'user_id' => $user->id,
            'name' => 'Мой циферблат',
        ]);

        $list = $this->getJson('/api/constructor/works');
        $list->assertOk()->assertJsonCount(1, 'items');

        $show = $this->getJson('/api/constructor/works/'.$id);
        $show->assertOk()
            ->assertJsonPath('item.id', $id)
            ->assertJsonPath('item.design.widgets.0.type', 'time');

        $update = $this->putJson('/api/constructor/works/'.$id, [
            'name' => 'Обновлённый',
            'design' => $design,
        ]);
        $update->assertOk()->assertJsonPath('item.name', 'Обновлённый');
        $this->assertSame(1, ConstructorWork::query()->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('constructor_works', [
            'id' => $id,
            'name' => 'Обновлённый',
        ]);

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->getJson('/api/constructor/works/'.$id)->assertStatus(404);
        $this->deleteJson('/api/constructor/works/'.$id)->assertStatus(404);

        Sanctum::actingAs($user);
        $this->deleteJson('/api/constructor/works/'.$id)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Работа удалена');
        $this->assertDatabaseMissing('constructor_works', ['id' => $id]);
    }

    public function test_compile_endpoint_requires_ownership_and_returns_json(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $work = ConstructorWork::create([
            'user_id' => $user->id,
            'name' => 'Сборка',
            'design' => [
                'name' => 'Сборка',
                'layerOrder' => [],
                'backgrounds' => [],
                'indicesLayers' => [],
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);

        $response = $this->postJson('/api/constructor/works/'.$work->id.'/compile');
        // Без шаблона — 422; если шаблон есть в БД окружения — 200 или 500 при ошибке apktool
        $this->assertContains($response->status(), [200, 422, 500]);
        $response->assertJsonStructure(['success', 'message']);

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/constructor/works/'.$work->id.'/compile')->assertStatus(404);
    }

    public function test_constructor_watchface_skips_purchase_for_owner(): void
    {
        $user = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $user->id,
            'title' => 'Ctor',
            'slug' => 'ctor-test-'.$user->id,
            'price' => 100,
            'is_free' => false,
            'type' => 'watchface',
            'status' => 'draft',
            'is_constructor_work' => true,
        ]);

        $this->assertTrue(
            \App\Support\WatchfaceInstallAccess::skipsPurchaseRequirement($user, $watchface)
        );

        $stranger = User::factory()->create();
        $this->assertFalse(
            \App\Support\WatchfaceInstallAccess::skipsPurchaseRequirement($stranger, $watchface)
        );
    }

    public function test_non_vip_user_style_sets_are_stripped_on_save(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $design = [
            'name' => 'Тест',
            'layerOrder' => ['image_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [[
                'id' => 'indices_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'backgroundStyleOptions' => [[
                'id' => 'bg_style_1',
                'type' => 'color',
                'colors' => ['#ff0000'],
            ]],
            'defaultBackgroundStyleId' => 'bg_style_1',
            'indicesStyleOptions' => [[
                'id' => 'idx_style_1',
                'layers' => [[
                    'id' => 'indices_0',
                    'enabled' => true,
                    'color' => '#00ff00',
                    'opacity' => 100,
                    'customImageUrl' => '',
                ]],
            ]],
            'defaultIndicesStyleId' => 'idx_style_1',
            'handsStyleOptions' => [[
                'id' => 'handsset_1',
                'handHours' => [['id' => 'hand_hour_0', 'enabled' => true, 'color' => '#ffffff']],
                'handMinutes' => [['id' => 'hand_minute_0', 'enabled' => true, 'color' => '#e0e0e0']],
                'handSeconds' => [['id' => 'hand_second_0', 'enabled' => true, 'color' => '#ef4444']],
                'handsSetPreset' => 'classic',
                'handsSecondMotion' => 'sweep',
            ]],
            'defaultHandsStyleId' => 'handsset_1',
            'handHours' => [],
            'handMinutes' => [],
            'widgets' => [],
        ];

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Без VIP',
            'design' => $design,
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertIsArray($stored->design);
        $this->assertSame([], $stored->design['backgroundStyleOptions'] ?? null);
        $this->assertSame('', $stored->design['defaultBackgroundStyleId'] ?? null);
        $this->assertSame([], $stored->design['indicesStyleOptions'] ?? null);
        $this->assertSame('', $stored->design['defaultIndicesStyleId'] ?? null);
        $this->assertSame([], $stored->design['handsStyleOptions'] ?? null);
        $this->assertSame('', $stored->design['defaultHandsStyleId'] ?? null);

        $show = $this->getJson('/api/constructor/works/'.$stored->id);
        $show->assertOk()
            ->assertJsonPath('item.design.backgroundStyleOptions', [])
            ->assertJsonPath('item.design.indicesStyleOptions', [])
            ->assertJsonPath('item.design.handsStyleOptions', []);
    }

    public function test_non_vip_user_cannot_save_catalog_hands_without_vip(): void
    {
        $user = User::factory()->create(['is_vip' => false, 'vip_expires_at' => null]);
        Sanctum::actingAs($user);

        $design = [
            'name' => 'Стрелки каталог',
            'layerOrder' => ['hand_hour_0', 'hand_minute_0', 'hand_second_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'customImageUrl' => 'https://example.com/vip-hand.png',
            ]],
            'handMinutes' => [[
                'id' => 'hand_minute_0',
                'enabled' => true,
                'color' => '#e0e0e0',
                'customImageUrl' => 'https://example.com/vip-hand.png',
            ]],
            'handSeconds' => [[
                'id' => 'hand_second_0',
                'enabled' => true,
                'color' => '#ef4444',
                'customImageUrl' => 'https://example.com/vip-hand.png',
            ]],
            'handOthers' => [[
                'id' => 'hand_other_0',
                'enabled' => true,
                'color' => '#22c55e',
                'customImageUrl' => 'https://example.com/other-hand.png',
                'dataType' => 'battery',
            ]],
            'widgets' => [],
            // Клиент не может сам выдать себе entitlement
            'vipEntitledImageUrls' => ['https://example.com/vip-hand.png'],
        ];

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Без VIP стрелки',
            'design' => $design,
        ]);
        $create->assertStatus(422)
            ->assertJsonPath('error', 'vip_required')
            ->assertJsonPath('success', false);
        $this->assertStringContainsString('VIP', (string) $create->json('message'));
        $this->assertSame(0, ConstructorWork::query()->where('user_id', $user->id)->count());
    }

    public function test_expired_vip_keeps_existing_features_on_update_and_get(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $design = [
            'name' => 'VIP work',
            'layerOrder' => ['image_0', 'progress_0', 'progress_1', 'progress_2'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [],
            'backgroundStyleOptions' => [[
                'id' => 'bg_style_1',
                'type' => 'color',
                'colors' => ['#ff0000'],
            ]],
            'defaultBackgroundStyleId' => 'bg_style_1',
            'handsStyleOptions' => [[
                'id' => 'handsset_1',
                'handHours' => [['id' => 'hand_hour_0', 'enabled' => true, 'color' => '#ffffff']],
                'handMinutes' => [['id' => 'hand_minute_0', 'enabled' => true, 'color' => '#e0e0e0']],
                'handSeconds' => [['id' => 'hand_second_0', 'enabled' => true, 'color' => '#ef4444']],
                'handsSetPreset' => 'classic',
                'handsSecondMotion' => 'sweep',
            ]],
            'defaultHandsStyleId' => 'handsset_1',
            'progressBars' => [
                ['id' => 'progress_0', 'enabled' => true, 'shape' => 'circular', 'dataType' => 'steps'],
                ['id' => 'progress_1', 'enabled' => true, 'shape' => 'circular', 'dataType' => 'battery'],
                ['id' => 'progress_2', 'enabled' => true, 'shape' => 'circular', 'dataType' => 'heart'],
            ],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'customImageUrl' => 'https://example.com/vip-hand.png',
            ]],
            'handMinutes' => [],
            'handSeconds' => [],
            'widgets' => [],
        ];

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'VIP work',
            'design' => $design,
        ]);
        $create->assertCreated();
        $id = (int) $create->json('item.id');
        $stored = ConstructorWork::query()->find($id);
        $this->assertCount(1, $stored->design['backgroundStyleOptions'] ?? []);
        $this->assertCount(3, $stored->design['progressBars'] ?? []);
        $this->assertSame(
            'https://example.com/vip-hand.png',
            $stored->design['handHours'][0]['customImageUrl'] ?? null
        );

        $user->is_vip = false;
        $user->vip_expires_at = now()->subDay();
        $user->save();

        $show = $this->getJson('/api/constructor/works/'.$id);
        $show->assertOk()
            ->assertJsonPath('item.design.backgroundStyleOptions.0.id', 'bg_style_1')
            ->assertJsonPath('item.design.handHours.0.customImageUrl', 'https://example.com/vip-hand.png');
        $this->assertCount(3, $show->json('item.design.progressBars'));

        $storedDesign = $show->json('item.design');
        $update = $this->putJson('/api/constructor/works/'.$id, [
            'name' => 'VIP work',
            'design' => $storedDesign,
        ]);
        $update->assertOk();
        $afterUpdate = $this->getJson('/api/constructor/works/'.$id);
        $afterUpdate->assertOk()
            ->assertJsonPath('item.design.backgroundStyleOptions.0.id', 'bg_style_1')
            ->assertJsonPath('item.design.handHours.0.customImageUrl', 'https://example.com/vip-hand.png');
        $this->assertCount(3, $afterUpdate->json('item.design.progressBars'));

        $storedDesign = $afterUpdate->json('item.design');
        $storedDesign['progressBars'][] = [
            'id' => 'progress_3',
            'enabled' => true,
            'shape' => 'circular',
            'dataType' => 'steps',
        ];
        $bump = $this->putJson('/api/constructor/works/'.$id, [
            'name' => 'VIP work',
            'design' => $storedDesign,
        ]);
        $bump->assertOk();
        $afterBump = $this->getJson('/api/constructor/works/'.$id);
        $this->assertCount(3, $afterBump->json('item.design.progressBars'));

        $kept = $afterBump->json('item.design');
        $kept['handHours'][0]['customImageUrl'] = 'https://example.com/another-hand.png';
        $newUrl = $this->putJson('/api/constructor/works/'.$id, [
            'name' => 'VIP work',
            'design' => $kept,
        ]);
        // Новый VIP-пресет без активной подписки сохранить нельзя.
        $newUrl->assertStatus(422)->assertJsonPath('error', 'vip_required');
        $afterNew = $this->getJson('/api/constructor/works/'.$id);
        $this->assertSame(
            'https://example.com/vip-hand.png',
            $afterNew->json('item.design.handHours.0.customImageUrl')
        );
        $entitled = $afterNew->json('item.design.vipEntitledImageUrls') ?? [];
        $this->assertContains('https://example.com/vip-hand.png', $entitled);
        $this->assertNotContains('https://example.com/another-hand.png', $entitled);
    }

    public function test_vip_user_can_save_style_sets(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $design = [
            'name' => 'VIP',
            'layerOrder' => ['image_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [[
                'id' => 'indices_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'backgroundStyleOptions' => [[
                'id' => 'bg_style_1',
                'type' => 'color',
                'colors' => ['#ff0000'],
            ]],
            'defaultBackgroundStyleId' => 'bg_style_1',
            'indicesStyleOptions' => [[
                'id' => 'idx_style_1',
                'layers' => [[
                    'id' => 'indices_0',
                    'enabled' => true,
                    'color' => '#00ff00',
                    'opacity' => 100,
                    'customImageUrl' => '',
                ]],
            ]],
            'defaultIndicesStyleId' => 'idx_style_1',
            'handsStyleOptions' => [[
                'id' => 'handsset_1',
                'handHours' => [['id' => 'hand_hour_0', 'enabled' => true, 'color' => '#ffffff']],
                'handMinutes' => [['id' => 'hand_minute_0', 'enabled' => true, 'color' => '#e0e0e0']],
                'handSeconds' => [['id' => 'hand_second_0', 'enabled' => true, 'color' => '#ef4444']],
                'handsSetPreset' => 'classic',
                'handsSecondMotion' => 'sweep',
            ]],
            'defaultHandsStyleId' => 'handsset_1',
            'handHours' => [],
            'handMinutes' => [],
            'widgets' => [],
        ];

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'С VIP',
            'design' => $design,
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(1, $stored->design['backgroundStyleOptions'] ?? []);
        $this->assertCount(1, $stored->design['indicesStyleOptions'] ?? []);
        $this->assertCount(1, $stored->design['handsStyleOptions'] ?? []);
        $this->assertSame('bg_style_1', $stored->design['defaultBackgroundStyleId'] ?? null);
    }

    public function test_non_vip_user_progress_bars_capped_at_two(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $bars = [];
        for ($i = 0; $i < 5; $i++) {
            $bars[] = [
                'id' => 'progress_'.$i,
                'enabled' => true,
                'dataType' => 'steps',
                'color' => '#3b82f6',
                'opacity' => 100,
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Прогресс без VIP',
            'design' => [
                'name' => 'Прогресс без VIP',
                'layerOrder' => array_column($bars, 'id'),
                'backgrounds' => [],
                'indicesLayers' => [],
                'progressBars' => $bars,
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(2, $stored->design['progressBars'] ?? []);
        $this->assertSame(['progress_0', 'progress_1'], array_column($stored->design['progressBars'], 'id'));
    }

    public function test_vip_user_can_save_up_to_eight_progress_bars(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $bars = [];
        for ($i = 0; $i < 8; $i++) {
            $bars[] = [
                'id' => 'progress_'.$i,
                'enabled' => true,
                'dataType' => 'steps',
                'color' => '#3b82f6',
                'opacity' => 100,
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Прогресс VIP',
            'design' => [
                'name' => 'Прогресс VIP',
                'layerOrder' => array_column($bars, 'id'),
                'backgrounds' => [],
                'indicesLayers' => [],
                'progressBars' => $bars,
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(8, $stored->design['progressBars'] ?? []);
    }

    public function test_non_vip_cannot_set_new_progress_seconds(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Секунды без VIP',
            'design' => [
                'name' => 'Секунды без VIP',
                'layerOrder' => ['progress_0'],
                'backgrounds' => [],
                'indicesLayers' => [],
                'progressBars' => [[
                    'id' => 'progress_0',
                    'enabled' => true,
                    'dataType' => 'seconds',
                    'color' => '#06b6d4',
                    'opacity' => 100,
                ]],
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertSame('steps', $stored->design['progressBars'][0]['dataType'] ?? null);
    }

    public function test_non_vip_keeps_grandfathered_progress_seconds(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $work = ConstructorWork::query()->create([
            'user_id' => $user->id,
            'name' => 'Секунды grandfather',
            'design' => [
                'name' => 'Секунды grandfather',
                'layerOrder' => ['progress_0'],
                'backgrounds' => [],
                'indicesLayers' => [],
                'progressBars' => [[
                    'id' => 'progress_0',
                    'enabled' => true,
                    'dataType' => 'seconds',
                    'color' => '#06b6d4',
                    'opacity' => 100,
                ]],
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);

        $update = $this->putJson('/api/constructor/works/'.$work->id, [
            'name' => 'Секунды grandfather',
            'design' => [
                'name' => 'Секунды grandfather',
                'layerOrder' => ['progress_0'],
                'backgrounds' => [],
                'indicesLayers' => [],
                'progressBars' => [[
                    'id' => 'progress_0',
                    'enabled' => true,
                    'dataType' => 'seconds',
                    'color' => '#22c55e',
                    'opacity' => 90,
                ]],
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $update->assertOk();

        $stored = ConstructorWork::query()->find($work->id);
        $this->assertSame('seconds', $stored->design['progressBars'][0]['dataType'] ?? null);
        $this->assertSame('#22c55e', $stored->design['progressBars'][0]['color'] ?? null);
    }

    public function test_non_vip_user_indices_layers_capped_at_three(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $layers = [];
        for ($i = 0; $i < 5; $i++) {
            $layers[] = [
                'id' => 'indices_'.$i,
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'customImageUrl' => '',
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Индексы без VIP',
            'design' => [
                'name' => 'Индексы без VIP',
                'layerOrder' => array_column($layers, 'id'),
                'backgrounds' => [],
                'indicesLayers' => $layers,
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(3, $stored->design['indicesLayers'] ?? []);
        $this->assertSame(['indices_0', 'indices_1', 'indices_2'], array_column($stored->design['indicesLayers'], 'id'));
    }

    public function test_vip_user_can_save_up_to_six_indices_layers(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $layers = [];
        for ($i = 0; $i < 6; $i++) {
            $layers[] = [
                'id' => 'indices_'.$i,
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'customImageUrl' => '',
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Индексы VIP',
            'design' => [
                'name' => 'Индексы VIP',
                'layerOrder' => array_column($layers, 'id'),
                'backgrounds' => [],
                'indicesLayers' => $layers,
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(6, $stored->design['indicesLayers'] ?? []);
    }

    public function test_non_vip_user_complications_capped_at_one(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $comps = [];
        for ($i = 0; $i < 3; $i++) {
            $comps[] = [
                'id' => 'complication_'.$i,
                'enabled' => true,
                'dataType' => 'WATCH_BATTERY',
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Усложнения без VIP',
            'design' => [
                'name' => 'Усложнения без VIP',
                'layerOrder' => array_column($comps, 'id'),
                'backgrounds' => [],
                'indicesLayers' => [],
                'complications' => $comps,
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(1, $stored->design['complications'] ?? []);
        $this->assertSame('complication_0', $stored->design['complications'][0]['id'] ?? null);
    }

    public function test_vip_user_can_save_up_to_six_complications(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $comps = [];
        for ($i = 0; $i < 6; $i++) {
            $comps[] = [
                'id' => 'complication_'.$i,
                'enabled' => true,
                'dataType' => 'WATCH_BATTERY',
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Усложнения VIP',
            'design' => [
                'name' => 'Усложнения VIP',
                'layerOrder' => array_column($comps, 'id'),
                'backgrounds' => [],
                'indicesLayers' => [],
                'complications' => $comps,
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(6, $stored->design['complications'] ?? []);
    }

    public function test_non_vip_user_text_widgets_capped_at_six(): void
    {
        $user = User::factory()->create(['is_vip' => false]);
        Sanctum::actingAs($user);

        $widgets = [
            ['id' => 'widget_0', 'type' => 'time', 'enabled' => true],
            ['id' => 'widget_date_0', 'type' => 'date', 'enabled' => true],
        ];
        for ($i = 0; $i < 8; $i++) {
            $widgets[] = [
                'id' => 'widget_text_'.$i,
                'type' => 'text',
                'enabled' => true,
                'textSource' => 'free',
                'textContent' => 'Text '.$i,
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Тексты без VIP',
            'design' => [
                'name' => 'Тексты без VIP',
                'layerOrder' => array_column(array_filter($widgets, fn ($w) => str_starts_with($w['id'], 'widget_text_')), 'id'),
                'backgrounds' => [],
                'indicesLayers' => [],
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => $widgets,
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $textWidgets = array_values(array_filter(
            $stored->design['widgets'] ?? [],
            fn ($w) => is_array($w) && ($w['type'] ?? '') === 'text'
        ));
        $this->assertCount(6, $textWidgets);
        $this->assertSame('widget_text_0', $textWidgets[0]['id'] ?? null);
        $this->assertSame('widget_text_5', $textWidgets[5]['id'] ?? null);
    }

    public function test_vip_user_can_save_up_to_ten_text_widgets(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $widgets = [
            ['id' => 'widget_0', 'type' => 'time', 'enabled' => true],
            ['id' => 'widget_date_0', 'type' => 'date', 'enabled' => true],
        ];
        for ($i = 0; $i < 10; $i++) {
            $widgets[] = [
                'id' => 'widget_text_'.$i,
                'type' => 'text',
                'enabled' => true,
                'textSource' => 'free',
                'textContent' => 'Text '.$i,
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Тексты VIP',
            'design' => [
                'name' => 'Тексты VIP',
                'layerOrder' => array_column(array_filter($widgets, fn ($w) => str_starts_with($w['id'], 'widget_text_')), 'id'),
                'backgrounds' => [],
                'indicesLayers' => [],
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => $widgets,
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $textWidgets = array_values(array_filter(
            $stored->design['widgets'] ?? [],
            fn ($w) => is_array($w) && ($w['type'] ?? '') === 'text'
        ));
        $this->assertCount(10, $textWidgets);
    }

    public function test_vip_user_can_save_up_to_four_hands_style_sets(): void
    {
        $user = User::factory()->create([
            'is_vip' => true,
            'vip_expires_at' => now()->addMonth(),
        ]);
        Sanctum::actingAs($user);

        $sets = [];
        for ($i = 0; $i < 5; $i++) {
            $sets[] = [
                'id' => 'handsset_'.$i,
                'handHours' => [['id' => 'hand_hour_0', 'enabled' => true, 'color' => '#ffffff']],
                'handMinutes' => [['id' => 'hand_minute_0', 'enabled' => true, 'color' => '#e0e0e0']],
                'handSeconds' => [['id' => 'hand_second_0', 'enabled' => true, 'color' => '#ef4444']],
                'handsSetPreset' => 'classic',
                'handsSecondMotion' => 'sweep',
            ];
        }

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'Наборы стрелок VIP',
            'design' => [
                'name' => 'Наборы стрелок VIP',
                'layerOrder' => ['hand_hour_0', 'hand_minute_0', 'hand_second_0'],
                'backgrounds' => [],
                'indicesLayers' => [],
                'handHours' => [['id' => 'hand_hour_0', 'enabled' => true, 'color' => '#ffffff']],
                'handMinutes' => [['id' => 'hand_minute_0', 'enabled' => true, 'color' => '#e0e0e0']],
                'handSeconds' => [['id' => 'hand_second_0', 'enabled' => true, 'color' => '#ef4444']],
                'handsStyleOptions' => $sets,
                'defaultHandsStyleId' => 'handsset_0',
                'widgets' => [],
            ],
        ]);
        $create->assertCreated();

        $stored = ConstructorWork::query()->find($create->json('item.id'));
        $this->assertCount(4, $stored->design['handsStyleOptions'] ?? []);
    }

    public function test_constructor_watchfaces_excluded_from_my_works(): void
    {
        $user = User::factory()->create();
        \App\Models\UserRole::create(['user_id' => $user->id, 'role' => 'developer']);
        Sanctum::actingAs($user);

        $regular = Watchface::create([
            'developer_id' => $user->id,
            'title' => 'Обычная работа',
            'slug' => 'regular-'.$user->id,
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
            'is_constructor_work' => false,
        ]);

        Watchface::create([
            'developer_id' => $user->id,
            'title' => 'Сборка конструктора',
            'slug' => 'ctor-my-works-'.$user->id,
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'draft',
            'is_constructor_work' => true,
        ]);

        $response = $this->getJson('/api/my/works');
        $response->assertOk();
        $ids = collect($response->json())->pluck('id')->all();
        $this->assertSame([$regular->id], $ids);
    }

    public function test_show_normalizes_null_string_fields_in_design(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $work = ConstructorWork::create([
            'user_id' => $user->id,
            'name' => 'Null strings',
            'design' => [
                'name' => 'Null strings',
                'layerOrder' => ['image_0', 'indices_0'],
                'backgrounds' => [[
                    'id' => 'image_0',
                    'enabled' => true,
                    'value' => '#1a1a2e',
                    'customImageUrl' => null,
                ]],
                'indicesLayers' => [[
                    'id' => 'indices_0',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'customImageUrl' => null,
                    'radius' => 84,
                ]],
                'handHours' => [],
                'handMinutes' => [],
                'widgets' => [],
            ],
        ]);

        $show = $this->getJson('/api/constructor/works/'.$work->id);
        $show->assertOk()
            ->assertJsonPath('item.design.backgrounds.0.customImageUrl', '')
            ->assertJsonPath('item.design.indicesLayers.0.customImageUrl', '');
    }

    public function test_save_generates_preview_url(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $design = [
            'name' => 'С превью',
            'layerOrder' => ['image_0', 'indices_0', 'hand_hour_0', 'hand_minute_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'customImageUrl' => '',
                'opacity' => 100,
            ]],
            'indicesLayers' => [[
                'id' => 'indices_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'radius' => 84,
                'customImageUrl' => '',
            ]],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'handMinutes' => [[
                'id' => 'hand_minute_0',
                'enabled' => true,
                'color' => '#e0e0e0',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'widgets' => [],
        ];

        $create = $this->postJson('/api/constructor/works', [
            'name' => 'С превью',
            'design' => $design,
        ]);
        $create->assertCreated();
        $preview = $create->json('item.preview_url');
        $this->assertNotEmpty($preview);
        $this->assertStringContainsString('/storage/uploads/ctor_preview_v7_', $preview);
    }
}
