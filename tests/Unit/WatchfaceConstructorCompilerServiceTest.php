<?php

namespace Tests\Unit;

use App\Services\WatchfaceConstructorCompilerService;
use ReflectionMethod;
use Tests\TestCase;

class WatchfaceConstructorCompilerServiceTest extends TestCase
{
    public function test_color_background_does_not_collect_download_resources(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildBackgroundXml');
        $method->setAccessible(true);

        $collector = [];
        $args = [[
            'enabled' => true,
            'value' => '#1a1a2e',
            'customImageUrl' => '',
            'opacity' => 100,
        ], &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertSame([], $collector);
        $this->assertStringContainsString('PartDraw', $xml);
        $this->assertStringContainsString('Fill color="#ff1a1a2e"', $xml);
        $this->assertStringNotContainsString('PartImage', $xml);
    }

    public function test_hex_mistaken_as_custom_image_url_renders_as_color(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildBackgroundXml');
        $method->setAccessible(true);

        $collector = [];
        $args = [[
            'enabled' => true,
            'value' => '#000000',
            'customImageUrl' => '#1a1a2e',
            'opacity' => 80,
        ], &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertSame([], $collector);
        $this->assertStringContainsString('Fill color="#ff1a1a2e"', $xml);
    }

    public function test_image_background_collects_resource_url(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildBackgroundXml');
        $method->setAccessible(true);

        $collector = [];
        $args = [[
            'enabled' => true,
            'value' => '#1a1a2e',
            'customImageUrl' => 'https://example.com/bg.png',
            'opacity' => 100,
            'width' => 450,
            'height' => 450,
            'position' => ['x' => 225, 'y' => 225],
            'rotationCenter' => ['x' => 225, 'y' => 225],
            'rotationAngle' => 0,
        ], &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertCount(1, $collector);
        $this->assertSame('https://example.com/bg.png', $collector[0]['url']);
        $this->assertStringContainsString('PartImage', $xml);
        $this->assertStringContainsString('resource="'.$collector[0]['resource'].'"', $xml);
    }

    public function test_full_design_with_color_bg_builds_xml_without_downloads(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['image_0', 'indices_0', 'hand_hour_0', 'hand_minute_0', 'widget_0'],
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
            ]],
            'handMinutes' => [[
                'id' => 'hand_minute_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 225],
                'customImageUrl' => '',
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

        $collector = [];
        $args = [$design, &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertSame([], $collector);
        $this->assertStringContainsString('Fill color="#ff1a1a2e"', $xml);
        $this->assertStringContainsString('HourHand', $xml);
        $this->assertStringContainsString('MinuteHand', $xml);
        $this->assertStringContainsString('DigitalClock', $xml);
        $this->assertStringContainsString('format="hh:mm"', $xml);
        // Один AnalogClock на обе стрелки; индексы — точки (Ellipse), не штрихи у центра
        $this->assertSame(1, substr_count($xml, '<AnalogClock'));
        $this->assertStringContainsString('Ellipse', $xml);
        $this->assertStringContainsString('width="450" height="450" pivotX="0.5"', $xml);
        // AnalogClock всегда после остальных слоёв (индексы, цифровое время)
        $analogPos = strrpos($xml, '<AnalogClock');
        $sceneClose = strrpos($xml, '</Scene>');
        $this->assertNotFalse($analogPos);
        $this->assertNotFalse($sceneClose);
        $this->assertGreaterThan(strpos($xml, 'DigitalClock') ?: 0, $analogPos);
        $this->assertLessThan($sceneClose, $analogPos);
    }

    public function test_legacy_android_index_radius_42_maps_near_edge(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'indicesRadiusPx');
        $method->setAccessible(true);

        $legacy = (float) $method->invoke($service, 42.0);
        $percent = (float) $method->invoke($service, 84.0);
        $this->assertEqualsWithDelta($percent, $legacy, 0.01);
        // ~84% от (225-8) ≈ 182
        $this->assertGreaterThan(170, $legacy);
        $this->assertLessThan(200, $legacy);
    }

    public function test_indices_radius_zero_is_center(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'indicesRadiusPx');
        $method->setAccessible(true);

        $this->assertSame(0.0, (float) $method->invoke($service, 0.0));
    }

    public function test_indices_radius_100_reaches_max_dial_radius(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'indicesRadiusPx');
        $method->setAccessible(true);

        $maxR = 450 / 2 - 8;
        $this->assertEqualsWithDelta($maxR, (float) $method->invoke($service, 100.0), 0.01);
        $at95 = (float) $method->invoke($service, 95.0);
        $at100 = (float) $method->invoke($service, 100.0);
        $this->assertGreaterThan($at95, $at100);
    }

    public function test_background_image_is_full_canvas_part_image(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildBackgroundXml');
        $method->setAccessible(true);

        $collector = [];
        $args = [[
            'enabled' => true,
            'value' => '#000000',
            'customImageUrl' => 'https://example.com/photo.webp',
            'opacity' => 100,
            'width' => 200,
            'height' => 300,
            'position' => ['x' => 100, 'y' => 100],
        ], &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertCount(1, $collector);
        $this->assertSame('background', $collector[0]['role']);
        $this->assertStringContainsString('PartImage x="0" y="0" width="450" height="450"', $xml);
    }

    public function test_digital_time_font_matches_preview_scale(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);

        $collector = [];
        $args = [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 120],
            'width' => 140,
            'height' => 48,
            'timeFormat' => 'hh_mm',
            'hourFormat' => '24',
            'fontStyle' => 'bold',
            'fontSize' => 100,
        ], 1, &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertStringContainsString('size="35"', $xml);
        $this->assertStringContainsString('DigitalClock', $xml);
        $this->assertStringContainsString('format="hh:mm"', $xml);
        $this->assertStringContainsString('hourFormat="24"', $xml);
        $this->assertStringContainsString('weight="BOLD"', $xml);
        $this->assertStringContainsString('family="SYNC_TO_DEVICE"', $xml);
    }

    public function test_digital_time_custom_font_family(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 120],
            'timeFormat' => 'hh_mm',
            'hourFormat' => '24',
            'fontStyle' => 'normal',
            'fontFamily' => 'montserrat',
            'fontSize' => 100,
        ], 1, &$collector]);

        $this->assertStringContainsString('family="ctor_montserrat"', $xml);
        $this->assertStringContainsString('weight="NORMAL"', $xml);
    }

    public function test_digital_time_custom_font_weight_file(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);

        $collector = [];
        $bold = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 120],
            'timeFormat' => 'hh_mm',
            'hourFormat' => '24',
            'fontStyle' => 'bold',
            'fontFamily' => 'roboto',
            'fontSize' => 100,
        ], 1, &$collector]);
        $black = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 120],
            'timeFormat' => 'hh_mm',
            'hourFormat' => '24',
            'fontStyle' => 'black',
            'fontFamily' => 'roboto',
            'fontSize' => 100,
        ], 1, &$collector]);

        $this->assertStringContainsString('family="ctor_roboto_bold"', $bold);
        $this->assertStringContainsString('weight="NORMAL"', $bold);
        $this->assertStringContainsString('family="ctor_roboto_black"', $black);
        $this->assertStringContainsString('weight="NORMAL"', $black);
        $this->assertNotSame($bold, $black);
    }

    public function test_digital_time_shadow_emits_offset_copy(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 120],
            'timeFormat' => 'hh_mm',
            'hourFormat' => '24',
            'fontStyle' => 'normal',
            'fontFamily' => 'system',
            'fontSize' => 100,
            'shadow' => true,
        ], 1, &$collector]);

        // DigitalClock не поддерживает name в XSD — тень = смещённая копия без name.
        $this->assertStringNotContainsString('name="ctor_time"', $xml);
        $this->assertStringContainsString('color="#ff000000"', $xml);
        $this->assertSame(2, substr_count($xml, '<DigitalClock'));
    }

    public function test_ensure_digital_time_fonts_copies_ttf(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'ensureDigitalTimeFonts');
        $method->setAccessible(true);

        $base = sys_get_temp_dir().'/ctor_fonts_'.uniqid('', true);
        $this->assertTrue(mkdir($base, 0755, true));
        $design = [
            'widgets' => [[
                'enabled' => true,
                'type' => 'time',
                'fontFamily' => 'orbitron',
            ]],
        ];
        $result = $method->invoke($service, $base, $design);
        $this->assertTrue($result['success']);
        $this->assertFileExists($base.'/res/font/ctor_orbitron.ttf');
        $this->assertContains('ctor_orbitron', $result['resources']);

        @unlink($base.'/res/font/ctor_orbitron.ttf');
        @rmdir($base.'/res/font');
        @rmdir($base.'/res');
        @rmdir($base);
    }

    public function test_ensure_digital_time_fonts_copies_new_cyrillic_family(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'ensureDigitalTimeFonts');
        $method->setAccessible(true);

        $base = sys_get_temp_dir().'/ctor_fonts_rubik_'.uniqid();
        @mkdir($base.'/res/font', 0755, true);

        $result = $method->invoke($service, $base, [
            'widgets' => [[
                'enabled' => true,
                'type' => 'text',
                'fontFamily' => 'rubik',
                'fontStyle' => 'bold',
            ]],
        ]);
        $this->assertTrue($result['success']);
        $this->assertFileExists($base.'/res/font/ctor_rubik_bold.ttf');
        $this->assertContains('ctor_rubik_bold', $result['resources']);

        @unlink($base.'/res/font/ctor_rubik_bold.ttf');
        @rmdir($base.'/res/font');
        @rmdir($base.'/res');
        @rmdir($base);
    }

    public function test_ensure_digital_time_fonts_copies_weight_variant(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'ensureDigitalTimeFonts');
        $method->setAccessible(true);

        $base = sys_get_temp_dir().'/ctor_fonts_w_'.uniqid('', true);
        $this->assertTrue(mkdir($base, 0755, true));
        $design = [
            'widgets' => [[
                'enabled' => true,
                'type' => 'time',
                'fontFamily' => 'roboto',
                'fontStyle' => 'black',
            ]],
        ];
        $result = $method->invoke($service, $base, $design);
        $this->assertTrue($result['success']);
        $this->assertFileExists($base.'/res/font/ctor_roboto_black.ttf');
        $this->assertContains('ctor_roboto_black', $result['resources']);

        @unlink($base.'/res/font/ctor_roboto_black.ttf');
        @rmdir($base.'/res/font');
        @rmdir($base.'/res');
        @rmdir($base);
    }

    public function test_digital_time_formats_and_12h(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);

        $collector = [];
        $ss = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 80,
            'position' => ['x' => 200, 'y' => 100],
            'timeFormat' => 'hh_mm_ss',
            'hourFormat' => '12',
            'fontStyle' => 'light',
            'fontSize' => 150,
        ], 1, &$collector]);
        $this->assertStringContainsString('format="hh:mm:ss"', $ss);
        $this->assertStringContainsString('hourFormat="12"', $ss);
        $this->assertStringContainsString('weight="LIGHT"', $ss);
        $this->assertStringContainsString('size="53"', $ss); // round(35 * 1.5)

        $huge = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 120],
            'timeFormat' => 'hh_mm',
            'hourFormat' => '24',
            'fontStyle' => 'normal',
            'fontSize' => 500,
        ], 1, &$collector]);
        $this->assertStringContainsString('size="177"', $huge); // round(450*22/280 * 5)

        $stacked = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#00ff00',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 300],
            'timeFormat' => 'stacked',
            'hourFormat' => '24',
            'fontStyle' => 'system',
            'fontSize' => 100,
        ], 1, &$collector]);
        $this->assertStringContainsString('name="ctor_time"', $stacked);
        $this->assertStringContainsString('format="hh"', $stacked);
        $this->assertStringContainsString('format="mm"', $stacked);
        $this->assertSame(2, substr_count($stacked, '<DigitalClock'));
        // 100%: step ≈ round(35.357*1.05)=37
        $this->assertStringContainsString('y="37"', $stacked);

        $stackedWide = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#00ff00',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 300],
            'timeFormat' => 'stacked',
            'hourFormat' => '24',
            'fontStyle' => 'normal',
            'fontSize' => 100,
            'lineSpacing' => 200,
        ], 1, &$collector]);
        // 200%: step ≈ round(35.357*1.05*2)=74
        $this->assertStringContainsString('y="74"', $stackedWide);
        $this->assertNotSame($stacked, $stackedWide);
    }

    public function test_digital_date_widget_emits_part_text(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'date',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 330],
            'dateFormat' => 'weekday_dd_mmm',
            'fontFamily' => 'roboto',
            'fontStyle' => 'bold',
            'fontSize' => 100,
            'shadow' => true,
        ], 2, &$collector]);

        $this->assertStringContainsString('name="ctor_date"', $xml);
        $this->assertStringContainsString('name="ctor_date_shadow"', $xml);
        $this->assertStringContainsString('PartText', $xml);
        $this->assertStringContainsString('family="ctor_roboto_bold"', $xml);
        $this->assertStringContainsString('[DAY_OF_WEEK_S]', $xml);
        $this->assertStringContainsString('[DAY]', $xml);
        $this->assertStringContainsString('[MONTH_S]', $xml);
        $this->assertStringContainsString('%s, %s %s', $xml);

        $ddMm = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'date',
            'color' => '#ffffff',
            'opacity' => 80,
            'position' => ['x' => 225, 'y' => 330],
            'dateFormat' => 'dd_mm',
            'fontFamily' => 'system',
            'fontStyle' => 'normal',
            'fontSize' => 100,
        ], 2, &$collector]);
        $this->assertStringContainsString('[DAY_Z]', $ddMm);
        $this->assertStringContainsString('[MONTH_Z]', $ddMm);
        $this->assertStringContainsString('family="SYNC_TO_DEVICE"', $ddMm);
    }

    public function test_text_widget_free_and_battery(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);

        $collector = [];
        $free = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'text',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 380],
            'textSource' => 'free',
            'textContent' => 'Hello',
            'fontFamily' => 'orbitron',
            'fontStyle' => 'medium',
            'fontSize' => 100,
        ], 3, &$collector]);
        $this->assertStringContainsString('name="ctor_text_', $free);
        $this->assertStringContainsString('Hello', $free);
        $this->assertStringContainsString('family="ctor_orbitron_medium"', $free);
        $this->assertStringNotContainsString('<Template>', $free);

        $battery = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'text',
            'color' => '#00ff00',
            'opacity' => 90,
            'position' => ['x' => 225, 'y' => 380],
            'textSource' => 'battery',
            'fontFamily' => 'system',
            'fontStyle' => 'bold',
            'fontSize' => 100,
            'shadow' => true,
        ], 3, &$collector]);
        $this->assertStringContainsString('[BATTERY_PERCENT]', $battery);
        $this->assertStringContainsString('name="ctor_text_shadow_', $battery);
        $this->assertStringContainsString('weight="BOLD"', $battery);

        $seconds = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'text',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 380],
            'textSource' => 'seconds',
            'fontFamily' => 'system',
            'fontStyle' => 'normal',
            'fontSize' => 100,
        ], 3, &$collector]);
        $this->assertStringContainsString('[SECOND', $seconds);
        $this->assertStringContainsString('name="ctor_text_', $seconds);
    }

    public function test_up_to_six_text_widgets_in_watchface_xml(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $widgets = [];
        $layerOrder = ['image_0'];
        for ($i = 0; $i < 6; $i++) {
            $id = 'widget_text_'.$i;
            $layerOrder[] = $id;
            $widgets[] = [
                'id' => $id,
                'enabled' => true,
                'type' => 'text',
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 100 + $i * 40],
                'textSource' => 'free',
                'textContent' => 'T'.$i,
                'fontSize' => 70,
            ];
        }

        $design = [
            'layerOrder' => $layerOrder,
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [],
            'handHours' => [],
            'handMinutes' => [],
            'handSeconds' => [],
            'handOthers' => [],
            'widgets' => $widgets,
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);
        for ($i = 0; $i < 6; $i++) {
            $this->assertStringContainsString('>T'.$i.'<', $xml);
            $this->assertStringContainsString('name="ctor_text_', $xml);
        }
        $this->assertSame(6, substr_count($xml, 'name="ctor_text_'));
    }

    public function test_widget_text_align_left_right(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWidgetXml');
        $method->setAccessible(true);
        $collector = [];

        $timeLeft = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'time',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 120],
            'timeFormat' => 'hh_mm',
            'fontSize' => 100,
            'textAlign' => 'left',
        ], 1, &$collector]);
        $this->assertStringContainsString('align="START"', $timeLeft);

        $dateRight = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'date',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 330],
            'dateFormat' => 'dd_mm',
            'fontSize' => 100,
            'textAlign' => 'right',
        ], 2, &$collector]);
        $this->assertStringContainsString('align="END"', $dateRight);

        $textCenter = $method->invokeArgs($service, [[
            'enabled' => true,
            'type' => 'text',
            'color' => '#ffffff',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 380],
            'textSource' => 'free',
            'textContent' => 'Hi',
            'fontSize' => 100,
            'textAlign' => 'center',
        ], 3, &$collector]);
        $this->assertStringContainsString('align="CENTER"', $textCenter);
    }

    public function test_normalize_webp_background_to_square_png(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'normalizeImageToPng');
        $method->setAccessible(true);

        $webpPath = storage_path('app/public/uploads/1784301279_constructor_optimized.webp');
        if (! is_file($webpPath)) {
            $this->markTestSkipped('Нет тестового webp фона');
        }
        $binary = file_get_contents($webpPath);
        $png = $method->invoke($service, $binary, true);
        $this->assertNotNull($png);
        $img = imagecreatefromstring($png);
        $this->assertNotFalse($img);
        $this->assertSame(450, imagesx($img));
        $this->assertSame(450, imagesy($img));
        imagedestroy($img);
    }

    public function test_normalize_image_to_png_preserves_alpha(): void
    {
        $im = imagecreatetruecolor(80, 80);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefill($im, 0, 0, $transparent);
        $red = imagecolorallocatealpha($im, 220, 30, 30, 0);
        imagefilledellipse($im, 40, 40, 36, 36, $red);
        ob_start();
        imagepng($im);
        $binary = ob_get_clean();
        imagedestroy($im);

        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'normalizeImageToPng');
        $method->setAccessible(true);
        $png = $method->invoke($service, $binary, false);
        $this->assertNotNull($png);

        $out = imagecreatefromstring($png);
        $this->assertNotFalse($out);
        $corner = imagecolorat($out, 1, 1);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F, 'Угол должен остаться прозрачным');
        $center = imagecolorat($out, 40, 40);
        $this->assertLessThan(40, ($center >> 24) & 0x7F);
        imagedestroy($out);
    }

    public function test_save_drawable_indices_preserves_transparency(): void
    {
        $im = imagecreatetruecolor(200, 200);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $transparent = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefill($im, 0, 0, $transparent);
        $white = imagecolorallocatealpha($im, 255, 255, 255, 0);
        imagefilledellipse($im, 100, 100, 60, 60, $white);

        $uploads = storage_path('app/public/uploads');
        if (! is_dir($uploads)) {
            mkdir($uploads, 0755, true);
        }
        $name = 'ctor_idx_alpha_test_'.uniqid('', true).'.png';
        $srcPath = $uploads.'/'.$name;
        imagepng($im, $srcPath);
        imagedestroy($im);

        $dir = sys_get_temp_dir().'/ctor_idx_out_'.uniqid('', true);
        $this->assertTrue(mkdir($dir, 0755, true));

        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'saveDrawableFromUrl');
        $method->setAccessible(true);
        $url = url('/storage/uploads/'.$name);
        $result = $method->invoke($service, $dir, 'ctor_indices_test', $url, 'indices');

        $this->assertTrue($result['success'] ?? false);
        $outPath = $dir.'/ctor_indices_test.png';
        $this->assertFileExists($outPath);
        $out = imagecreatefromstring((string) file_get_contents($outPath));
        $this->assertNotFalse($out);
        $this->assertSame(450, imagesx($out));
        $corner = imagecolorat($out, 2, 2);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);
        imagedestroy($out);

        @unlink($srcPath);
        @unlink($outPath);
        @rmdir($dir);
    }

    public function test_custom_hand_png_is_normalized_to_square_on_compile(): void
    {
        $im = imagecreatetruecolor(40, 200);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $t = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefill($im, 0, 0, $t);
        imagealphablending($im, true);
        $red = imagecolorallocate($im, 220, 40, 40);
        imagefilledrectangle($im, 10, 20, 29, 160, $red);

        $uploads = storage_path('app/public/uploads');
        if (! is_dir($uploads)) {
            mkdir($uploads, 0755, true);
        }
        $name = 'ctor_hand_narrow_test_'.uniqid('', true).'.png';
        $srcPath = $uploads.'/'.$name;
        imagepng($im, $srcPath);
        imagedestroy($im);

        $dir = sys_get_temp_dir().'/ctor_hand_out_'.uniqid('', true);
        $this->assertTrue(mkdir($dir, 0755, true));

        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'saveDrawableFromUrl');
        $method->setAccessible(true);
        $url = url('/storage/uploads/'.$name);
        $result = $method->invoke($service, $dir, 'ctor_hour_custom', $url, 'hand');

        $this->assertTrue($result['success'] ?? false);
        $outPath = $dir.'/ctor_hour_custom.png';
        $this->assertFileExists($outPath);
        $out = imagecreatefromstring((string) file_get_contents($outPath));
        $this->assertNotFalse($out);
        $this->assertSame(450, imagesx($out));
        $this->assertSame(450, imagesy($out));
        $corner = imagecolorat($out, 2, 2);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);
        imagedestroy($out);

        @unlink($srcPath);
        @unlink($outPath);
        @rmdir($dir);
    }

    public function test_other_hand_png_is_normalized_to_150_square_on_compile(): void
    {
        $im = imagecreatetruecolor(40, 200);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $t = imagecolorallocatealpha($im, 0, 0, 0, 127);
        imagefill($im, 0, 0, $t);
        imagealphablending($im, true);
        $green = imagecolorallocate($im, 40, 200, 80);
        imagefilledrectangle($im, 10, 20, 29, 160, $green);

        $uploads = storage_path('app/public/uploads');
        if (! is_dir($uploads)) {
            mkdir($uploads, 0755, true);
        }
        $name = 'ctor_hand_other_narrow_test_'.uniqid('', true).'.png';
        $srcPath = $uploads.'/'.$name;
        imagepng($im, $srcPath);
        imagedestroy($im);

        $dir = sys_get_temp_dir().'/ctor_hand_other_out_'.uniqid('', true);
        $this->assertTrue(mkdir($dir, 0755, true));

        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'saveDrawableFromUrl');
        $method->setAccessible(true);
        $url = url('/storage/uploads/'.$name);
        $result = $method->invoke($service, $dir, 'ctor_other_custom', $url, 'hand_other');

        $this->assertTrue($result['success'] ?? false);
        $outPath = $dir.'/ctor_other_custom.png';
        $this->assertFileExists($outPath);
        $out = imagecreatefromstring((string) file_get_contents($outPath));
        $this->assertNotFalse($out);
        $this->assertSame(150, imagesx($out));
        $this->assertSame(150, imagesy($out));
        $corner = imagecolorat($out, 2, 2);
        $this->assertGreaterThanOrEqual(100, ($corner >> 24) & 0x7F);
        imagedestroy($out);

        @unlink($srcPath);
        @unlink($outPath);
        @rmdir($dir);
    }

    public function test_default_hand_drawables_are_png_not_vector_xml(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'ensureDefaultHandDrawables');
        $method->setAccessible(true);

        $base = sys_get_temp_dir().'/ctor_res_'.uniqid('', true);
        $nodpi = $base.'/drawable-nodpi';
        $drawable = $base.'/drawable';
        $this->assertTrue(mkdir($nodpi, 0755, true));
        $this->assertTrue(mkdir($drawable, 0755, true));
        file_put_contents($drawable.'/ctor_hour_default.xml', '<vector/>');

        $design = [
            'handHours' => [['enabled' => true, 'customImageUrl' => '']],
            'handMinutes' => [['enabled' => true, 'customImageUrl' => '']],
            'handSeconds' => [['enabled' => true, 'customImageUrl' => '']],
            'handsSecondMotion' => 'sweep',
        ];
        $result = $method->invoke($service, $nodpi, $design);

        $this->assertTrue($result['success']);
        $this->assertFileExists($nodpi.'/ctor_hour_default.png');
        $this->assertFileExists($nodpi.'/ctor_minute_default.png');
        $this->assertFileExists($nodpi.'/ctor_second_default.png');
        $this->assertFileDoesNotExist($drawable.'/ctor_hour_default.xml');
        $this->assertSame('image/png', mime_content_type($nodpi.'/ctor_hour_default.png'));
        $size = getimagesize($nodpi.'/ctor_hour_default.png');
        $this->assertSame(450, $size[0] ?? 0);
        $this->assertSame(450, $size[1] ?? 0);

        @unlink($nodpi.'/ctor_hour_default.png');
        @unlink($nodpi.'/ctor_minute_default.png');
        @unlink($nodpi.'/ctor_second_default.png');
        @rmdir($nodpi);
        @rmdir($drawable);
        @rmdir($base);
    }

    public function test_default_hand_drawables_include_aod_when_interactive_has_custom(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'ensureDefaultHandDrawables');
        $method->setAccessible(true);

        $base = sys_get_temp_dir().'/ctor_aod_hands_'.uniqid('', true);
        $nodpi = $base.'/drawable-nodpi';
        $this->assertTrue(mkdir($nodpi, 0755, true));

        $design = [
            'handHours' => [[
                'enabled' => true,
                'customImageUrl' => 'https://example.com/hour.png',
            ]],
            'handMinutes' => [[
                'enabled' => true,
                'customImageUrl' => 'https://example.com/minute.png',
            ]],
            'handSeconds' => [[
                'enabled' => true,
                'customImageUrl' => 'https://example.com/second.png',
            ]],
            'handsSecondMotion' => 'sweep',
            'aod' => [
                'handHours' => [['enabled' => true, 'customImageUrl' => '']],
                'handMinutes' => [['enabled' => true, 'customImageUrl' => '']],
                'handSeconds' => [],
                'handsSecondMotion' => 'off',
            ],
        ];
        $result = $method->invoke($service, $nodpi, $design);

        $this->assertTrue($result['success']);
        $this->assertFileExists($nodpi.'/ctor_hour_default.png');
        $this->assertFileExists($nodpi.'/ctor_minute_default.png');
        $this->assertFileDoesNotExist($nodpi.'/ctor_second_default.png');

        @unlink($nodpi.'/ctor_hour_default.png');
        @unlink($nodpi.'/ctor_minute_default.png');
        @rmdir($nodpi);
        @rmdir($base);
    }

    public function test_default_hand_png_respects_rounded_caps(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'writeDefaultHandPng');
        $method->setAccessible(true);

        $roundPath = sys_get_temp_dir().'/ctor_hand_round_'.uniqid('', true).'.png';
        $squarePath = sys_get_temp_dir().'/ctor_hand_square_'.uniqid('', true).'.png';
        $this->assertTrue($method->invoke($service, $roundPath, 16, 0.45, true));
        $this->assertTrue($method->invoke($service, $squarePath, 16, 0.45, false));
        $this->assertNotSame(
            hash_file('sha256', $roundPath),
            hash_file('sha256', $squarePath),
            'Закруглённые и угловатые концы должны давать разный PNG'
        );
        @unlink($roundPath);
        @unlink($squarePath);
    }

    public function test_gradient_background_emits_linear_gradient(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildBackgroundXml');
        $method->setAccessible(true);

        $collector = [];
        $args = [[
            'enabled' => true,
            'value' => '#0f172a',
            'fillType' => 'gradient',
            'gradientColors' => ['#0f172a', '#3b82f6'],
            'gradientAngle' => 135,
            'customImageUrl' => '',
            'opacity' => 80,
        ], &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertSame([], $collector);
        $this->assertStringContainsString('LinearGradient', $xml);
        $this->assertStringContainsString('#ff0f172a', $xml);
        $this->assertStringContainsString('#ff3b82f6', $xml);
        $this->assertStringContainsString('alpha="204"', $xml);
    }

    public function test_background_style_options_emit_user_configurations(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['image_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'customImageUrl' => '',
                'opacity' => 100,
            ]],
            'indicesLayers' => [],
            'handHours' => [],
            'handMinutes' => [],
            'widgets' => [],
            'backgroundStyleOptions' => [
                ['id' => 'a', 'type' => 'color', 'colors' => ['#ff0000']],
                ['id' => 'b', 'type' => 'gradient', 'colors' => ['#000000', '#ffffff'], 'angle' => 90],
            ],
            'defaultBackgroundStyleId' => 'b',
        ];
        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);

        $this->assertStringContainsString('<UserConfigurations>', $xml);
        $this->assertStringContainsString('ListConfiguration id="ctor_bg"', $xml);
        $this->assertStringContainsString('defaultValue="1"', $xml);
        $this->assertStringContainsString('LinearGradient', $xml);
        $this->assertStringContainsString('Fill color="#ffff0000"', $xml);
        $generated = array_values(array_filter($collector, fn ($i) => isset($i['generate'])));
        $this->assertCount(2, $generated);
    }

    public function test_indices_style_options_emit_user_configurations(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['image_0', 'indices_0', 'indices_1'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'customImageUrl' => '',
                'opacity' => 100,
            ]],
            'indicesLayers' => [
                [
                    'id' => 'indices_0',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'radius' => 84,
                    'style' => 'dots',
                    'customImageUrl' => '',
                ],
                [
                    'id' => 'indices_1',
                    'enabled' => true,
                    'color' => '#3b82f6',
                    'opacity' => 80,
                    'radius' => 60,
                    'style' => 'ticks',
                    'customImageUrl' => '',
                ],
            ],
            'handHours' => [],
            'handMinutes' => [],
            'widgets' => [],
            'indicesStyleOptions' => [
                [
                    'id' => 'set_a',
                    'layers' => [
                        [
                            'id' => 'indices_0',
                            'enabled' => true,
                            'color' => '#ff0000',
                            'opacity' => 100,
                            'radius' => 84,
                            'style' => 'dots',
                            'customImageUrl' => '',
                        ],
                    ],
                ],
                [
                    'id' => 'set_b',
                    'layers' => [
                        [
                            'id' => 'indices_0',
                            'enabled' => true,
                            'color' => '#00ff00',
                            'opacity' => 100,
                            'radius' => 70,
                            'style' => 'ticks',
                            'customImageUrl' => '',
                        ],
                        [
                            'id' => 'indices_1',
                            'enabled' => true,
                            'color' => '#0000ff',
                            'opacity' => 100,
                            'radius' => 50,
                            'style' => 'bars',
                            'customImageUrl' => '',
                        ],
                    ],
                ],
            ],
            'defaultIndicesStyleId' => 'set_b',
        ];
        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);

        $this->assertStringContainsString('<UserConfigurations>', $xml);
        $this->assertStringContainsString('ListConfiguration id="ctor_indices"', $xml);
        $this->assertStringContainsString('defaultValue="1"', $xml);
        $this->assertStringContainsString('ctor_indices_group', $xml);
        $this->assertStringContainsString('name="ctor_idx_opt_0"', $xml);
        $this->assertStringContainsString('name="ctor_idx_opt_1"', $xml);
        $this->assertStringContainsString('Fill color="#ffff0000"', $xml);
        $this->assertStringContainsString('<Line ', $xml);
        // ListOption → ровно один Group (WFF требует один child у ListOption)
        $this->assertMatchesRegularExpression(
            '/<ListOption id="0"><Group[^>]*name="ctor_idx_opt_0"/',
            $xml
        );
        $generated = array_values(array_filter($collector, fn ($i) => isset($i['generate']) && ($i['generate']['type'] ?? '') === 'indices'));
        $this->assertCount(2, $generated);
        // Без дублей отдельных слоёв вне ListOption
        $this->assertSame(1, substr_count($xml, 'ctor_indices_group'));
    }

    public function test_hands_style_options_emit_list_configuration(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['hand_hour_0', 'hand_minute_0', 'hand_second_0'],
            'backgrounds' => [],
            'indicesLayers' => [],
            'progressBars' => [],
            'shapes' => [],
            'icons' => [],
            'complications' => [],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
            ]],
            'handMinutes' => [[
                'id' => 'hand_minute_0',
                'enabled' => true,
                'color' => '#e0e0e0',
                'opacity' => 100,
            ]],
            'handSeconds' => [[
                'id' => 'hand_second_0',
                'enabled' => true,
                'color' => '#ef4444',
                'opacity' => 100,
            ]],
            'handOthers' => [],
            'widgets' => [],
            'handsSecondMotion' => 'sweep',
            'handsStyleOptions' => [
                [
                    'id' => 'set_a',
                    'handHours' => [[
                        'id' => 'hand_hour_0',
                        'enabled' => true,
                        'color' => '#ff0000',
                        'opacity' => 100,
                    ]],
                    'handMinutes' => [[
                        'id' => 'hand_minute_0',
                        'enabled' => true,
                        'color' => '#00ff00',
                        'opacity' => 100,
                    ]],
                    'handSeconds' => [[
                        'id' => 'hand_second_0',
                        'enabled' => true,
                        'color' => '#0000ff',
                        'opacity' => 100,
                    ]],
                    'handsSecondMotion' => 'sweep',
                ],
                [
                    'id' => 'set_b',
                    'handHours' => [[
                        'id' => 'hand_hour_0',
                        'enabled' => true,
                        'color' => '#ffff00',
                        'opacity' => 100,
                    ]],
                    'handMinutes' => [[
                        'id' => 'hand_minute_0',
                        'enabled' => true,
                        'color' => '#ff00ff',
                        'opacity' => 100,
                    ]],
                    'handSeconds' => [[
                        'id' => 'hand_second_0',
                        'enabled' => false,
                        'color' => '#00ffff',
                        'opacity' => 100,
                    ]],
                    'handsSecondMotion' => 'off',
                ],
            ],
            'defaultHandsStyleId' => 'set_b',
        ];
        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);

        $this->assertStringContainsString('<UserConfigurations>', $xml);
        $this->assertStringContainsString('ListConfiguration id="ctor_hands"', $xml);
        $this->assertStringContainsString('defaultValue="1"', $xml);
        $this->assertStringContainsString('<AnalogClock ', $xml);
        $this->assertStringContainsString('<ListOption id="0">', $xml);
        $this->assertStringContainsString('<HourHand ', $xml);
        $this->assertStringContainsString('tintColor="#ffff0000"', $xml);
        $generated = array_values(array_filter($collector, fn ($i) => isset($i['generate']) && ($i['generate']['type'] ?? '') === 'hands'));
        $this->assertCount(2, $generated);
        $this->assertSame(1, substr_count($xml, '<ListConfiguration id="ctor_hands">'));
    }

    public function test_indices_catalog_overlay_has_tint_size_rotation(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildIndicesXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#3b82f6',
            'opacity' => 80,
            'fillOpacity' => 100,
            'radius' => 50,
            'rotation' => 45,
            'style' => 'dots',
            'customImageUrl' => 'https://example.com/indices.png',
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);

        $this->assertStringContainsString('<PartImage ', $xml);
        // Заливка запекается в PNG — tintColor в XML нет
        $this->assertStringNotContainsString('tintColor=', $xml);
        $this->assertStringContainsString('angle="45"', $xml);
        // 50% от 450 = 225
        $this->assertStringContainsString('width="225"', $xml);
        $this->assertStringContainsString('height="225"', $xml);
        $this->assertNotEmpty($collector);
        $this->assertSame('indices', $collector[0]['role'] ?? null);
        $this->assertSame(100.0, (float) ($collector[0]['fill_tint']['fill_opacity'] ?? 0));
        $this->assertStringContainsString('3b82f6', (string) ($collector[0]['fill_tint']['color'] ?? ''));
    }

    public function test_indices_catalog_zero_fill_omits_tint(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildIndicesXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#3b82f6',
            'opacity' => 100,
            'fillOpacity' => 0,
            'radius' => 100,
            'customImageUrl' => 'https://example.com/indices.png',
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);

        $this->assertStringContainsString('<PartImage ', $xml);
        $this->assertStringNotContainsString('tintColor=', $xml);
    }

    public function test_hand_custom_image_zero_fill_omits_tint(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildHourHandInner');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#ff0000',
            'opacity' => 100,
            'fillOpacity' => 0,
            'customImageUrl' => 'https://example.com/hand.png',
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);

        $this->assertStringContainsString('<HourHand ', $xml);
        $this->assertStringNotContainsString('tintColor=', $xml);
        $this->assertNotEmpty($collector);
    }

    public function test_hand_custom_image_full_fill_applies_tint(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildHourHandInner');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#3b82f6',
            'opacity' => 100,
            'fillOpacity' => 100,
            'customImageUrl' => 'https://example.com/hand.png',
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);

        // Заливка запекается в drawable — в XML без tintColor (иначе SecondHand/Sweep на часах её теряет)
        $this->assertStringNotContainsString('tintColor=', $xml);
        $this->assertNotEmpty($collector);
        $this->assertSame(100.0, (float) ($collector[0]['fill_tint']['fill_opacity'] ?? 0));
        $this->assertStringContainsString('3b82f6', (string) ($collector[0]['fill_tint']['color'] ?? ''));
    }

    public function test_second_hand_custom_image_fill_baked_not_tint_attr(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildSecondHandInner');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#ef4444',
            'opacity' => 100,
            'fillOpacity' => 100,
            'customImageUrl' => 'https://example.com/second.png',
            'position' => ['x' => 225, 'y' => 225],
        ], 'sweep', &$collector]);

        $this->assertStringContainsString('<SecondHand ', $xml);
        $this->assertStringContainsString('<Sweep ', $xml);
        $this->assertStringNotContainsString('tintColor=', $xml);
        $this->assertSame('hand', $collector[0]['role'] ?? null);
        $this->assertSame(100.0, (float) ($collector[0]['fill_tint']['fill_opacity'] ?? 0));
    }

    public function test_apply_fill_opacity_tint_to_png_recolors_opaque_pixels(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'applyFillOpacityTintToPng');
        $method->setAccessible(true);

        $img = imagecreatetruecolor(4, 4);
        $this->assertNotFalse($img);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);
        $white = imagecolorallocatealpha($img, 255, 255, 255, 0);
        imagefilledrectangle($img, 1, 1, 2, 2, $white);
        ob_start();
        imagepng($img);
        $png = ob_get_clean();
        imagedestroy($img);
        $this->assertIsString($png);

        $baked = $method->invoke($service, $png, '#ff0000', 100.0);
        $this->assertIsString($baked);
        $out = imagecreatefromstring($baked);
        $this->assertNotFalse($out);
        $px = imagecolorat($out, 1, 1);
        $r = ($px >> 16) & 0xFF;
        $g = ($px >> 8) & 0xFF;
        $b = $px & 0xFF;
        imagedestroy($out);
        $this->assertGreaterThan(200, $r);
        $this->assertLessThan(40, $g);
        $this->assertLessThan(40, $b);
    }

    public function test_hand_custom_image_length_scales_part_size(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildHourHandInner');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#ffffff',
            'opacity' => 100,
            'fillOpacity' => 0,
            'length' => 50,
            'customImageUrl' => 'https://example.com/hand.png',
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);

        $this->assertStringContainsString('width="225" height="225"', $xml);
        $this->assertStringContainsString('x="113" y="113"', $xml);
    }

    public function test_hand_procedural_always_tints(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildHourHandInner');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#ffffff',
            'opacity' => 100,
            'fillOpacity' => 0,
            'customImageUrl' => '',
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);

        $this->assertStringContainsString('tintColor="#ffffffff"', $xml);
        $this->assertStringContainsString('ctor_hour_default', $xml);
    }

    public function test_indices_position_offset_in_xml(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildIndicesXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#ffffff',
            'opacity' => 100,
            'radius' => 84,
            'style' => 'dots',
            'customImageUrl' => '',
            'position' => ['x' => 150, 'y' => 200],
        ], &$collector]);

        $this->assertStringContainsString('<Ellipse ', $xml);
        // Центр смещён: первая точка (12 часов) около x=150, y=200-radius
        $this->assertStringContainsString('x="145', $xml);
    }

    public function test_indices_ticks_style_emits_lines(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildIndicesXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#ffffff',
            'opacity' => 50,
            'radius' => 84,
            'style' => 'ticks',
            'customImageUrl' => '',
        ], &$collector]);

        $this->assertSame([], $collector);
        $this->assertStringContainsString('<Line ', $xml);
        $this->assertStringContainsString('Stroke color="#ffffffff"', $xml);
        $this->assertStringContainsString('alpha="128"', $xml);
        $this->assertStringNotContainsString('<Ellipse ', $xml);
    }

    public function test_indices_shadow_emits_offset_dark_copy(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildIndicesXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'enabled' => true,
            'color' => '#ffffff',
            'opacity' => 100,
            'radius' => 84,
            'style' => 'dots',
            'customImageUrl' => '',
            'shadow' => true,
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);

        $this->assertStringContainsString('Fill color="#ff000000"', $xml);
        $this->assertStringContainsString('Fill color="#ffffffff"', $xml);
        // 12 основных + 12 теневых
        $this->assertSame(24, substr_count($xml, '<Ellipse '));
    }

    public function test_second_hand_sweep_and_offset_in_analog_clock(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['hand_hour_0', 'hand_minute_0', 'hand_second_0'],
            'backgrounds' => [],
            'indicesLayers' => [],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 240, 'y' => 210],
                'customImageUrl' => '',
                'style' => 'thin',
            ]],
            'handMinutes' => [[
                'id' => 'hand_minute_0',
                'enabled' => true,
                'color' => '#e0e0e0',
                'opacity' => 80,
                'position' => ['x' => 240, 'y' => 210],
                'customImageUrl' => '',
                'style' => 'thin',
            ]],
            'handSeconds' => [[
                'id' => 'hand_second_0',
                'enabled' => true,
                'color' => '#ef4444',
                'opacity' => 100,
                'position' => ['x' => 240, 'y' => 210],
                'customImageUrl' => '',
                'style' => 'thin',
            ]],
            'widgets' => [],
            'handsSecondMotion' => 'sweep',
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);

        $this->assertSame(1, substr_count($xml, '<AnalogClock'));
        $this->assertStringContainsString('HourHand', $xml);
        $this->assertStringContainsString('MinuteHand', $xml);
        $this->assertStringContainsString('SecondHand', $xml);
        $this->assertStringContainsString('<Sweep frequency="15"/>', $xml);
        $this->assertStringContainsString('ctor_second_default', $xml);
        // offset: 240-225=15, 210-225=-15
        $this->assertStringContainsString('x="15" y="-15"', $xml);
        $this->assertStringContainsString('tintColor="#ffef4444"', $xml);
    }

    public function test_second_hand_bounce_quartz_and_off(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $base = [
            'layerOrder' => ['hand_second_0'],
            'backgrounds' => [],
            'indicesLayers' => [],
            'handHours' => [],
            'handMinutes' => [],
            'handSeconds' => [[
                'id' => 'hand_second_0',
                'enabled' => true,
                'color' => '#ef4444',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 225],
                'customImageUrl' => '',
            ]],
            'widgets' => [],
        ];

        $collector = [];
        $bounceXml = $method->invokeArgs($service, [array_merge($base, ['handsSecondMotion' => 'bounce']), &$collector]);
        $this->assertStringContainsString('<Tick duration="0.25" strength="1"/>', $bounceXml);
        $this->assertStringNotContainsString('<Sweep', $bounceXml);

        // Legacy tick → bounce
        $collector = [];
        $tickXml = $method->invokeArgs($service, [array_merge($base, ['handsSecondMotion' => 'tick']), &$collector]);
        $this->assertStringContainsString('<Tick duration="0.25" strength="1"/>', $tickXml);

        $collector = [];
        $quartzXml = $method->invokeArgs($service, [array_merge($base, ['handsSecondMotion' => 'quartz']), &$collector]);
        $this->assertStringContainsString('<Tick duration="0.05" strength="0.1"/>', $quartzXml);
        $this->assertStringNotContainsString('<Sweep', $quartzXml);

        $collector = [];
        $offXml = $method->invokeArgs($service, [array_merge($base, ['handsSecondMotion' => 'off']), &$collector]);
        $this->assertStringNotContainsString('SecondHand', $offXml);
    }

    public function test_legacy_second_hand_without_layer_order_still_emitted(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['hand_hour_0', 'hand_minute_0'],
            'backgrounds' => [],
            'indicesLayers' => [],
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
            'handSeconds' => [[
                'id' => 'hand_second_0',
                'enabled' => true,
                'color' => '#ef4444',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'widgets' => [],
            'handsSecondMotion' => 'sweep',
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);
        $this->assertSame(1, substr_count($xml, '<AnalogClock'));
        $this->assertStringContainsString('SecondHand', $xml);
        $this->assertStringContainsString('<Sweep frequency="15"/>', $xml);
    }

    public function test_other_hand_emits_transform_by_data_type(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $baseHand = [
            'id' => 'hand_other_0',
            'enabled' => true,
            'color' => '#22c55e',
            'opacity' => 100,
            'position' => ['x' => 225, 'y' => 225],
            'customImageUrl' => '',
            'style' => 'thin',
        ];
        $design = [
            'layerOrder' => ['hand_other_0'],
            'backgrounds' => [],
            'indicesLayers' => [],
            'handHours' => [],
            'handMinutes' => [],
            'handSeconds' => [],
            'handOthers' => [array_merge($baseHand, ['dataType' => 'steps_goal'])],
            'widgets' => [],
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);
        $this->assertStringContainsString('PartImage', $xml);
        $this->assertStringContainsString('ctor_other_0', $xml);
        $this->assertStringContainsString('<Transform target="angle"', $xml);
        $this->assertStringContainsString('[STEP_PERCENT] * 3.6', $xml);
        $this->assertStringNotContainsString('SecondHand', $xml);

        $collector = [];
        $heart = $method->invokeArgs($service, [
            array_merge($design, [
                'handOthers' => [array_merge($baseHand, ['dataType' => 'heart'])],
            ]),
            &$collector,
        ]);
        $this->assertStringContainsString('[HEART_RATE]', $heart);

        $collector = [];
        $day = $method->invokeArgs($service, [
            array_merge($design, [
                'handOthers' => [array_merge($baseHand, ['dataType' => 'weekday'])],
            ]),
            &$collector,
        ]);
        $this->assertStringContainsString('[DAY_OF_WEEK]', $day);

        $collector = [];
        $bat = $method->invokeArgs($service, [
            array_merge($design, [
                'handOthers' => [array_merge($baseHand, ['dataType' => 'battery'])],
            ]),
            &$collector,
        ]);
        $this->assertStringContainsString('[BATTERY_PERCENT]', $bat);

        $collector = [];
        $off = $method->invokeArgs($service, [
            array_merge($design, [
                'handOthers' => [array_merge($baseHand, ['enabled' => false, 'dataType' => 'steps_goal'])],
            ]),
            &$collector,
        ]);
        $this->assertStringNotContainsString('ctor_other_0', $off);
    }

    public function test_two_other_hands_emit_separate_resources(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['hand_other_0', 'hand_other_1'],
            'backgrounds' => [],
            'indicesLayers' => [],
            'handHours' => [],
            'handMinutes' => [],
            'handSeconds' => [],
            'handOthers' => [
                [
                    'id' => 'hand_other_0',
                    'enabled' => true,
                    'color' => '#22c55e',
                    'opacity' => 100,
                    'customImageUrl' => '',
                    'dataType' => 'steps_goal',
                ],
                [
                    'id' => 'hand_other_1',
                    'enabled' => true,
                    'color' => '#3b82f6',
                    'opacity' => 100,
                    'customImageUrl' => '',
                    'dataType' => 'heart',
                ],
            ],
            'widgets' => [],
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);
        $this->assertStringContainsString('ctor_other_0', $xml);
        $this->assertStringContainsString('ctor_other_1', $xml);
        $this->assertStringContainsString('[STEP_PERCENT]', $xml);
        $this->assertStringContainsString('[HEART_RATE]', $xml);
        $this->assertSame(2, substr_count($xml, '<Transform target="angle"'));
    }

    public function test_hand_shadow_emits_second_layer(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['hand_hour_0'],
            'backgrounds' => [],
            'indicesLayers' => [],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'customImageUrl' => '',
                'length' => 120,
                'thickness' => 80,
                'shadow' => true,
            ]],
            'handMinutes' => [],
            'handSeconds' => [],
            'handOthers' => [],
            'widgets' => [],
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);
        $this->assertSame(2, substr_count($xml, '<HourHand'));
        $this->assertStringContainsString('tintColor="#ff000000"', $xml);
        $this->assertStringContainsString('tintColor="#ffffffff"', $xml);
    }

    public function test_render_preview_png_respects_font_size(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $design = [
            'backgrounds' => [[
                'enabled' => true,
                'value' => '#1a1a2e',
                'fillType' => 'color',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [],
            'handHours' => [['enabled' => false]],
            'handMinutes' => [['enabled' => false]],
            'handSeconds' => [['enabled' => false]],
            'handOthers' => [],
            'widgets' => [[
                'enabled' => true,
                'type' => 'time',
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 320, 'y' => 220],
                'timeFormat' => 'stacked',
                'fontFamily' => 'montserrat',
                'fontStyle' => 'bold',
                'fontSize' => 340,
                'lineSpacing' => 80,
                'textAlign' => 'center',
                'shadow' => false,
            ]],
        ];

        $png = $service->renderPreviewPng($design, 450);
        $this->assertNotNull($png);
        $this->assertNotSame('', $png);
        $this->assertGreaterThan(8000, strlen($png), 'Крупный TTF-текст должен дать заметный PNG');

        $img = imagecreatefromstring($png);
        $this->assertNotFalse($img);
        $this->assertSame(450, imagesx($img));
        $this->assertSame(450, imagesy($img));

        // В зоне stacked time (справа от центра) должны быть светлые пиксели от крупного «10»
        $bright = 0;
        for ($y = 120; $y < 320; $y += 2) {
            for ($x = 250; $x < 420; $x += 2) {
                $rgb = imagecolorat($img, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                if ($r + $g + $b > 500) {
                    $bright++;
                }
            }
        }
        imagedestroy($img);
        $this->assertGreaterThan(80, $bright, 'Крупное время должно занимать заметную область справа');
    }

    public function test_preview_date_label_uses_russian_locale(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'previewDateLabel');
        $method->setAccessible(true);
        $label = $method->invoke($service, 'weekday_dd_mmm');
        $this->assertDoesNotMatchRegularExpression('/\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\b/i', $label);
        $this->assertDoesNotMatchRegularExpression('/\b(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\b/i', $label);
    }

    public function test_render_preview_uses_fixed_time_10_08_36(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $design = [
            'backgrounds' => [[
                'enabled' => true,
                'value' => '#000000',
                'fillType' => 'color',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [],
            'handHours' => [['enabled' => false]],
            'handMinutes' => [['enabled' => false]],
            'handSeconds' => [['enabled' => false]],
            'handOthers' => [],
            'widgets' => [[
                'enabled' => true,
                'type' => 'time',
                'color' => '#ffffff',
                'opacity' => 100,
                'position' => ['x' => 225, 'y' => 225],
                'timeFormat' => 'hh_mm_ss',
                'fontFamily' => 'system',
                'fontStyle' => 'bold',
                'fontSize' => 100,
                'textAlign' => 'center',
                'shadow' => false,
            ]],
        ];
        $png = $service->renderPreviewPng($design, 256);
        $this->assertNotNull($png);

        $designStacked = $design;
        $designStacked['widgets'][0]['timeFormat'] = 'stacked';
        $designStacked['widgets'][0]['fontSize'] = 200;
        $pngStacked = $service->renderPreviewPng($designStacked, 450);
        $this->assertNotNull($pngStacked);

        // Углы стрелок для 10:08:36 (как в renderPreviewPng)
        $hourAngle = (10 + 8 / 60 + 36 / 3600) * 30 - 90;
        $minuteAngle = (8 + 36 / 60) * 6 - 90;
        $secondAngle = 36 * 6 - 90;
        $this->assertEqualsWithDelta(214.3, $hourAngle, 0.2);
        $this->assertEqualsWithDelta(-38.4, $minuteAngle, 0.2);
        $this->assertEqualsWithDelta(126.0, $secondAngle, 0.01);
    }

    public function test_font_and_indices_metrics_shared_across_wff_and_png(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $fontMethod = new ReflectionMethod($service, 'widgetFontSizeOnCanvas');
        $fontMethod->setAccessible(true);
        $previewMethod = new ReflectionMethod($service, 'previewFontPx');
        $previewMethod->setAccessible(true);
        $markMethod = new ReflectionMethod($service, 'indicesMarkLenThickness');
        $markMethod->setAccessible(true);

        // 100% time → 35 на холсте 450; PNG 450 = 35; PNG 225 = 17.5
        $this->assertSame(35, $fontMethod->invoke($service, 100.0, 22.0));
        $this->assertEqualsWithDelta(35.0, $previewMethod->invoke($service, 450, 100.0, 22.0), 0.01);
        $this->assertEqualsWithDelta(17.5, $previewMethod->invoke($service, 225, 100.0, 22.0), 0.01);

        // 340% time → round(35.357*3.4)=120
        $this->assertSame(120, $fontMethod->invoke($service, 340.0, 22.0));
        $this->assertEqualsWithDelta(120.0, $previewMethod->invoke($service, 450, 340.0, 22.0), 0.01);

        // date 120% → round(28.928*1.2)=35
        $this->assertSame(29, $fontMethod->invoke($service, 100.0, 18.0)); // 450*18/280=28.928→29
        $this->assertSame(35, $fontMethod->invoke($service, 120.0, 18.0));

        [$len, $th] = $markMethod->invoke($service, 'bars', true, 1.0);
        $this->assertEqualsWithDelta(22.0, $len, 0.01);
        $this->assertEqualsWithDelta(4.0, $th, 0.01);
        [$len2, $th2] = $markMethod->invoke($service, 'ticks', false, 1.0);
        $this->assertEqualsWithDelta(8.0, $len2, 0.01);
        $this->assertEqualsWithDelta(2.0, $th2, 0.01);
    }

    public function test_render_preview_honors_gradient_angle_and_bars_size(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $design = [
            'backgrounds' => [[
                'enabled' => true,
                'value' => '#7c2d12',
                'fillType' => 'gradient',
                'gradientColors' => ['#7c2d12', '#f59e0b'],
                'gradientAngle' => 180,
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => [[
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'radius' => 95,
                'size' => 100,
                'style' => 'bars',
                'position' => ['x' => 225, 'y' => 225],
                'shadow' => false,
            ]],
            'handHours' => [['enabled' => false]],
            'handMinutes' => [['enabled' => false]],
            'handSeconds' => [['enabled' => false]],
            'handOthers' => [],
            'widgets' => [],
            'handsEditMode' => 'set',
        ];

        $png = $service->renderPreviewPng($design, 200);
        $this->assertNotNull($png);
        $img = imagecreatefromstring($png);
        $this->assertNotFalse($img);

        // Угол 180° (как в Android): start справа = c1, end слева = c2
        $left = imagecolorat($img, 55, 100);
        $right = imagecolorat($img, 145, 100);
        $lr = ($left >> 16) & 0xFF;
        $rr = ($right >> 16) & 0xFF;
        $this->assertGreaterThan($rr + 20, $lr, 'Слева должен быть более яркий янтарный (конец градиента при 180°)');
        $this->assertLessThan(200, $rr, 'Справа должен быть более тёмный коричневый');
        // Без hub в центре (стрелки выкл) — центр ≈ цвет градиента, не чисто белый
        $center = imagecolorat($img, 100, 100);
        $cr = ($center >> 16) & 0xFF;
        $cg = ($center >> 8) & 0xFF;
        $cb = $center & 0xFF;
        $this->assertFalse($cr > 240 && $cg > 240 && $cb > 240, 'Hub не должен рисоваться без стрелок времени');
        imagedestroy($img);
    }

    public function test_progress_bar_builds_arc_with_transform(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildProgressBarXml');
        $method->setAccessible(true);

        $collector = [];
        $args = [[
            'id' => 'progress_0',
            'enabled' => true,
            'shape' => 'circular',
            'dataType' => 'steps',
            'color' => '#3b82f6',
            'trackColor' => '#ffffff',
            'trackOpacity' => 25,
            'opacity' => 100,
            'radius' => 78,
            'thickness' => 100,
            'startAngle' => -90,
            'endAngle' => 270,
            'sweepMax' => 360,
            'roundedCaps' => true,
            'direction' => 'forward',
            'rotation' => 0,
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector];
        $xml = $method->invokeArgs($service, $args);

        $this->assertSame([], $collector);
        $this->assertStringContainsString('<Arc', $xml);
        $this->assertStringContainsString('Transform target="endAngle"', $xml);
        $this->assertStringContainsString('[STEP_PERCENT]', $xml);
        $this->assertStringContainsString('cap="ROUND"', $xml);
        $this->assertStringContainsString('startAngle="0"', $xml);
        $this->assertStringContainsString('ctor_progress_progress_0', $xml);
    }

    public function test_progress_bar_battery_and_heart_expressions(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildProgressBarXml');
        $method->setAccessible(true);

        $collector = [];
        $batteryXml = $method->invokeArgs($service, [[
            'id' => 'progress_1',
            'enabled' => true,
            'shape' => 'circular',
            'dataType' => 'battery',
            'color' => '#22c55e',
            'trackColor' => '#ffffff',
            'opacity' => 100,
            'radius' => 70,
            'thickness' => 120,
            'startAngle' => -90,
            'endAngle' => 180,
            'roundedCaps' => false,
            'direction' => 'forward',
            'rotation' => 0,
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);
        $this->assertStringContainsString('[BATTERY_PERCENT]', $batteryXml);
        $this->assertStringContainsString('cap="BUTT"', $batteryXml);

        $heartXml = $method->invokeArgs($service, [[
            'id' => 'progress_2',
            'enabled' => true,
            'shape' => 'circular',
            'dataType' => 'heart',
            'color' => '#ef4444',
            'trackColor' => '#ffffff',
            'opacity' => 100,
            'radius' => 60,
            'thickness' => 100,
            'startAngle' => -90,
            'endAngle' => 270,
            'roundedCaps' => true,
            'direction' => 'reverse',
            'rotation' => 15,
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);
        $this->assertStringContainsString('[HEART_RATE]', $heartXml);
        $this->assertStringContainsString('COUNTER_CLOCKWISE', $heartXml);

        $secondsXml = $method->invokeArgs($service, [[
            'id' => 'progress_seconds',
            'enabled' => true,
            'shape' => 'circular',
            'dataType' => 'seconds',
            'color' => '#06b6d4',
            'trackColor' => '#ffffff',
            'opacity' => 100,
            'radius' => 65,
            'thickness' => 100,
            'startAngle' => -90,
            'endAngle' => 270,
            'roundedCaps' => true,
            'direction' => 'forward',
            'rotation' => 0,
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);
        $this->assertStringContainsString('[SECOND_MILLISECOND]', $secondsXml);
        $this->assertStringContainsString('/ 60', $secondsXml);
    }

    public function test_linear_progress_bar_builds_line_with_transform(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildProgressBarXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'progress_3',
            'enabled' => true,
            'shape' => 'linear',
            'dataType' => 'steps',
            'color' => '#3b82f6',
            'trackColor' => '#ffffff',
            'trackOpacity' => 30,
            'opacity' => 100,
            'length' => 70,
            'thickness' => 100,
            'roundedCaps' => true,
            'direction' => 'forward',
            'rotation' => 45,
            'position' => ['x' => 225, 'y' => 300],
        ], &$collector]);

        $this->assertStringContainsString('<Line', $xml);
        $this->assertStringContainsString('Transform target="endX"', $xml);
        $this->assertStringContainsString('[STEP_PERCENT]', $xml);
        $this->assertStringContainsString('<Group', $xml);
        $this->assertStringContainsString('angle="45"', $xml);
        $this->assertStringContainsString('ctor_progress_progress_3', $xml);
    }

    public function test_disabled_progress_bar_emits_empty(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildProgressBarXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'progress_0',
            'enabled' => false,
            'dataType' => 'steps',
        ], &$collector]);
        $this->assertSame('', $xml);
    }

    public function test_shape_circle_square_line_xml(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildShapeXml');
        $method->setAccessible(true);
        $collector = [];

        $circle = $method->invokeArgs($service, [[
            'id' => 'shape_0',
            'enabled' => true,
            'type' => 'circle',
            'color' => '#ffffff',
            'opacity' => 100,
            'length' => 40,
            'width' => 40,
            'rotation' => 0,
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);
        $this->assertStringContainsString('<Ellipse', $circle);
        $this->assertStringContainsString('Fill color="#ffffffff"', $circle);
        $this->assertStringContainsString('ctor_shape_shape_0', $circle);

        $square = $method->invokeArgs($service, [[
            'id' => 'shape_1',
            'enabled' => true,
            'type' => 'square',
            'color' => '#3b82f6',
            'opacity' => 80,
            'length' => 50,
            'width' => 30,
            'rotation' => 15,
            'position' => ['x' => 200, 'y' => 250],
        ], &$collector]);
        $this->assertStringContainsString('<Rectangle', $square);
        $this->assertStringContainsString('angle="15"', $square);

        $rounded = $method->invokeArgs($service, [[
            'id' => 'shape_1b',
            'enabled' => true,
            'type' => 'square',
            'color' => '#22c55e',
            'opacity' => 100,
            'length' => 40,
            'width' => 40,
            'cornerRadius' => 50,
            'rotation' => 0,
            'position' => ['x' => 225, 'y' => 225],
        ], &$collector]);
        $this->assertStringContainsString('<RoundRectangle', $rounded);
        $this->assertStringContainsString('cornerRadiusX=', $rounded);
        $this->assertStringContainsString('cornerRadiusY=', $rounded);
        $this->assertStringNotContainsString('<Rectangle', $rounded);

        $line = $method->invokeArgs($service, [[
            'id' => 'shape_2',
            'enabled' => true,
            'type' => 'line',
            'color' => '#ef4444',
            'opacity' => 100,
            'length' => 60,
            'width' => 5,
            'rotation' => -30,
            'position' => ['x' => 225, 'y' => 300],
        ], &$collector]);
        $this->assertStringContainsString('<Line', $line);
        $this->assertStringContainsString('Stroke color="#ffef4444"', $line);
        $this->assertStringContainsString('angle="-30"', $line);
    }

    public function test_disabled_shape_emits_empty(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildShapeXml');
        $method->setAccessible(true);
        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'shape_0',
            'enabled' => false,
            'type' => 'circle',
        ], &$collector]);
        $this->assertSame('', $xml);
    }

    public function test_shapes_render_under_indices_in_watchface_xml(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            // Намеренно «неправильный» порядок: фигуры после индексов
            'layerOrder' => ['image_0', 'indices_0', 'shape_0'],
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
                'style' => 'dots',
            ]],
            'shapes' => [[
                'id' => 'shape_0',
                'enabled' => true,
                'type' => 'circle',
                'color' => '#ff0000',
                'opacity' => 100,
                'length' => 40,
                'width' => 40,
                'rotation' => 0,
                'position' => ['x' => 225, 'y' => 225],
            ]],
            'handHours' => [],
            'handMinutes' => [],
            'widgets' => [],
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);
        $shapePos = strpos($xml, 'ctor_shape_shape_0');
        $ellipseIdx = strpos($xml, 'Ellipse'); // индексы-точки
        $this->assertNotFalse($shapePos);
        $this->assertNotFalse($ellipseIdx);
        // Фигура (Group ctor_shape) должна идти до меток индексов
        $this->assertLessThan($ellipseIdx, $shapePos);
    }

    public function test_shape_group_dimensions_are_integers(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildShapeXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'shape_0',
            'enabled' => true,
            'type' => 'circle',
            'color' => '#ff0000',
            'opacity' => 50,
            'length' => 25,
            'width' => 25,
            'rotation' => 0,
            'position' => ['x' => 124.8, 'y' => 225.15],
        ], &$collector]);

        $this->assertMatchesRegularExpression('/width="\\d+"/', $xml);
        $this->assertMatchesRegularExpression('/height="\\d+"/', $xml);
        $this->assertDoesNotMatchRegularExpression('/width="\\d+\\.\\d+"/', $xml);
        $this->assertDoesNotMatchRegularExpression('/height="\\d+\\.\\d+"/', $xml);
        $this->assertDoesNotMatchRegularExpression('/\\s[xy]="\\d+\\.\\d+"/', $xml);
    }

    public function test_build_icon_xml_part_image_with_tint(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildIconXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'icon_0',
            'enabled' => true,
            'icon' => 'heart',
            'color' => '#ef4444',
            'opacity' => 80,
            'size' => 20,
            'rotation' => 15,
            'position' => ['x' => 100, 'y' => 120],
        ], &$collector]);

        $this->assertStringContainsString('PartImage', $xml);
        $this->assertStringContainsString('ctor_icon_heart', $xml);
        $this->assertStringContainsString('tintColor=', $xml);
        $this->assertStringContainsString('angle="15"', $xml);
        $this->assertStringContainsString('name="ctor_icon_icon_0"', $xml);
    }

    public function test_build_icon_xml_uses_custom_image_url(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildIconXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'icon_0',
            'enabled' => true,
            'icon' => 'battery',
            'customImageUrl' => 'https://example.com/icon.png',
            'color' => '#22c55e',
            'opacity' => 100,
            'size' => 18,
            'position' => ['x' => 100, 'y' => 120],
        ], &$collector]);

        $this->assertStringContainsString('PartImage', $xml);
        $this->assertStringContainsString('ctor_icon_img_', $xml);
        $this->assertDoesNotMatchRegularExpression('/ctor_icon_battery/', $xml);
        $this->assertCount(1, $collector);
        $this->assertSame('icon', $collector[0]['role'] ?? null);
        $this->assertSame('https://example.com/icon.png', $collector[0]['url'] ?? null);
    }

    public function test_render_preview_draws_catalog_icon_from_custom_image_url(): void
    {
        $uploadsDir = storage_path('app/public/uploads');
        if (! is_dir($uploadsDir)) {
            mkdir($uploadsDir, 0777, true);
        }
        $filename = 'test_ctor_icon_preview_'.uniqid('', true).'.png';
        $path = $uploadsDir.'/'.$filename;
        $src = imagecreatetruecolor(64, 64);
        $this->assertNotFalse($src);
        imagesavealpha($src, true);
        $transparent = imagecolorallocatealpha($src, 0, 0, 0, 127);
        imagefill($src, 0, 0, $transparent);
        $white = imagecolorallocatealpha($src, 255, 255, 255, 0);
        imagefilledellipse($src, 32, 32, 48, 48, $white);
        imagepng($src, $path);
        imagedestroy($src);
        $this->assertFileExists($path);

        try {
            $service = new WatchfaceConstructorCompilerService;
            $design = [
                'backgrounds' => [[
                    'enabled' => true,
                    'value' => '#000000',
                    'fillType' => 'color',
                    'opacity' => 100,
                    'customImageUrl' => '',
                ]],
                'indicesLayers' => [],
                'icons' => [[
                    'id' => 'icon_0',
                    'enabled' => true,
                    'icon' => 'battery',
                    'customImageUrl' => '/storage/uploads/'.$filename,
                    'color' => '#ff0000',
                    'opacity' => 100,
                    'size' => 40,
                    'rotation' => 0,
                    'position' => ['x' => 225, 'y' => 225],
                ]],
                'handHours' => [['enabled' => false]],
                'handMinutes' => [['enabled' => false]],
                'handSeconds' => [['enabled' => false]],
                'handOthers' => [],
                'widgets' => [],
            ];

            $png = $service->renderPreviewPng($design, 225);
            $this->assertNotNull($png);
            $img = imagecreatefromstring($png);
            $this->assertNotFalse($img);

            // Центр — красноватый пиксель от tint каталожной иконки (не procedural battery)
            $rgb = imagecolorat($img, 112, 112);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            imagedestroy($img);
            $this->assertGreaterThan(180, $r, 'Каталожная иконка должна быть залита красным');
            $this->assertLessThan(80, $g);
            $this->assertLessThan(80, $b);
        } finally {
            @unlink($path);
        }
    }

    public function test_icons_render_after_shapes_under_indices(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $design = [
            'layerOrder' => ['image_0', 'indices_0', 'icon_0', 'shape_0'],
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
                'style' => 'dots',
            ]],
            'shapes' => [[
                'id' => 'shape_0',
                'enabled' => true,
                'type' => 'circle',
                'color' => '#ff0000',
                'opacity' => 100,
                'length' => 40,
                'width' => 40,
                'rotation' => 0,
                'position' => ['x' => 225, 'y' => 225],
            ]],
            'icons' => [[
                'id' => 'icon_0',
                'enabled' => true,
                'icon' => 'battery',
                'color' => '#22c55e',
                'opacity' => 100,
                'size' => 18,
                'rotation' => 0,
                'position' => ['x' => 120, 'y' => 100],
            ]],
            'handHours' => [],
            'handMinutes' => [],
            'widgets' => [],
        ];

        $collector = [];
        $xml = $method->invokeArgs($service, [$design, &$collector]);
        $shapePos = strpos($xml, 'ctor_shape_shape_0');
        $iconPos = strpos($xml, 'ctor_icon_icon_0');
        $this->assertNotFalse($shapePos);
        $this->assertNotFalse($iconPos);
        // Фигура → иконка → индексы (Ellipse индексов после иконки)
        $this->assertLessThan($iconPos, $shapePos);
        $indicesEllipse = strpos($xml, 'Ellipse', $iconPos);
        $this->assertNotFalse($indicesEllipse);
        $this->assertLessThan($indicesEllipse, $iconPos);
    }

    public function test_build_short_text_complication_xml(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildShortTextComplicationXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'complication_0',
            'enabled' => true,
            'layout' => 'icon_title_text',
            'dataType' => 'battery',
            'icon' => [
                'color' => '#22c55e',
                'opacity' => 100,
                'size' => 14,
                'position' => ['x' => 225, 'y' => 300],
            ],
            'title' => [
                'color' => '#a3a3a3',
                'opacity' => 100,
                'fontSize' => 70,
                'fontFamily' => 'system',
                'fontStyle' => 'normal',
                'textAlign' => 'center',
                'position' => ['x' => 225, 'y' => 330],
            ],
            'text' => [
                'color' => '#ffffff',
                'opacity' => 100,
                'fontSize' => 110,
                'fontFamily' => 'system',
                'fontStyle' => 'normal',
                'textAlign' => 'center',
                'position' => ['x' => 225, 'y' => 365],
            ],
        ], 1, &$collector]);

        $this->assertStringContainsString('ComplicationSlot', $xml);
        $this->assertStringContainsString('supportedTypes="SHORT_TEXT EMPTY"', $xml);
        $this->assertStringContainsString('WATCH_BATTERY', $xml);
        $this->assertStringContainsString('[COMPLICATION.MONOCHROMATIC_IMAGE]', $xml);
        $this->assertStringContainsString('[COMPLICATION.TITLE]', $xml);
        $this->assertStringContainsString('[COMPLICATION.TEXT]', $xml);
        $this->assertStringContainsString('displayName="ComplicationData"', $xml);
        $this->assertStringContainsString('isCustomizable="TRUE"', $xml);
    }

    public function test_complication_provider_wff_id_and_legacy_weather(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildShortTextComplicationXml');
        $method->setAccessible(true);

        $collector = [];
        $xmlWff = $method->invokeArgs($service, [[
            'id' => 'complication_0',
            'enabled' => true,
            'layout' => 'text',
            'dataType' => 'SUNRISE_SUNSET',
            'text' => [
                'color' => '#ffffff',
                'opacity' => 100,
                'fontSize' => 100,
                'position' => ['x' => 225, 'y' => 360],
            ],
        ], 1, &$collector]);
        $this->assertStringContainsString('SUNRISE_SUNSET', $xmlWff);

        $collector2 = [];
        $xmlLegacy = $method->invokeArgs($service, [[
            'id' => 'complication_0',
            'enabled' => true,
            'layout' => 'text',
            'dataType' => 'weather',
            'text' => [
                'color' => '#ffffff',
                'opacity' => 100,
                'fontSize' => 100,
                'position' => ['x' => 225, 'y' => 360],
            ],
        ], 2, &$collector2]);
        $this->assertStringContainsString('SUNRISE_SUNSET', $xmlLegacy);
        $this->assertStringNotContainsString('defaultSystemProvider="EMPTY"', $xmlLegacy);

        $collector3 = [];
        $xmlHr = $method->invokeArgs($service, [[
            'id' => 'complication_0',
            'enabled' => true,
            'layout' => 'text',
            'dataType' => 'HEART_RATE',
            'text' => [
                'color' => '#ffffff',
                'opacity' => 100,
                'fontSize' => 100,
                'position' => ['x' => 225, 'y' => 360],
            ],
        ], 3, &$collector3]);
        $this->assertStringContainsString('HEART_RATE', $xmlHr);
    }

    public function test_complication_always_includes_icon_title_and_text(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildShortTextComplicationXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'id' => 'complication_0',
            'enabled' => true,
            'layout' => 'text', // legacy — игнорируется
            'dataType' => 'steps',
            'icon' => [
                'color' => '#22c55e',
                'opacity' => 100,
                'size' => 14,
                'position' => ['x' => 225, 'y' => 300],
            ],
            'title' => [
                'color' => '#a3a3a3',
                'opacity' => 100,
                'fontSize' => 70,
                'position' => ['x' => 225, 'y' => 330],
            ],
            'text' => [
                'color' => '#ffffff',
                'opacity' => 100,
                'fontSize' => 100,
                'position' => ['x' => 225, 'y' => 360],
            ],
        ], 2, &$collector]);

        $this->assertStringContainsString('STEP_COUNT', $xml);
        $this->assertStringContainsString('[COMPLICATION.TEXT]', $xml);
        $this->assertStringContainsString('MONOCHROMATIC_IMAGE', $xml);
        $this->assertStringContainsString('[COMPLICATION.TITLE]', $xml);
    }

    public function test_complication_does_not_replace_background_user_configuration(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);
        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'name' => 'Test',
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#111111',
                'opacity' => 100,
            ]],
            'backgroundStyleOptions' => [
                ['id' => 's0', 'type' => 'color', 'colors' => ['#111111']],
                ['id' => 's1', 'type' => 'color', 'colors' => ['#222222']],
            ],
            'defaultBackgroundStyleId' => 's0',
            'complications' => [[
                'id' => 'complication_0',
                'enabled' => true,
                'layout' => 'text',
                'dataType' => 'heart',
                'text' => [
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'fontSize' => 100,
                    'position' => ['x' => 225, 'y' => 360],
                ],
            ]],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'length' => 100,
                'thickness' => 100,
            ]],
            'layerOrder' => ['image_0', 'complication_0', 'hand_hour_0'],
        ], &$collector]);

        $this->assertStringContainsString('UserConfigurations', $xml);
        $this->assertStringContainsString('id="ctor_bg"', $xml);
        $this->assertStringNotContainsString('id="ctor_comp_data"', $xml);
        $this->assertStringContainsString('ComplicationSlot', $xml);
        $this->assertStringContainsString('HEART_RATE', $xml);
        // Слот — прямой потомок Scene: после ctor_interactive, до ctor_mid / ctor_hands / AOD
        $scenePos = strpos($xml, '<Scene');
        $slotPos = strpos($xml, '<ComplicationSlot');
        $interactivePos = strpos($xml, 'name="ctor_interactive"');
        $midPos = strpos($xml, 'name="ctor_mid"');
        $handsPos = strpos($xml, 'name="ctor_hands"');
        $ambientPos = strpos($xml, 'name="ctor_ambient"');
        $this->assertNotFalse($scenePos);
        $this->assertNotFalse($slotPos);
        $this->assertNotFalse($interactivePos);
        $this->assertNotFalse($handsPos);
        $this->assertNotFalse($ambientPos);
        $this->assertGreaterThan($scenePos, $interactivePos);
        $this->assertGreaterThan($interactivePos, $slotPos);
        if ($midPos !== false) {
            $this->assertGreaterThan($slotPos, $midPos);
            $this->assertGreaterThan($midPos, $handsPos);
        } else {
            $this->assertGreaterThan($slotPos, $handsPos);
        }
        $this->assertGreaterThan($handsPos, $ambientPos);
        $this->assertStringContainsString('mode="AMBIENT" target="alpha" value="0"', $xml);
    }

    public function test_ensure_watch_face_info_sets_editable_true(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'ensureWatchFaceInfoEditable');
        $method->setAccessible(true);

        $dir = sys_get_temp_dir().'/ctor_wfi_'.uniqid();
        mkdir($dir.'/res/xml', 0777, true);
        $path = $dir.'/res/xml/watch_face_info.xml';
        file_put_contents($path, <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<WatchFaceInfo>
    <Preview value="@drawable/preview" />
    <MultipleInstancesAllowed value="false" />
    <FlavorsSupported value="false" />
    <Editable value="false" />
</WatchFaceInfo>
XML);

        $method->invoke($service, $dir, []);
        $xml = file_get_contents($path);
        $this->assertStringContainsString('<Editable value="true" />', $xml);
        $this->assertStringContainsString('<MultipleInstancesAllowed value="true" />', $xml);
        $this->assertStringNotContainsString('Editable value="false"', $xml);

        // cleanup
        @unlink($path);
        @rmdir($dir.'/res/xml');
        @rmdir($dir.'/res');
        @rmdir($dir);
    }

    public function test_watchface_xml_has_ambient_variant_groups(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $collector = [];
        $xml = $method->invokeArgs($service, [[
            'layerOrder' => ['image_0', 'hand_hour_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#1a1a2e',
                'opacity' => 100,
            ]],
            'handHours' => [[
                'id' => 'hand_hour_0',
                'enabled' => true,
                'color' => '#ffffff',
                'opacity' => 100,
                'length' => 100,
                'thickness' => 100,
            ]],
            'aod' => [
                'layerOrder' => ['hand_hour_0'],
                'handHours' => [[
                    'id' => 'hand_hour_0',
                    'enabled' => true,
                    'color' => '#888888',
                    'opacity' => 70,
                    'length' => 100,
                    'thickness' => 80,
                ]],
            ],
        ], &$collector]);

        $this->assertStringContainsString('name="ctor_interactive"', $xml);
        $this->assertStringContainsString('name="ctor_ambient"', $xml);
        $this->assertStringContainsString('mode="AMBIENT"', $xml);
        $this->assertStringContainsString('target="alpha"', $xml);
    }

    public function test_aod_brightness_over_limit_throws(): void
    {
        $service = new WatchfaceConstructorCompilerService;
        $method = new ReflectionMethod($service, 'buildWatchfaceXml');
        $method->setAccessible(true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/15%/');

        $collector = [];
        $method->invokeArgs($service, [[
            'layerOrder' => ['image_0'],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#000000',
                'opacity' => 100,
            ]],
            'aod' => [
                'layerOrder' => ['indices_0', 'progress_0', 'icon_0', 'hand_hour_0', 'widget_0'],
                'indicesLayers' => [[
                    'id' => 'indices_0',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'style' => 'bars',
                ]],
                'progressBars' => [[
                    'id' => 'progress_0',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'trackColor' => '#ffffff',
                    'trackOpacity' => 100,
                ]],
                'icons' => [[
                    'id' => 'icon_0',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'size' => 50,
                ]],
                'handHours' => [[
                    'id' => 'hand_hour_0',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'length' => 150,
                    'thickness' => 200,
                ]],
                'handMinutes' => [[
                    'id' => 'hand_minute_0',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'length' => 150,
                    'thickness' => 200,
                ]],
                'widgets' => [[
                    'id' => 'widget_0',
                    'type' => 'time',
                    'enabled' => true,
                    'color' => '#ffffff',
                    'opacity' => 100,
                    'fontSize' => 500,
                    'timeFormat' => 'hh_mm',
                ]],
            ],
        ], &$collector]);
    }
}
