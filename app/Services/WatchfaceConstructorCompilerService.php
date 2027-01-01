<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class WatchfaceConstructorCompilerService
{
    private const CANVAS_SIZE = 450;

    public function compile(array $design, string $watchfaceName, string $sourceApkPath): array
    {
        $apktoolJar = (string) config('wff.repackage.apktool_jar', '');
        $zipalignPath = (string) config('wff.repackage.zipalign_path', '');
        $apksignerPath = (string) config('wff.repackage.apksigner_path', '');
        $keystorePath = (string) config('wff.repackage.keystore_path', '');
        $keystorePassword = (string) config('wff.repackage.keystore_password', '');
        $keyAlias = (string) config('wff.repackage.key_alias', '');
        $keyPassword = (string) config('wff.repackage.key_password', '');

        $missing = [];
        if ($apktoolJar === '' || ! file_exists($apktoolJar)) {
            $missing[] = 'constructor_apktool_missing';
        }
        if ($zipalignPath === '' || ! file_exists($zipalignPath)) {
            $missing[] = 'constructor_zipalign_missing';
        }
        if ($apksignerPath === '' || ! file_exists($apksignerPath)) {
            $missing[] = 'constructor_apksigner_missing';
        }
        if ($keystorePath === '' || ! file_exists($keystorePath)) {
            $missing[] = 'constructor_keystore_missing';
        }
        if ($keystorePassword === '' || $keyAlias === '') {
            $missing[] = 'constructor_signing_credentials_missing';
        }
        if (! is_file($sourceApkPath)) {
            $missing[] = 'constructor_template_apk_missing';
        }

        if ($missing !== []) {
            return [
                'success' => false,
                'errors' => $missing,
            ];
        }

        $frameworkDir = $this->prepareFrameworkDir();
        $baseDir = storage_path('app/watchface-constructor/compiler');
        if (! is_dir($baseDir) && ! @mkdir($baseDir, 0775, true) && ! is_dir($baseDir)) {
            return [
                'success' => false,
                'errors' => ['constructor_workdir_failed'],
            ];
        }

        $workDir = $baseDir.'/'.date('Ymd_His').'_'.substr(sha1((string) random_int(1, PHP_INT_MAX)), 0, 8);
        $decodedDir = $workDir.'/decoded';
        $unsignedApk = $workDir.'/unsigned.apk';
        $alignedApk = $workDir.'/aligned.apk';
        $signedApk = $workDir.'/signed.apk';

        if (! @mkdir($decodedDir, 0755, true) && ! is_dir($decodedDir)) {
            return [
                'success' => false,
                'errors' => ['constructor_workdir_failed'],
            ];
        }

        try {
            $decode = $this->runProcess([
                'java',
                '-jar',
                $apktoolJar,
                'd',
                '-p',
                $frameworkDir,
                '-f',
                '-o',
                $decodedDir,
                $sourceApkPath,
            ]);
            if (! $decode['success']) {
                return [
                    'success' => false,
                    'errors' => ['constructor_decode_failed', $decode['output']],
                ];
            }

            $apply = $this->applyDesignToDecodedProject($decodedDir, $design, $watchfaceName);
            if (! $apply['success']) {
                return $apply;
            }

            $build = $this->runProcess([
                'java',
                '-jar',
                $apktoolJar,
                'b',
                '-p',
                $frameworkDir,
                '-f',
                '-o',
                $unsignedApk,
                $decodedDir,
            ]);
            if (! $build['success']) {
                return [
                    'success' => false,
                    'errors' => ['constructor_build_failed', $build['output']],
                ];
            }

            $align = $this->runProcess([
                $zipalignPath,
                '-f',
                '-v',
                '4',
                $unsignedApk,
                $alignedApk,
            ]);
            if (! $align['success']) {
                return [
                    'success' => false,
                    'errors' => ['constructor_zipalign_failed', $align['output']],
                ];
            }

            $sign = $this->runProcess([
                $apksignerPath,
                'sign',
                '--v1-signing-enabled',
                'true',
                '--v2-signing-enabled',
                'true',
                '--v3-signing-enabled',
                'false',
                '--min-sdk-version',
                '21',
                '--ks',
                $keystorePath,
                '--ks-key-alias',
                $keyAlias,
                '--ks-pass',
                'pass:'.$keystorePassword,
                '--key-pass',
                'pass:'.($keyPassword !== '' ? $keyPassword : $keystorePassword),
                '--out',
                $signedApk,
                $alignedApk,
            ]);
            if (! $sign['success']) {
                return [
                    'success' => false,
                    'errors' => ['constructor_sign_failed', $sign['output']],
                ];
            }

            return [
                'success' => true,
                'apk_path' => $signedApk,
                'used_resources' => $apply['used_resources'] ?? [],
            ];
        } finally {
            if (is_file($signedApk)) {
                // Оставляем итоговый артефакт, но удаляем промежуточные директории.
                $this->cleanupDir($decodedDir);
                @unlink($unsignedApk);
                @unlink($alignedApk);
            } else {
                $this->cleanupDir($workDir);
            }
        }
    }

    private function applyDesignToDecodedProject(string $decodedDir, array $design, string $watchfaceName): array
    {
        $drawableDir = $decodedDir.'/res/drawable';
        $rawDir = $decodedDir.'/res/raw';
        if (! is_dir($drawableDir) && ! @mkdir($drawableDir, 0755, true) && ! is_dir($drawableDir)) {
            return ['success' => false, 'errors' => ['constructor_drawable_dir_failed']];
        }
        if (! is_dir($rawDir) && ! @mkdir($rawDir, 0755, true) && ! is_dir($rawDir)) {
            return ['success' => false, 'errors' => ['constructor_raw_dir_failed']];
        }

        $resourceCollector = [];
        $watchfaceXml = $this->buildWatchfaceXml($design, $resourceCollector);

        $watchfaceFiles = glob($rawDir.'/watchface*.xml') ?: [];
        if ($watchfaceFiles === []) {
            $watchfaceFiles = [$rawDir.'/watchface.xml'];
        }
        foreach ($watchfaceFiles as $file) {
            if (@file_put_contents($file, $watchfaceXml) === false) {
                return ['success' => false, 'errors' => ['constructor_watchface_xml_write_failed']];
            }
        }

        // WFF-валидатор принимает bitmap-ассеты (PNG), не Android vector XML.
        // Классические WFF-пакеты кладут их в drawable-nodpi.
        $nodpiDir = $decodedDir.'/res/drawable-nodpi';
        if (! is_dir($nodpiDir) && ! @mkdir($nodpiDir, 0755, true) && ! is_dir($nodpiDir)) {
            return ['success' => false, 'errors' => ['constructor_drawable_dir_failed']];
        }

        $updatedResources = [];
        foreach ($resourceCollector as $item) {
            $resourceName = $item['resource'] ?? '';
            if ($resourceName === '') {
                continue;
            }
            if (isset($item['generate']) && is_array($item['generate'])) {
                $saved = $this->saveGeneratedStyleIcon($nodpiDir, $resourceName, $item['generate']);
                if (! $saved) {
                    return ['success' => false, 'errors' => ['constructor_style_icon_failed', $resourceName]];
                }
                $updatedResources[] = $resourceName;

                continue;
            }
            $sourceUrl = $item['url'] ?? '';
            if ($sourceUrl === '') {
                continue;
            }
            $role = (string) ($item['role'] ?? 'generic');
            $fillTint = is_array($item['fill_tint'] ?? null) ? $item['fill_tint'] : null;
            $saved = $this->saveDrawableFromUrl($nodpiDir, $resourceName, $sourceUrl, $role, $fillTint);
            if (! $saved['success']) {
                return ['success' => false, 'errors' => ['constructor_resource_download_failed', $sourceUrl]];
            }
            $updatedResources[] = $resourceName;
        }

        $hands = $this->ensureDefaultHandDrawables($nodpiDir, $design);
        if (! $hands['success']) {
            return $hands;
        }

        $icons = $this->ensureIconDrawables($nodpiDir, $design);
        if (! $icons['success']) {
            return $icons;
        }

        $this->ensureBackgroundStyleStrings($decodedDir, $design);
        $this->ensureIndicesStyleStrings($decodedDir, $design);
        $this->ensureHandsStyleStrings($decodedDir, $design);
        $this->ensureComplicationDataStrings($decodedDir, $design);
        $this->ensureWatchFaceInfoEditable($decodedDir, $design);
        $fonts = $this->ensureDigitalTimeFonts($decodedDir, $design);
        if (! $fonts['success']) {
            return $fonts;
        }
        $this->updateManifestLabel($decodedDir.'/AndroidManifest.xml', $watchfaceName);

        return [
            'success' => true,
            'used_resources' => array_values(array_unique(array_merge(
                $updatedResources,
                $hands['resources'] ?? [],
                $icons['resources'] ?? [],
                $fonts['resources'] ?? []
            ))),
        ];
    }

    private function buildWatchfaceXml(array $design, array &$resourceCollector): string
    {
        $layerOrder = is_array($design['layerOrder'] ?? null) ? $design['layerOrder'] : [];
        $backgrounds = $this->indexById($design['backgrounds'] ?? []);
        $indicesLayers = $this->indexById($design['indicesLayers'] ?? []);
        $progressBars = $this->indexById($design['progressBars'] ?? []);
        $shapes = $this->indexById($design['shapes'] ?? []);
        $icons = $this->indexById($design['icons'] ?? []);
        $complications = $this->indexById($design['complications'] ?? []);
        $hourHands = $this->indexById($design['handHours'] ?? []);
        $minuteHands = $this->indexById($design['handMinutes'] ?? []);
        $secondHands = $this->indexById($design['handSeconds'] ?? []);
        $otherHands = $this->indexById($design['handOthers'] ?? []);
        $widgets = $this->indexById($design['widgets'] ?? []);
        // z-order слоёв фиксируется корзинами при сборке Scene (не layerOrder).
        $layerOrder = $this->layerOrderWithShapesUnderBackground($layerOrder, $backgrounds, $shapes, $icons);
        $handsSecondMotion = $this->normalizeHandsSecondMotion(
            (string) ($design['handsSecondMotion'] ?? 'sweep')
        );
        $styleOptions = $this->normalizeBackgroundStyleOptions($design['backgroundStyleOptions'] ?? []);
        $defaultStyleId = trim((string) ($design['defaultBackgroundStyleId'] ?? ''));
        $defaultStyleIndex = 0;
        if ($styleOptions !== []) {
            foreach ($styleOptions as $i => $opt) {
                if (($opt['id'] ?? '') === $defaultStyleId) {
                    $defaultStyleIndex = $i;
                    break;
                }
            }
        }

        $indicesStyleOptions = $this->normalizeIndicesStyleOptions($design['indicesStyleOptions'] ?? []);
        $defaultIndicesStyleId = trim((string) ($design['defaultIndicesStyleId'] ?? ''));
        $defaultIndicesStyleIndex = 0;
        if ($indicesStyleOptions !== []) {
            foreach ($indicesStyleOptions as $i => $opt) {
                if (($opt['id'] ?? '') === $defaultIndicesStyleId) {
                    $defaultIndicesStyleIndex = $i;
                    break;
                }
            }
        }

        $handsStyleOptions = $this->normalizeHandsStyleOptions($design['handsStyleOptions'] ?? []);
        $defaultHandsStyleId = trim((string) ($design['defaultHandsStyleId'] ?? ''));
        $defaultHandsStyleIndex = 0;
        if ($handsStyleOptions !== []) {
            foreach ($handsStyleOptions as $i => $opt) {
                if (($opt['id'] ?? '') === $defaultHandsStyleId) {
                    $defaultHandsStyleIndex = $i;
                    break;
                }
            }
        }
        $handsStylesActive = $handsStyleOptions !== [];

        // Корзины слоёв (z-order снизу вверх):
        // bg → shapes → progress → complications → icons → text → indices → date → time → hands
        $bucket = [
            'bg' => [],
            'shapes' => [],
            'progress' => [],
            'complications' => [],
            'icons' => [],
            'text' => [],
            'indices' => [],
            'date' => [],
            'time' => [],
            'hands' => [],
        ];
        $push = function (string $key, string $xml) use (&$bucket): void {
            if ($xml !== '' && isset($bucket[$key])) {
                $bucket[$key][] = $xml;
            }
        };
        $widgetBucket = function (array $widget): string {
            $type = strtolower(trim((string) ($widget['type'] ?? 'time')));
            if (in_array($type, ['text', 'label'], true)) {
                return 'text';
            }
            if ($type === 'date') {
                return 'date';
            }

            return 'time';
        };
        $slotId = 1;
        $analogInners = [];
        $backgroundStylesEmitted = false;
        $indicesStylesEmitted = false;

        $flushAnalog = function () use (
            &$bucket,
            &$analogInners,
            $handsStyleOptions,
            &$resourceCollector
        ): void {
            if ($handsStyleOptions !== []) {
                $xml = $this->buildHandsStylesAnalogXml($handsStyleOptions, $resourceCollector);
                if ($xml !== '') {
                    $bucket['hands'][] = $xml;
                }
                $analogInners = [];

                return;
            }
            if ($analogInners === []) {
                return;
            }
            $bucket['hands'][] = '<AnalogClock x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'">'
                .implode('', $analogInners)
                .'</AnalogClock>';
            $analogInners = [];
        };

        foreach ($layerOrder as $layerId) {
            if (isset($backgrounds[$layerId])) {
                if ($styleOptions !== [] && ! $backgroundStylesEmitted) {
                    $xml = $this->buildBackgroundStylesSceneXml(
                        $styleOptions,
                        $backgrounds[$layerId],
                        $resourceCollector
                    );
                    $backgroundStylesEmitted = true;
                } else {
                    $xml = $this->buildBackgroundXml($backgrounds[$layerId], $resourceCollector);
                }
                $push('bg', $xml);

                continue;
            }
            if (isset($indicesLayers[$layerId])) {
                if ($indicesStyleOptions !== []) {
                    if ($indicesStylesEmitted) {
                        continue;
                    }
                    $xml = $this->buildIndicesStylesSceneXml($indicesStyleOptions, $resourceCollector);
                    $indicesStylesEmitted = true;
                } else {
                    $xml = $this->buildIndicesXml($indicesLayers[$layerId], $resourceCollector);
                }
                $push('indices', $xml);

                continue;
            }
            if (isset($progressBars[$layerId])) {
                $push('progress', $this->buildProgressBarXml($progressBars[$layerId], $resourceCollector));

                continue;
            }
            if (isset($shapes[$layerId])) {
                $push('shapes', $this->buildShapeXml($shapes[$layerId], $resourceCollector));

                continue;
            }
            if (isset($icons[$layerId])) {
                $push('icons', $this->buildIconXml($icons[$layerId], $resourceCollector));

                continue;
            }
            if (isset($hourHands[$layerId])) {
                if ($handsStylesActive) {
                    continue;
                }
                $inner = $this->buildHourHandInner($hourHands[$layerId], $resourceCollector);
                if ($inner !== '') {
                    $analogInners[] = $inner;
                }

                continue;
            }
            if (isset($minuteHands[$layerId])) {
                if ($handsStylesActive) {
                    continue;
                }
                $inner = $this->buildMinuteHandInner($minuteHands[$layerId], $resourceCollector);
                if ($inner !== '') {
                    $analogInners[] = $inner;
                }

                continue;
            }
            if (isset($secondHands[$layerId])) {
                if ($handsStylesActive) {
                    continue;
                }
                if ($handsSecondMotion !== 'off') {
                    $inner = $this->buildSecondHandInner($secondHands[$layerId], $handsSecondMotion, $resourceCollector);
                    if ($inner !== '') {
                        $analogInners[] = $inner;
                    }
                }

                continue;
            }
            if (isset($otherHands[$layerId])) {
                $push('hands', $this->buildOtherHandXml($otherHands[$layerId], $resourceCollector));

                continue;
            }
            if (isset($complications[$layerId])) {
                $xml = $this->buildShortTextComplicationXml($complications[$layerId], $slotId, $resourceCollector);
                if ($xml !== '') {
                    $push('complications', $xml);
                    $slotId++;
                }

                continue;
            }
            if (isset($widgets[$layerId])) {
                $xml = $this->buildWidgetXml($widgets[$layerId], $slotId, $resourceCollector);
                if ($xml !== '') {
                    $push($widgetBucket($widgets[$layerId]), $xml);
                    $slotId++;
                }
            }
        }

        if (! $handsStylesActive && $handsSecondMotion !== 'off' && $secondHands !== []) {
            $already = false;
            foreach ($layerOrder as $lid) {
                if (isset($secondHands[$lid])) {
                    $already = true;
                    break;
                }
            }
            if (! $already) {
                foreach ($secondHands as $hand) {
                    $inner = $this->buildSecondHandInner($hand, $handsSecondMotion, $resourceCollector);
                    if ($inner !== '') {
                        $analogInners[] = $inner;
                    }
                }
            }
        }

        if ($otherHands !== []) {
            $emitted = [];
            foreach ($layerOrder as $lid) {
                if (isset($otherHands[$lid])) {
                    $emitted[$lid] = true;
                }
            }
            foreach ($otherHands as $hid => $hand) {
                if (isset($emitted[$hid])) {
                    continue;
                }
                $push('hands', $this->buildOtherHandXml($hand, $resourceCollector));
            }
        }

        if ($progressBars !== []) {
            $emitted = [];
            foreach ($layerOrder as $lid) {
                if (isset($progressBars[$lid])) {
                    $emitted[$lid] = true;
                }
            }
            foreach ($progressBars as $pid => $bar) {
                if (isset($emitted[$pid])) {
                    continue;
                }
                $push('progress', $this->buildProgressBarXml($bar, $resourceCollector));
            }
        }

        if ($shapes !== []) {
            $emitted = [];
            foreach ($layerOrder as $lid) {
                if (isset($shapes[$lid])) {
                    $emitted[$lid] = true;
                }
            }
            foreach ($shapes as $sid => $shape) {
                if (isset($emitted[$sid])) {
                    continue;
                }
                $push('shapes', $this->buildShapeXml($shape, $resourceCollector));
            }
        }

        if ($icons !== []) {
            $emitted = [];
            foreach ($layerOrder as $lid) {
                if (isset($icons[$lid])) {
                    $emitted[$lid] = true;
                }
            }
            foreach ($icons as $iid => $icon) {
                if (isset($emitted[$iid])) {
                    continue;
                }
                $push('icons', $this->buildIconXml($icon, $resourceCollector));
            }
        }

        if ($complications !== []) {
            $emitted = [];
            foreach ($layerOrder as $lid) {
                if (isset($complications[$lid])) {
                    $emitted[$lid] = true;
                }
            }
            foreach ($complications as $cid => $comp) {
                if (isset($emitted[$cid])) {
                    continue;
                }
                $xml = $this->buildShortTextComplicationXml($comp, $slotId, $resourceCollector);
                if ($xml !== '') {
                    $push('complications', $xml);
                    $slotId++;
                }
            }
        }

        if ($widgets !== []) {
            $emitted = [];
            foreach ($layerOrder as $lid) {
                if (isset($widgets[$lid])) {
                    $emitted[$lid] = true;
                }
            }
            foreach ($widgets as $wid => $widget) {
                if (isset($emitted[$wid])) {
                    continue;
                }
                $xml = $this->buildWidgetXml($widget, $slotId, $resourceCollector);
                if ($xml !== '') {
                    $push($widgetBucket($widget), $xml);
                    $slotId++;
                }
            }
        }

        if ($indicesStyleOptions !== [] && ! $indicesStylesEmitted) {
            $push('indices', $this->buildIndicesStylesSceneXml($indicesStyleOptions, $resourceCollector));
        }

        $flushAnalog();

        $belowComp = array_merge($bucket['bg'], $bucket['shapes'], $bucket['progress']);
        $aboveComp = array_merge(
            $bucket['icons'],
            $bucket['text'],
            $bucket['indices'],
            $bucket['date'],
            $bucket['time']
        );
        $complicationElements = $bucket['complications'];
        $handElements = $bucket['hands'];

        if ($belowComp === [] && $aboveComp === [] && $complicationElements === [] && $handElements === []) {
            $belowComp[] = '<PartDraw x="0" y="0" width="450" height="450"><Rectangle x="0" y="0" width="450" height="450"><Fill color="#ff000000"/></Rectangle></PartDraw>';
        }

        $configParts = [];
        if ($styleOptions !== []) {
            $configParts[] = $this->buildBackgroundListConfigurationXml($styleOptions, $defaultStyleIndex, $resourceCollector);
        }
        if ($indicesStyleOptions !== []) {
            $configParts[] = $this->buildIndicesListConfigurationXml($indicesStyleOptions, $defaultIndicesStyleIndex, $resourceCollector);
        }
        if ($handsStyleOptions !== []) {
            $configParts[] = $this->buildHandsListConfigurationXml($handsStyleOptions, $defaultHandsStyleIndex, $resourceCollector);
        }
        $userConfig = $configParts === []
            ? ''
            : '  <UserConfigurations>'."\n"
                .implode('', $configParts)
                .'  </UserConfigurations>'."\n";

        $aodDesign = $this->materializeAodDesign($design);
        $aodOpr = $this->calculateAodOnPixelRatio($aodDesign);
        if ($aodOpr > 15.0) {
            throw new \RuntimeException(
                'Яркость AOD ≈ '.round($aodOpr, 1).'% превышает лимит Wear OS 15% (WO-P7). '
                .'Уменьшите светлые элементы в режиме AOD.'
            );
        }

        $aodElements = $this->buildSceneElementsList($aodDesign, $resourceCollector, [
            'force_black_background' => true,
            'no_seconds' => true,
            'no_shapes' => true,
            'no_complications' => true,
            'no_background_styles' => true,
            'no_indices_styles' => true,
        ]);
        if ($aodElements === []) {
            $aodElements[] = '<PartDraw x="0" y="0" width="450" height="450"><Rectangle x="0" y="0" width="450" height="450"><Fill color="#ff000000"/></Rectangle></PartDraw>';
        }

        // Scene: base (до усложнений) → ComplicationSlot → mid → hands → AOD
        $interactiveGroup = '<Group name="ctor_interactive" x="0" y="0" width="450" height="450">'
            .'<Variant mode="AMBIENT" target="alpha" value="0"/>'
            .implode('', $belowComp)
            .'</Group>';
        $midGroup = $aboveComp === []
            ? ''
            : '<Group name="ctor_mid" x="0" y="0" width="450" height="450">'
                .'<Variant mode="AMBIENT" target="alpha" value="0"/>'
                .implode('', $aboveComp)
                .'</Group>';
        $handsGroup = $handElements === []
            ? ''
            : '<Group name="ctor_hands" x="0" y="0" width="450" height="450">'
                .'<Variant mode="AMBIENT" target="alpha" value="0"/>'
                .implode('', $handElements)
                .'</Group>';
        $ambientGroup = '<Group name="ctor_ambient" x="0" y="0" width="450" height="450" alpha="0">'
            .'<Variant mode="AMBIENT" target="alpha" value="255"/>'
            .implode('', $aodElements)
            .'</Group>';

        $sceneChildren = [];
        $sceneChildren[] = '    '.$interactiveGroup;
        foreach ($complicationElements as $slotXml) {
            $sceneChildren[] = '    '.$slotXml;
        }
        if ($midGroup !== '') {
            $sceneChildren[] = '    '.$midGroup;
        }
        if ($handsGroup !== '') {
            $sceneChildren[] = '    '.$handsGroup;
        }
        $sceneChildren[] = '    '.$ambientGroup;

        return '<?xml version="1.0" encoding="utf-8"?>'."\n"
            .'<WatchFace width="450" height="450">'."\n"
            .'  <Metadata key="CLOCK_TYPE" value="ANALOG"/>'."\n"
            .$userConfig
            .'  <Scene backgroundColor="#ff000000">'."\n"
            .implode("\n", $sceneChildren)."\n"
            .'  </Scene>'."\n"
            .'</WatchFace>'."\n";
    }

    /**
     * Собирает список XML-элементов сцены из дизайна (без обёртки WatchFace/Scene).
     *
     * @param  array<string,mixed>  $design
     * @param  array<int,array<string,mixed>>  $resourceCollector
     * @param  array<string,bool>  $options
     * @return list<string>
     */
    private function buildSceneElementsList(array $design, array &$resourceCollector, array $options = []): array
    {
        // Переиспользуем основную сборку через временный XML и вырезку — слишком хрупко.
        // Дублируем ключевую логику buildWatchfaceXml для AOD-подмножества.
        $layerOrder = is_array($design['layerOrder'] ?? null) ? $design['layerOrder'] : [];
        $backgrounds = $this->indexById($design['backgrounds'] ?? []);
        $indicesLayers = $this->indexById($design['indicesLayers'] ?? []);
        $progressBars = $this->indexById($design['progressBars'] ?? []);
        $shapes = ! empty($options['no_shapes']) ? [] : $this->indexById($design['shapes'] ?? []);
        $icons = $this->indexById($design['icons'] ?? []);
        $complications = ! empty($options['no_complications']) ? [] : $this->indexById($design['complications'] ?? []);
        $hourHands = $this->indexById($design['handHours'] ?? []);
        $minuteHands = $this->indexById($design['handMinutes'] ?? []);
        $secondHands = ! empty($options['no_seconds']) ? [] : $this->indexById($design['handSeconds'] ?? []);
        $otherHands = $this->indexById($design['handOthers'] ?? []);
        $widgets = $this->indexById($design['widgets'] ?? []);
        $layerOrder = $this->layerOrderWithShapesUnderBackground($layerOrder, $backgrounds, $shapes, $icons);
        $handsSecondMotion = ! empty($options['no_seconds'])
            ? 'off'
            : $this->normalizeHandsSecondMotion((string) ($design['handsSecondMotion'] ?? 'sweep'));

        $elements = [];
        $slotId = 100;
        $analogInners = [];
        $flushAnalog = function () use (&$elements, &$analogInners): void {
            if ($analogInners === []) {
                return;
            }
            $elements[] = '<AnalogClock x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'">'
                .implode('', $analogInners)
                .'</AnalogClock>';
            $analogInners = [];
        };

        if (! empty($options['force_black_background'])) {
            $elements[] = '<PartDraw x="0" y="0" width="450" height="450" name="ctor_aod_bg">'
                .'<Rectangle x="0" y="0" width="450" height="450"><Fill color="#ff000000"/></Rectangle>'
                .'</PartDraw>';
        }

        foreach ($layerOrder as $layerId) {
            if (isset($backgrounds[$layerId])) {
                if (! empty($options['force_black_background'])) {
                    continue;
                }
                $xml = $this->buildBackgroundXml($backgrounds[$layerId], $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                }

                continue;
            }
            if (isset($indicesLayers[$layerId])) {
                $xml = $this->buildIndicesXml($indicesLayers[$layerId], $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                }

                continue;
            }
            if (isset($progressBars[$layerId])) {
                $xml = $this->buildProgressBarXml($progressBars[$layerId], $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                }

                continue;
            }
            if (isset($shapes[$layerId])) {
                $xml = $this->buildShapeXml($shapes[$layerId], $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                }

                continue;
            }
            if (isset($icons[$layerId])) {
                $xml = $this->buildIconXml($icons[$layerId], $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                }

                continue;
            }
            if (isset($hourHands[$layerId])) {
                $inner = $this->buildHourHandInner($hourHands[$layerId], $resourceCollector);
                if ($inner !== '') {
                    $analogInners[] = $inner;
                }

                continue;
            }
            if (isset($minuteHands[$layerId])) {
                $inner = $this->buildMinuteHandInner($minuteHands[$layerId], $resourceCollector);
                if ($inner !== '') {
                    $analogInners[] = $inner;
                }

                continue;
            }
            if (isset($secondHands[$layerId])) {
                if ($handsSecondMotion !== 'off') {
                    $inner = $this->buildSecondHandInner($secondHands[$layerId], $handsSecondMotion, $resourceCollector);
                    if ($inner !== '') {
                        $analogInners[] = $inner;
                    }
                }

                continue;
            }
            if (isset($otherHands[$layerId])) {
                $xml = $this->buildOtherHandXml($otherHands[$layerId], $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                }

                continue;
            }
            if (isset($complications[$layerId])) {
                $xml = $this->buildShortTextComplicationXml($complications[$layerId], $slotId, $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                    $slotId++;
                }

                continue;
            }
            if (isset($widgets[$layerId])) {
                $widget = $widgets[$layerId];
                if (! empty($options['no_seconds']) && is_array($widget)) {
                    $tf = strtolower(trim((string) ($widget['timeFormat'] ?? 'hh_mm')));
                    if ($tf === 'hh_mm_ss') {
                        $widget['timeFormat'] = 'hh_mm';
                    }
                }
                $xml = $this->buildWidgetXml($widget, $slotId, $resourceCollector);
                if ($xml !== '') {
                    $elements[] = $xml;
                    $slotId++;
                }
            }
        }

        foreach ($progressBars as $pid => $bar) {
            if (in_array($pid, $layerOrder, true)) {
                continue;
            }
            $xml = $this->buildProgressBarXml($bar, $resourceCollector);
            if ($xml !== '') {
                $elements[] = $xml;
            }
        }
        foreach ($icons as $iid => $icon) {
            if (in_array($iid, $layerOrder, true)) {
                continue;
            }
            $xml = $this->buildIconXml($icon, $resourceCollector);
            if ($xml !== '') {
                $elements[] = $xml;
            }
        }
        foreach ($otherHands as $hid => $hand) {
            if (in_array($hid, $layerOrder, true)) {
                continue;
            }
            $xml = $this->buildOtherHandXml($hand, $resourceCollector);
            if ($xml !== '') {
                $elements[] = $xml;
            }
        }
        foreach ($widgets as $wid => $widget) {
            if (in_array($wid, $layerOrder, true)) {
                continue;
            }
            if (! empty($options['no_seconds']) && is_array($widget)) {
                $tf = strtolower(trim((string) ($widget['timeFormat'] ?? 'hh_mm')));
                if ($tf === 'hh_mm_ss') {
                    $widget['timeFormat'] = 'hh_mm';
                }
            }
            $xml = $this->buildWidgetXml($widget, $slotId, $resourceCollector);
            if ($xml !== '') {
                $elements[] = $xml;
                $slotId++;
            }
        }

        $flushAnalog();

        return $elements;
    }

    /**
     * @param  array<string,mixed>  $design
     * @return array<string,mixed>
     */
    private function materializeAodDesign(array $design): array
    {
        $aod = is_array($design['aod'] ?? null) ? $design['aod'] : [];
        $widgets = is_array($aod['widgets'] ?? null) ? $aod['widgets'] : [];
        foreach ($widgets as &$w) {
            if (! is_array($w)) {
                continue;
            }
            if (($w['type'] ?? '') === 'time' && ($w['timeFormat'] ?? '') === 'hh_mm_ss') {
                $w['timeFormat'] = 'hh_mm';
            }
        }
        unset($w);

        return [
            'layerOrder' => is_array($aod['layerOrder'] ?? null) ? $aod['layerOrder'] : [],
            'backgrounds' => [[
                'id' => 'image_0',
                'enabled' => true,
                'value' => '#000000',
                'fillType' => 'color',
                'opacity' => 100,
                'customImageUrl' => '',
            ]],
            'indicesLayers' => is_array($aod['indicesLayers'] ?? null) ? $aod['indicesLayers'] : [],
            'progressBars' => is_array($aod['progressBars'] ?? null) ? $aod['progressBars'] : [],
            'shapes' => [],
            'icons' => is_array($aod['icons'] ?? null) ? $aod['icons'] : [],
            'complications' => [],
            'handHours' => is_array($aod['handHours'] ?? null) ? $aod['handHours'] : [],
            'handMinutes' => is_array($aod['handMinutes'] ?? null) ? $aod['handMinutes'] : [],
            'handSeconds' => [],
            'handOthers' => is_array($aod['handOthers'] ?? null) ? $aod['handOthers'] : [],
            'handsSecondMotion' => 'off',
            'handsEditMode' => (string) ($aod['handsEditMode'] ?? 'set'),
            'handsSetPreset' => (string) ($aod['handsSetPreset'] ?? 'minimal'),
            'handsSetPosition' => is_array($aod['handsSetPosition'] ?? null)
                ? $aod['handsSetPosition']
                : ['x' => 225, 'y' => 225],
            'widgets' => $widgets,
            'backgroundStyleOptions' => [],
            'indicesStyleOptions' => [],
        ];
    }

    /**
     * On-pixel ratio AOD (%): белый непрозрачный = 100, чёрный = 0.
     *
     * @param  array<string,mixed>  $aodDesign
     */
    public function calculateAodOnPixelRatio(array $aodDesign): float
    {
        try {
            $png = $this->renderPreviewPng($aodDesign, self::CANVAS_SIZE);
        } catch (\Throwable) {
            return $this->estimateAodOnPixelRatio($aodDesign);
        }
        if ($png === null || $png === '') {
            return $this->estimateAodOnPixelRatio($aodDesign);
        }
        $img = @imagecreatefromstring($png);
        if ($img === false) {
            return $this->estimateAodOnPixelRatio($aodDesign);
        }
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 1 || $h < 1) {
            imagedestroy($img);

            return 0.0;
        }
        $sum = 0.0;
        $n = $w * $h;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($img, $x, $y);
                $a = ($rgba & 0x7F000000) >> 24; // GD alpha 0=opaque .. 127=transparent
                $opacity = 1.0 - ($a / 127.0);
                $r = (($rgba >> 16) & 0xFF) / 255.0;
                $g = (($rgba >> 8) & 0xFF) / 255.0;
                $b = ($rgba & 0xFF) / 255.0;
                $sum += (($r + $g + $b) / 3.0) * $opacity;
            }
        }
        imagedestroy($img);

        return ($sum / $n) * 100.0;
    }

    /**
     * @param  array<string,mixed>  $aodDesign
     */
    private function estimateAodOnPixelRatio(array $aodDesign): float
    {
        $sum = 0.0;
        $add = function (float $area, string $hex, float $opacityPct) use (&$sum): void {
            $raw = ltrim(trim($hex), '#');
            if (strlen($raw) === 8) {
                $raw = substr($raw, 2);
            }
            if (strlen($raw) !== 6 || ! ctype_xdigit($raw)) {
                $raw = 'ffffff';
            }
            $r = hexdec(substr($raw, 0, 2)) / 255.0;
            $g = hexdec(substr($raw, 2, 2)) / 255.0;
            $b = hexdec(substr($raw, 4, 2)) / 255.0;
            $op = max(0.0, min(100.0, $opacityPct)) / 100.0;
            $sum += $area * (($r + $g + $b) / 3.0) * $op;
        };
        foreach ($aodDesign['indicesLayers'] ?? [] as $layer) {
            if (! is_array($layer) || ! (bool) ($layer['enabled'] ?? false)) {
                continue;
            }
            $style = strtolower((string) ($layer['style'] ?? 'dots'));
            $area = match ($style) {
                'bars' => 0.04,
                'ticks' => 0.025,
                default => 0.015,
            };
            $add($area, (string) ($layer['color'] ?? '#ffffff'), (float) ($layer['opacity'] ?? 100));
        }
        foreach ($aodDesign['progressBars'] ?? [] as $bar) {
            if (! is_array($bar) || ! (bool) ($bar['enabled'] ?? false)) {
                continue;
            }
            $add(0.035, (string) ($bar['color'] ?? '#ffffff'), (float) ($bar['opacity'] ?? 100));
            $add(0.02, (string) ($bar['trackColor'] ?? '#333333'), (float) ($bar['trackOpacity'] ?? 40));
        }
        foreach ($aodDesign['icons'] ?? [] as $icon) {
            if (! is_array($icon) || ! (bool) ($icon['enabled'] ?? false)) {
                continue;
            }
            $sz = max(1.0, min(50.0, (float) ($icon['size'] ?? 14))) / 100.0;
            $add($sz * $sz * 0.55, (string) ($icon['color'] ?? '#ffffff'), (float) ($icon['opacity'] ?? 100));
        }
        foreach (array_merge($aodDesign['handHours'] ?? [], $aodDesign['handMinutes'] ?? []) as $hand) {
            if (! is_array($hand) || ! (bool) ($hand['enabled'] ?? false)) {
                continue;
            }
            $len = max(1.0, min(150.0, (float) ($hand['length'] ?? 100))) / 100.0;
            $th = max(40.0, min(200.0, (float) ($hand['thickness'] ?? 100))) / 100.0;
            $add(0.012 * $len * $th, (string) ($hand['color'] ?? '#ffffff'), (float) ($hand['opacity'] ?? 100));
        }
        foreach ($aodDesign['handOthers'] ?? [] as $hand) {
            if (! is_array($hand) || ! (bool) ($hand['enabled'] ?? false)) {
                continue;
            }
            $len = max(1.0, min(150.0, (float) ($hand['length'] ?? 100))) / 100.0;
            $th = max(40.0, min(200.0, (float) ($hand['thickness'] ?? 100))) / 100.0;
            $add(0.01 * $len * $th, (string) ($hand['color'] ?? '#ffffff'), (float) ($hand['opacity'] ?? 100));
        }
        foreach ($aodDesign['widgets'] ?? [] as $w) {
            if (! is_array($w) || ! (bool) ($w['enabled'] ?? false)) {
                continue;
            }
            $size = max(50.0, min(500.0, (float) ($w['fontSize'] ?? 100))) / 100.0;
            $type = (string) ($w['type'] ?? 'time');
            $area = match ($type) {
                'date' => 0.025 * $size,
                'text', 'label' => 0.02 * $size,
                default => 0.035 * $size,
            };
            $add($area, (string) ($w['color'] ?? '#ffffff'), (float) ($w['opacity'] ?? 100));
        }

        return max(0.0, min(100.0, $sum * 100.0));
    }

    /**
     * @return list<array{id:string,type:string,colors:list<string>,angle:float,imageUrl:string}>
     */
    private function normalizeBackgroundStyleOptions(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item) || count($out) >= 5) {
                break;
            }
            $type = strtolower(trim((string) ($item['type'] ?? 'color')));
            if (! in_array($type, ['color', 'gradient', 'image'], true)) {
                $type = 'color';
            }
            $colors = [];
            if (is_array($item['colors'] ?? null)) {
                foreach ($item['colors'] as $c) {
                    $c = trim((string) $c);
                    if ($c !== '' && $this->isColorValue($c)) {
                        $colors[] = $c;
                    }
                }
            }
            $imageUrl = trim((string) ($item['imageUrl'] ?? ''));
            if ($type === 'image') {
                if ($imageUrl === '' || ! $this->isDownloadableResourceUrl($imageUrl)) {
                    continue;
                }
            } elseif ($type === 'gradient') {
                if (count($colors) < 2) {
                    continue;
                }
                $colors = array_slice($colors, 0, 4);
            } else {
                if ($colors === []) {
                    $single = trim((string) ($item['value'] ?? ''));
                    if ($this->isColorValue($single)) {
                        $colors = [$single];
                    } else {
                        continue;
                    }
                }
                $colors = [$colors[0]];
                $type = 'color';
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '') {
                $id = 'opt_'.count($out);
            }
            $out[] = [
                'id' => $id,
                'type' => $type,
                'colors' => $colors,
                'angle' => (float) ($item['angle'] ?? 135),
                'imageUrl' => $imageUrl,
            ];
        }

        return $out;
    }

    private function buildBackgroundListConfigurationXml(array $options, int $defaultIndex, array &$resourceCollector): string
    {
        $defaultIndex = max(0, min(count($options) - 1, $defaultIndex));
        $optsXml = '';
        foreach ($options as $i => $opt) {
            $icon = 'ctor_bg_icon_'.$i;
            $resourceCollector[] = [
                'resource' => $icon,
                'generate' => $opt,
            ];
            $optsXml .= '<ListOption id="'.$i.'" displayName="ctor_bg_opt_'.$i.'" screenReaderText="ctor_bg_opt_'.$i.'" icon="'.$icon.'"/>';
        }
        $firstIcon = 'ctor_bg_icon_0';

        return '    <ListConfiguration id="ctor_bg" displayName="Background" screenReaderText="Background" defaultValue="'.$defaultIndex.'" icon="'.$firstIcon.'">'
            .$optsXml
            .'</ListConfiguration>'."\n";
    }

    /**
     * @return list<array{id:string,layers:list<array<string,mixed>>}>
     */
    private function normalizeIndicesStyleOptions(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item) || count($out) >= 5) {
                break;
            }
            $layersRaw = $item['layers'] ?? null;
            if (! is_array($layersRaw) || $layersRaw === []) {
                continue;
            }
            $layers = [];
            foreach ($layersRaw as $layer) {
                if (! is_array($layer) || count($layers) >= 3) {
                    break;
                }
                $style = strtolower(trim((string) ($layer['style'] ?? 'dots')));
                if (! in_array($style, ['dots', 'ticks', 'bars'], true)) {
                    $style = 'dots';
                }
                $color = trim((string) ($layer['color'] ?? '#ffffff'));
                if (! $this->isColorValue($color)) {
                    $color = '#ffffff';
                }
                $layers[] = [
                    'id' => trim((string) ($layer['id'] ?? ('indices_'.count($layers)))),
                    'enabled' => (bool) ($layer['enabled'] ?? true),
                    'color' => $color,
                    'opacity' => (float) ($layer['opacity'] ?? 100),
                    'radius' => (float) ($layer['radius'] ?? 84),
                    'size' => (float) ($layer['size'] ?? 100),
                    'style' => $style,
                    'customImageUrl' => trim((string) ($layer['customImageUrl'] ?? '')),
                    'shadow' => (bool) ($layer['shadow'] ?? false),
                    'position' => [
                        'x' => max(0.0, min((float) self::CANVAS_SIZE, (float) (($layer['position']['x'] ?? self::CANVAS_SIZE / 2)))),
                        'y' => max(0.0, min((float) self::CANVAS_SIZE, (float) (($layer['position']['y'] ?? self::CANVAS_SIZE / 2)))),
                    ],
                ];
            }
            if ($layers === []) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '') {
                $id = 'idxset_'.count($out);
            }
            $out[] = [
                'id' => $id,
                'layers' => $layers,
            ];
        }

        return $out;
    }

    private function buildIndicesListConfigurationXml(array $options, int $defaultIndex, array &$resourceCollector): string
    {
        $defaultIndex = max(0, min(count($options) - 1, $defaultIndex));
        $optsXml = '';
        foreach ($options as $i => $opt) {
            $icon = 'ctor_indices_icon_'.$i;
            $resourceCollector[] = [
                'resource' => $icon,
                'generate' => [
                    'type' => 'indices',
                    'layers' => $opt['layers'] ?? [],
                ],
            ];
            $optsXml .= '<ListOption id="'.$i.'" displayName="ctor_indices_opt_'.$i.'" screenReaderText="ctor_indices_opt_'.$i.'" icon="'.$icon.'"/>';
        }
        $firstIcon = 'ctor_indices_icon_0';

        return '    <ListConfiguration id="ctor_indices" displayName="Indices" screenReaderText="Indices" defaultValue="'.$defaultIndex.'" icon="'.$firstIcon.'">'
            .$optsXml
            .'</ListConfiguration>'."\n";
    }

    private function buildIndicesStylesSceneXml(array $options, array &$resourceCollector): string
    {
        $inner = '';
        foreach ($options as $i => $opt) {
            $parts = [];
            foreach ($opt['layers'] ?? [] as $layer) {
                if (! is_array($layer)) {
                    continue;
                }
                $xml = $this->buildIndicesXml($layer, $resourceCollector);
                if ($xml !== '') {
                    $parts[] = $xml;
                }
            }
            // ListOption в Scene допускает ровно один дочерний элемент (Group|Part*).
            // Слой индексов — это 12 PartDraw, поэтому всегда оборачиваем в Group.
            $content = implode('', $parts);
            $inner .= '<ListOption id="'.$i.'">'
                .'<Group x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE
                .'" name="ctor_idx_opt_'.$i.'" alpha="255">'
                .$content
                .'</Group>'
                .'</ListOption>';
        }
        if ($inner === '') {
            return '';
        }

        return '<Group x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'" name="ctor_indices_group" alpha="255">'
            .'<ListConfiguration id="ctor_indices">'
            .$inner
            .'</ListConfiguration>'
            .'</Group>';
    }

    /**
     * @return list<array{id:string,handHours:list<array<string,mixed>>,handMinutes:list<array<string,mixed>>,handSeconds:list<array<string,mixed>>,handsSetPreset:string,handsSecondMotion:string,handsSetPosition:array<string,float>}>
     */
    private function normalizeHandsStyleOptions(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item) || count($out) >= 4) {
                break;
            }
            $hours = is_array($item['handHours'] ?? null) ? $item['handHours'] : [];
            $minutes = is_array($item['handMinutes'] ?? null) ? $item['handMinutes'] : [];
            $seconds = is_array($item['handSeconds'] ?? null) ? $item['handSeconds'] : [];
            if ($hours === [] && $minutes === [] && $seconds === []) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '') {
                $id = 'handsset_'.count($out);
            }
            $pos = is_array($item['handsSetPosition'] ?? null) ? $item['handsSetPosition'] : [];
            $out[] = [
                'id' => $id,
                'handHours' => $hours,
                'handMinutes' => $minutes,
                'handSeconds' => $seconds,
                'handsSetPreset' => (string) ($item['handsSetPreset'] ?? 'classic'),
                'handsSecondMotion' => (string) ($item['handsSecondMotion'] ?? 'sweep'),
                'handsSetPosition' => [
                    'x' => (float) ($pos['x'] ?? self::CANVAS_SIZE / 2),
                    'y' => (float) ($pos['y'] ?? self::CANVAS_SIZE / 2),
                ],
            ];
        }

        return $out;
    }

    private function buildHandsStyleOptionInners(array $opt, array &$resourceCollector): string
    {
        $motion = $this->normalizeHandsSecondMotion((string) ($opt['handsSecondMotion'] ?? 'sweep'));
        $parts = [];
        $hour = is_array($opt['handHours'][0] ?? null) ? $opt['handHours'][0] : [];
        $minute = is_array($opt['handMinutes'][0] ?? null) ? $opt['handMinutes'][0] : [];
        $second = is_array($opt['handSeconds'][0] ?? null) ? $opt['handSeconds'][0] : [];
        $hourInner = $this->buildHourHandInner($hour, $resourceCollector);
        if ($hourInner !== '') {
            $parts[] = $hourInner;
        }
        $minuteInner = $this->buildMinuteHandInner($minute, $resourceCollector);
        if ($minuteInner !== '') {
            $parts[] = $minuteInner;
        }
        if ($motion !== 'off') {
            $secondInner = $this->buildSecondHandInner($second, $motion, $resourceCollector);
            if ($secondInner !== '') {
                $parts[] = $secondInner;
            }
        }

        return implode('', $parts);
    }

    private function buildHandsStylesAnalogXml(array $options, array &$resourceCollector): string
    {
        $inner = '';
        foreach ($options as $i => $opt) {
            $content = $this->buildHandsStyleOptionInners($opt, $resourceCollector);
            if ($content === '') {
                continue;
            }
            $inner .= '<ListOption id="'.$i.'">'.$content.'</ListOption>';
        }
        if ($inner === '') {
            return '';
        }

        return '<AnalogClock x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'">'
            .'<ListConfiguration id="ctor_hands">'
            .$inner
            .'</ListConfiguration>'
            .'</AnalogClock>';
    }

    private function buildHandsListConfigurationXml(array $options, int $defaultIndex, array &$resourceCollector): string
    {
        $defaultIndex = max(0, min(count($options) - 1, $defaultIndex));
        $optsXml = '';
        foreach ($options as $i => $opt) {
            $icon = 'ctor_hands_icon_'.$i;
            $resourceCollector[] = [
                'resource' => $icon,
                'generate' => [
                    'type' => 'hands',
                    'handHours' => $opt['handHours'] ?? [],
                    'handMinutes' => $opt['handMinutes'] ?? [],
                    'handSeconds' => $opt['handSeconds'] ?? [],
                    'handsSecondMotion' => $opt['handsSecondMotion'] ?? 'sweep',
                ],
            ];
            $optsXml .= '<ListOption id="'.$i.'" displayName="ctor_hands_opt_'.$i.'" screenReaderText="ctor_hands_opt_'.$i.'" icon="'.$icon.'"/>';
        }
        $firstIcon = 'ctor_hands_icon_0';

        return '    <ListConfiguration id="ctor_hands" displayName="Hands" screenReaderText="Hands" defaultValue="'.$defaultIndex.'" icon="'.$firstIcon.'">'
            .$optsXml
            .'</ListConfiguration>'."\n";
    }

    private function buildBackgroundStylesSceneXml(array $options, array $bgLayer, array &$resourceCollector): string
    {
        $opacity = $this->opacityToAlpha((float) ($bgLayer['opacity'] ?? 100));
        $inner = '';
        foreach ($options as $i => $opt) {
            $fill = $this->buildFillPartXml($opt, $opacity, $resourceCollector);
            if ($fill === '') {
                continue;
            }
            $inner .= '<ListOption id="'.$i.'">'.$fill.'</ListOption>';
        }
        if ($inner === '') {
            return $this->buildBackgroundXml($bgLayer, $resourceCollector);
        }

        return '<Group x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'" name="ctor_bg_group" alpha="255">'
            .'<ListConfiguration id="ctor_bg">'
            .$inner
            .'</ListConfiguration>'
            .'</Group>';
    }

    /**
     * @param  array{type:string,colors:list<string>,angle:float,imageUrl:string}  $opt
     */
    private function buildFillPartXml(array $opt, int $opacity, array &$resourceCollector): string
    {
        $type = $opt['type'] ?? 'color';
        if ($type === 'image') {
            $url = trim((string) ($opt['imageUrl'] ?? ''));
            if ($url === '' || ! $this->isDownloadableResourceUrl($url)) {
                return '';
            }
            $resource = 'ctor_bg_'.substr(sha1($url), 0, 10);
            $resourceCollector[] = ['resource' => $resource, 'url' => $url, 'role' => 'background'];

            return '<PartImage x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'" pivotX="0.5" pivotY="0.5" angle="0" alpha="'.$opacity.'"><Image resource="'.$resource.'"/></PartImage>';
        }

        if ($type === 'gradient') {
            $colors = $opt['colors'] ?? [];
            if (count($colors) < 2) {
                return '';
            }
            $norm = [];
            foreach ($colors as $c) {
                $norm[] = $this->normalizeColor((string) $c);
            }
            [$x1, $y1, $x2, $y2] = $this->gradientEndpoints((float) ($opt['angle'] ?? 135));
            $positions = [];
            $n = count($norm);
            for ($i = 0; $i < $n; $i++) {
                $positions[] = $this->fmt($n === 1 ? 0.0 : $i / ($n - 1));
            }

            return '<PartDraw x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'" alpha="'.$opacity.'">'
                .'<Rectangle x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'">'
                .'<Fill color="'.$norm[0].'">'
                .'<LinearGradient startX="'.$x1.'" startY="'.$y1.'" endX="'.$x2.'" endY="'.$y2.'" colors="'.implode(' ', $norm).'" positions="'.implode(' ', $positions).'"/>'
                .'</Fill>'
                .'</Rectangle>'
                .'</PartDraw>';
        }

        $color = $this->normalizeColor((string) (($opt['colors'][0] ?? '#000000')));

        return '<PartDraw x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'" alpha="'.$opacity.'">'
            .'<Rectangle x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'">'
            .'<Fill color="'.$color.'"/>'
            .'</Rectangle>'
            .'</PartDraw>';
    }

    /** @return array{0:int,1:int,2:int,3:int} */
    private function gradientEndpoints(float $angleDeg): array
    {
        $rad = deg2rad($angleDeg);
        $cx = self::CANVAS_SIZE / 2;
        $cy = self::CANVAS_SIZE / 2;
        $len = self::CANVAS_SIZE / 2 * sqrt(2);

        return [
            (int) round($cx - cos($rad) * $len),
            (int) round($cy - sin($rad) * $len),
            (int) round($cx + cos($rad) * $len),
            (int) round($cy + sin($rad) * $len),
        ];
    }

    private function buildBackgroundXml(array $bg, array &$resourceCollector): string
    {
        if (! (bool) ($bg['enabled'] ?? false)) {
            return '';
        }

        $customUrl = trim((string) ($bg['customImageUrl'] ?? ''));
        $value = trim((string) ($bg['value'] ?? ''));
        $opacity = $this->opacityToAlpha((float) ($bg['opacity'] ?? 100));
        $fillType = strtolower(trim((string) ($bg['fillType'] ?? 'color')));

        // Изображение имеет приоритет
        if ($customUrl !== '' && ! $this->isColorValue($customUrl) && $this->isDownloadableResourceUrl($customUrl)) {
            $resource = 'ctor_bg_'.substr(sha1($customUrl), 0, 10);
            $resourceCollector[] = ['resource' => $resource, 'url' => $customUrl, 'role' => 'background'];
            $size = self::CANVAS_SIZE;

            return '<PartImage x="0" y="0" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" angle="0" alpha="'.$opacity.'"><Image resource="'.$resource.'"/></PartImage>';
        }

        // Hex, ошибочно попавший в customImageUrl
        if ($customUrl !== '' && $this->isColorValue($customUrl)) {
            $value = $customUrl;
            $fillType = 'color';
        }

        if ($fillType === 'gradient') {
            $gColors = is_array($bg['gradientColors'] ?? null) ? $bg['gradientColors'] : [];
            $colors = [];
            foreach ($gColors as $c) {
                $c = trim((string) $c);
                if ($c !== '' && $this->isColorValue($c)) {
                    $colors[] = $c;
                }
            }
            if (count($colors) >= 2) {
                return $this->buildFillPartXml([
                    'type' => 'gradient',
                    'colors' => $colors,
                    'angle' => (float) ($bg['gradientAngle'] ?? 135),
                    'imageUrl' => '',
                ], $opacity, $resourceCollector);
            }
        }

        $colorSource = $value;
        if ($colorSource === '' || ! $this->isColorValue($colorSource)) {
            $colorSource = '#000000';
        }

        return $this->buildFillPartXml([
            'type' => 'color',
            'colors' => [$colorSource],
            'angle' => 135,
            'imageUrl' => '',
        ], $opacity, $resourceCollector);
    }

    private function buildProgressBarXml(array $bar, array &$resourceCollector): string
    {
        if (! (bool) ($bar['enabled'] ?? false)) {
            return '';
        }

        $shape = strtolower(trim((string) ($bar['shape'] ?? 'circular')));
        if ($shape !== 'linear') {
            $shape = 'circular';
        }

        $dataType = strtolower(trim((string) ($bar['dataType'] ?? 'steps')));
        if (! in_array($dataType, ['steps', 'battery', 'heart', 'seconds'], true)) {
            $dataType = 'steps';
        }

        $opacity = $this->opacityToAlpha((float) ($bar['opacity'] ?? 100));
        $trackOpacity = $this->opacityToAlpha((float) ($bar['trackOpacity'] ?? 25));
        $color = $this->normalizeColor((string) ($bar['color'] ?? '#3b82f6'));
        $trackColor = $this->normalizeColor((string) ($bar['trackColor'] ?? '#ffffff'));
        $thicknessPct = max(40.0, min(200.0, (float) ($bar['thickness'] ?? 100)));
        $stroke = max(2.0, (self::CANVAS_SIZE * 0.025) * ($thicknessPct / 100.0));
        $cap = (bool) ($bar['roundedCaps'] ?? true) ? 'ROUND' : 'BUTT';
        $reverse = strtolower(trim((string) ($bar['direction'] ?? 'forward'))) === 'reverse';
        $rotation = max(-180.0, min(180.0, (float) ($bar['rotation'] ?? 0)));

        $pos = is_array($bar['position'] ?? null) ? $bar['position'] : [];
        $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($pos['y'] ?? self::CANVAS_SIZE / 2);
        $cx = max(0.0, min((float) self::CANVAS_SIZE, $cx));
        $cy = max(0.0, min((float) self::CANVAS_SIZE, $cy));

        $percentExpr = match ($dataType) {
            'battery' => '[BATTERY_PERCENT]',
            'heart' => '([HEART_RATE] / 240) * 100',
            // SECOND_MILLISECOND (0…59.999) — плавный ход секунд, без рывка раз в секунду.
            'seconds' => '([SECOND_MILLISECOND] / 60) * 100',
            default => '[STEP_PERCENT]',
        };

        $idEsc = htmlspecialchars((string) ($bar['id'] ?? '0'), ENT_QUOTES | ENT_XML1);
        $strokeFmt = $this->fmt($stroke);

        if ($shape === 'linear') {
            return $this->buildLinearProgressBarXml(
                $cx,
                $cy,
                $bar,
                $percentExpr,
                $color,
                $trackColor,
                $opacity,
                $trackOpacity,
                $strokeFmt,
                $cap,
                $reverse,
                $rotation,
                $idEsc
            );
        }

        return $this->buildCircularProgressBarXml(
            $cx,
            $cy,
            $bar,
            $percentExpr,
            $color,
            $trackColor,
            $opacity,
            $trackOpacity,
            $strokeFmt,
            $cap,
            $reverse,
            $rotation,
            $idEsc
        );
    }

    private function buildCircularProgressBarXml(
        float $cx,
        float $cy,
        array $bar,
        string $percentExpr,
        string $color,
        string $trackColor,
        int $opacity,
        int $trackOpacity,
        string $strokeFmt,
        string $cap,
        bool $reverse,
        float $rotation,
        string $idEsc
    ): string {
        $radius = $this->indicesRadiusPx((float) ($bar['radius'] ?? 78));
        $diameter = max(2.0, $radius * 2.0);
        $startCanvas = (float) ($bar['startAngle'] ?? -90);
        if (array_key_exists('endAngle', $bar)) {
            $endCanvas = (float) $bar['endAngle'];
        } else {
            $endCanvas = $startCanvas + (float) ($bar['sweepMax'] ?? 360);
        }
        $sweep = $endCanvas - $startCanvas;
        if (abs($sweep) < 1.0) {
            $sweep = (float) ($bar['sweepMax'] ?? 360);
            if (abs($sweep) < 1.0) {
                $sweep = 360.0;
            }
            $endCanvas = $startCanvas + $sweep;
        }
        // WFF: 0° = 12 часов; Canvas: 0° = 3 часа → +90; + rotation
        $startWff = $startCanvas + 90.0 + $rotation;
        $endWff = $endCanvas + 90.0 + $rotation;
        $dirAttr = $reverse ? 'COUNTER_CLOCKWISE' : 'CLOCKWISE';
        // Для reverse заполнение идёт от конца к началу
        if ($reverse) {
            $fillStart = $endWff;
            $fillEndExpr = $this->fmt($endWff).' - ('.$percentExpr.') * '.$this->fmt(abs($sweep) / 100.0);
            // track: от end к start против часовой при reverse (WFF direction)
            $trackStart = $this->fmt($endWff);
            $trackEnd = $this->fmt($startWff);
        } else {
            $fillStart = $startWff;
            $fillEndExpr = $this->fmt($startWff).' + ('.$percentExpr.') * '.$this->fmt(abs($sweep) / 100.0);
            $trackStart = $this->fmt($startWff);
            $trackEnd = $this->fmt($endWff);
        }
        $fillEndEsc = htmlspecialchars($fillEndExpr, ENT_QUOTES | ENT_XML1);
        $fillStartFmt = $this->fmt($fillStart);
        $cxFmt = $this->fmtInt($cx);
        $cyFmt = $this->fmtInt($cy);
        $diamFmt = $this->fmtInt($diameter);

        $track = '<Arc centerX="'.$cxFmt.'" centerY="'.$cyFmt.'" width="'.$diamFmt.'" height="'.$diamFmt
            .'" startAngle="'.$trackStart.'" endAngle="'.$trackEnd.'" direction="'.$dirAttr.'">'
            .'<Stroke color="'.$trackColor.'" thickness="'.$strokeFmt.'" cap="'.$cap.'"/>'
            .'</Arc>';

        $fill = '<Arc centerX="'.$cxFmt.'" centerY="'.$cyFmt.'" width="'.$diamFmt.'" height="'.$diamFmt
            .'" startAngle="'.$fillStartFmt.'" endAngle="'.$fillStartFmt.'" direction="'.$dirAttr.'">'
            .'<Transform target="endAngle" value="'.$fillEndEsc.'"/>'
            .'<Stroke color="'.$color.'" thickness="'.$strokeFmt.'" cap="'.$cap.'"/>'
            .'</Arc>';

        $trackPart = '<PartDraw x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE
            .'" alpha="'.$trackOpacity.'">'.$track.'</PartDraw>';
        $fillPart = '<PartDraw x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE
            .'" alpha="'.$opacity.'" name="ctor_progress_'.$idEsc.'">'
            .$fill.'</PartDraw>';

        return $trackPart.$fillPart;
    }

    private function buildLinearProgressBarXml(
        float $cx,
        float $cy,
        array $bar,
        string $percentExpr,
        string $color,
        string $trackColor,
        int $opacity,
        int $trackOpacity,
        string $strokeFmt,
        string $cap,
        bool $reverse,
        float $rotation,
        string $idEsc
    ): string {
        $lengthPct = max(20.0, min(95.0, (float) ($bar['length'] ?? 70)));
        $len = self::CANVAS_SIZE * ($lengthPct / 100.0);
        $half = $len / 2.0;
        $pad = max(24.0, (float) $strokeFmt * 2.0);
        $gw = $len + $pad * 2.0;
        $gh = max(48.0, (float) $strokeFmt * 4.0 + $pad);
        $gx = $cx - $gw / 2.0;
        $gy = $cy - $gh / 2.0;
        $lx1 = $pad;
        $lx2 = $gw - $pad;
        $ly = $gh / 2.0;
        $lx1f = $this->fmtInt($lx1);
        $lx2f = $this->fmtInt($lx2);
        $lyf = $this->fmtInt($ly);

        if ($reverse) {
            $fillStartX = $lx2;
            $endXExpr = $this->fmtInt($lx2).' - ('.$percentExpr.') * '.$this->fmt(($lx2 - $lx1) / 100.0);
        } else {
            $fillStartX = $lx1;
            $endXExpr = $this->fmtInt($lx1).' + ('.$percentExpr.') * '.$this->fmt(($lx2 - $lx1) / 100.0);
        }
        $endXEsc = htmlspecialchars($endXExpr, ENT_QUOTES | ENT_XML1);
        $fsX = $this->fmtInt($fillStartX);

        $track = '<Line startX="'.$lx1f.'" startY="'.$lyf.'" endX="'.$lx2f.'" endY="'.$lyf.'">'
            .'<Stroke color="'.$trackColor.'" thickness="'.$strokeFmt.'" cap="'.$cap.'"/>'
            .'</Line>';

        $fill = '<Line startX="'.$fsX.'" startY="'.$lyf.'" endX="'.$fsX.'" endY="'.$lyf.'">'
            .'<Transform target="endX" value="'.$endXEsc.'"/>'
            .'<Stroke color="'.$color.'" thickness="'.$strokeFmt.'" cap="'.$cap.'"/>'
            .'</Line>';

        $angleAttr = ' angle="'.$this->fmt($rotation).'"';
        $groupOpen = '<Group x="'.$this->fmtInt($gx).'" y="'.$this->fmtInt($gy)
            .'" width="'.$this->fmtInt($gw).'" height="'.$this->fmtInt($gh)
            .'" pivotX="0.5" pivotY="0.5"'.$angleAttr.' name="ctor_progress_'.$idEsc.'">';
        $groupClose = '</Group>';

        $trackPart = '<PartDraw x="0" y="0" width="'.$this->fmtInt($gw).'" height="'.$this->fmtInt($gh)
            .'" alpha="'.$trackOpacity.'">'.$track.'</PartDraw>';
        $fillPart = '<PartDraw x="0" y="0" width="'.$this->fmtInt($gw).'" height="'.$this->fmtInt($gh)
            .'" alpha="'.$opacity.'">'.$fill.'</PartDraw>';

        return $groupOpen.$trackPart.$fillPart.$groupClose;
    }

    /**
     * @param  list<string>  $layerOrder
     * @param  array<string, array>  $backgrounds
     * @param  array<string, array>  $shapes
     * @param  array<string, array>  $icons
     * @return list<string>
     */
    private function layerOrderWithShapesUnderBackground(
        array $layerOrder,
        array $backgrounds,
        array $shapes,
        array $icons = []
    ): array {
        // Иконки больше не поднимаем сразу после фона — z-order задаётся корзинами при сборке.
        $shapeIds = array_keys($shapes);
        if ($shapeIds === []) {
            return array_values($layerOrder);
        }
        $without = [];
        foreach ($layerOrder as $id) {
            if (! isset($shapes[$id])) {
                $without[] = $id;
            }
        }
        $insertAt = 0;
        foreach ($without as $i => $id) {
            if (isset($backgrounds[$id]) || str_starts_with((string) $id, 'image_')) {
                $insertAt = $i + 1;
            }
        }
        array_splice($without, $insertAt, 0, $shapeIds);

        return array_values($without);
    }

    private function buildShapeXml(array $shape, array &$resourceCollector): string
    {
        if (! (bool) ($shape['enabled'] ?? false)) {
            return '';
        }

        $type = strtolower(trim((string) ($shape['type'] ?? 'circle')));
        if (! in_array($type, ['circle', 'square', 'line'], true)) {
            $type = 'circle';
        }

        $opacity = $this->opacityToAlpha((float) ($shape['opacity'] ?? 100));
        $color = $this->normalizeColor((string) ($shape['color'] ?? '#ffffff'));
        $rotation = max(-180.0, min(180.0, (float) ($shape['rotation'] ?? 0)));
        $lengthPct = max(5.0, min(90.0, (float) ($shape['length'] ?? 40)));
        $widthPct = max(1.0, min(90.0, (float) ($shape['width'] ?? 40)));
        if ($type === 'line') {
            $lengthPct = max(10.0, min(90.0, $lengthPct));
            $widthPct = max(1.0, min(25.0, $widthPct));
        }

        $pos = is_array($shape['position'] ?? null) ? $shape['position'] : [];
        $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($pos['y'] ?? self::CANVAS_SIZE / 2);
        $cx = max(0.0, min((float) self::CANVAS_SIZE, $cx));
        $cy = max(0.0, min((float) self::CANVAS_SIZE, $cy));

        $len = self::CANVAS_SIZE * ($lengthPct / 100.0);
        $wid = self::CANVAS_SIZE * ($widthPct / 100.0);
        $idEsc = htmlspecialchars((string) ($shape['id'] ?? '0'), ENT_QUOTES | ENT_XML1);

        if ($type === 'line') {
            $pad = max(24.0, $wid * 2.0);
            $gw = $len + $pad * 2.0;
            $gh = max(48.0, $wid * 4.0 + $pad);
            $gx = $cx - $gw / 2.0;
            $gy = $cy - $gh / 2.0;
            $lx1 = $pad;
            $lx2 = $gw - $pad;
            $ly = $gh / 2.0;
            $inner = '<Line startX="'.$this->fmtInt($lx1).'" startY="'.$this->fmtInt($ly)
                .'" endX="'.$this->fmtInt($lx2).'" endY="'.$this->fmtInt($ly).'">'
                .'<Stroke color="'.$color.'" thickness="'.$this->fmt(max(1.0, $wid)).'" cap="ROUND"/>'
                .'</Line>';
            $part = '<PartDraw x="0" y="0" width="'.$this->fmtInt($gw).'" height="'.$this->fmtInt($gh)
                .'" alpha="'.$opacity.'">'.$inner.'</PartDraw>';

            return '<Group x="'.$this->fmtInt($gx).'" y="'.$this->fmtInt($gy)
                .'" width="'.$this->fmtInt($gw).'" height="'.$this->fmtInt($gh)
                .'" pivotX="0.5" pivotY="0.5" angle="'.$this->fmt($rotation)
                .'" name="ctor_shape_'.$idEsc.'">'.$part.'</Group>';
        }

        $pad = 8.0;
        $gw = $len + $pad * 2.0;
        $gh = $wid + $pad * 2.0;
        $gx = $cx - $gw / 2.0;
        $gy = $cy - $gh / 2.0;
        if ($type === 'square') {
            $cornerPct = max(0.0, min(100.0, (float) ($shape['cornerRadius'] ?? 0))) / 100.0;
            $cornerPx = min($len, $wid) / 2.0 * $cornerPct;
            if ($cornerPx >= 0.5) {
                $cr = $this->fmt(max(0.5, $cornerPx));
                $inner = '<RoundRectangle x="'.$this->fmtInt($pad).'" y="'.$this->fmtInt($pad)
                    .'" width="'.$this->fmtInt($len).'" height="'.$this->fmtInt($wid)
                    .'" cornerRadiusX="'.$cr.'" cornerRadiusY="'.$cr.'">'
                    .'<Fill color="'.$color.'"/>'
                    .'</RoundRectangle>';
            } else {
                $inner = '<Rectangle x="'.$this->fmtInt($pad).'" y="'.$this->fmtInt($pad)
                    .'" width="'.$this->fmtInt($len).'" height="'.$this->fmtInt($wid).'">'
                    .'<Fill color="'.$color.'"/>'
                    .'</Rectangle>';
            }
        } else {
            $inner = '<Ellipse x="'.$this->fmtInt($pad).'" y="'.$this->fmtInt($pad)
                .'" width="'.$this->fmtInt($len).'" height="'.$this->fmtInt($wid).'">'
                .'<Fill color="'.$color.'"/>'
                .'</Ellipse>';
        }
        $part = '<PartDraw x="0" y="0" width="'.$this->fmtInt($gw).'" height="'.$this->fmtInt($gh)
            .'" alpha="'.$opacity.'">'.$inner.'</PartDraw>';

        return '<Group x="'.$this->fmtInt($gx).'" y="'.$this->fmtInt($gy)
            .'" width="'.$this->fmtInt($gw).'" height="'.$this->fmtInt($gh)
            .'" pivotX="0.5" pivotY="0.5" angle="'.$this->fmt($rotation)
            .'" name="ctor_shape_'.$idEsc.'">'.$part.'</Group>';
    }

    private function buildIconXml(array $icon, array &$resourceCollector): string
    {
        if (! (bool) ($icon['enabled'] ?? false)) {
            return '';
        }

        $customUrl = trim((string) ($icon['customImageUrl'] ?? ''));
        $type = strtolower(trim((string) ($icon['icon'] ?? 'battery')));
        $allowed = ['battery', 'heart', 'pulse', 'steps', 'steps_goal', 'notifications', 'calendar'];
        if (! in_array($type, $allowed, true)) {
            $type = 'battery';
        }

        $opacity = $this->opacityToAlpha((float) ($icon['opacity'] ?? 100));
        $color = $this->normalizeColor((string) ($icon['color'] ?? '#ffffff'));
        $rotation = max(-180.0, min(180.0, (float) ($icon['rotation'] ?? 0)));
        $sizePct = max(1.0, min(50.0, (float) ($icon['size'] ?? 18)));
        $size = self::CANVAS_SIZE * ($sizePct / 100.0);

        $pos = is_array($icon['position'] ?? null) ? $icon['position'] : [];
        $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($pos['y'] ?? 120);
        $cx = max(0.0, min((float) self::CANVAS_SIZE, $cx));
        $cy = max(0.0, min((float) self::CANVAS_SIZE, $cy));

        if ($customUrl !== '' && $this->isDownloadableResourceUrl($customUrl)) {
            $resource = 'ctor_icon_img_'.substr(sha1($customUrl), 0, 10);
            $resourceCollector[] = ['resource' => $resource, 'url' => $customUrl, 'role' => 'icon'];
        } else {
            $resource = 'ctor_icon_'.$type;
        }

        $x = $cx - $size / 2.0;
        $y = $cy - $size / 2.0;
        $idEsc = htmlspecialchars((string) ($icon['id'] ?? '0'), ENT_QUOTES | ENT_XML1);

        return '<PartImage x="'.$this->fmtInt($x).'" y="'.$this->fmtInt($y)
            .'" width="'.$this->fmtInt($size).'" height="'.$this->fmtInt($size)
            .'" pivotX="0.5" pivotY="0.5" angle="'.$this->fmt($rotation)
            .'" alpha="'.$opacity.'" tintColor="'.$color
            .'" name="ctor_icon_'.$idEsc.'">'
            .'<Image resource="'.$resource.'"/>'
            .'</PartImage>';
    }

    private function buildShortTextComplicationXml(array $comp, int $slotId, array &$resourceCollector): string
    {
        if (! (bool) ($comp['enabled'] ?? false)) {
            return '';
        }

        // Макет всегда иконка + титл + текст; провайдер на часах заполняет доступные поля.
        $hasIcon = true;
        $hasTitle = true;

        $dataType = trim((string) ($comp['dataType'] ?? 'WATCH_BATTERY'));
        $provider = $this->defaultSystemProviderForType($dataType);

        $icon = is_array($comp['icon'] ?? null) ? $comp['icon'] : [];
        $title = is_array($comp['title'] ?? null) ? $comp['title'] : [];
        $text = is_array($comp['text'] ?? null) ? $comp['text'] : [];

        $iconPos = is_array($icon['position'] ?? null) ? $icon['position'] : [];
        $titlePos = is_array($title['position'] ?? null) ? $title['position'] : [];
        $textPos = is_array($text['position'] ?? null) ? $text['position'] : [];

        $points = [];
        if ($hasIcon) {
            $isz = self::CANVAS_SIZE * (max(1.0, min(40.0, (float) ($icon['size'] ?? 10))) / 100.0);
            $ix = (float) ($iconPos['x'] ?? self::CANVAS_SIZE / 2);
            $iy = (float) ($iconPos['y'] ?? 300);
            $points[] = [$ix - $isz / 2, $iy - $isz / 2];
            $points[] = [$ix + $isz / 2, $iy + $isz / 2];
        }
        if ($hasTitle) {
            $tsz = $this->widgetFontSizeOnCanvas(max(50.0, min(300.0, (float) ($title['fontSize'] ?? 70))), 16.0);
            $tx = (float) ($titlePos['x'] ?? self::CANVAS_SIZE / 2);
            $ty = (float) ($titlePos['y'] ?? 330);
            $tw = max(40.0, $tsz * 4.0);
            $th = max(20.0, $tsz * 1.4);
            $points[] = [$tx - $tw / 2, $ty - $th / 2];
            $points[] = [$tx + $tw / 2, $ty + $th / 2];
        }
        $fsz = $this->widgetFontSizeOnCanvas(max(50.0, min(300.0, (float) ($text['fontSize'] ?? 110))), 16.0);
        $cx = (float) ($textPos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($textPos['y'] ?? 365);
        $tw = max(48.0, $fsz * 4.5);
        $th = max(24.0, $fsz * 1.5);
        $points[] = [$cx - $tw / 2, $cy - $th / 2];
        $points[] = [$cx + $tw / 2, $cy + $th / 2];

        $pad = 12.0;
        $minX = min(array_column($points, 0)) - $pad;
        $minY = min(array_column($points, 1)) - $pad;
        $maxX = max(array_column($points, 0)) + $pad;
        $maxY = max(array_column($points, 1)) + $pad;
        $minX = max(0.0, min((float) self::CANVAS_SIZE, $minX));
        $minY = max(0.0, min((float) self::CANVAS_SIZE, $minY));
        $maxX = max(0.0, min((float) self::CANVAS_SIZE, $maxX));
        $maxY = max(0.0, min((float) self::CANVAS_SIZE, $maxY));
        $slotW = max(40.0, $maxX - $minX);
        $slotH = max(40.0, $maxY - $minY);

        $inners = [];
        if ($hasIcon) {
            $isz = self::CANVAS_SIZE * (max(1.0, min(40.0, (float) ($icon['size'] ?? 10))) / 100.0);
            $ix = (float) ($iconPos['x'] ?? self::CANVAS_SIZE / 2) - $isz / 2 - $minX;
            $iy = (float) ($iconPos['y'] ?? 300) - $isz / 2 - $minY;
            $iAlpha = $this->opacityToAlpha((float) ($icon['opacity'] ?? 100));
            $iColor = $this->normalizeColor((string) ($icon['color'] ?? '#ffffff'));
            $inners[] = '<PartImage x="'.$this->fmtInt($ix).'" y="'.$this->fmtInt($iy)
                .'" width="'.$this->fmtInt($isz).'" height="'.$this->fmtInt($isz)
                .'" pivotX="0.5" pivotY="0.5" alpha="'.$iAlpha.'" tintColor="'.$iColor.'">'
                .'<Image resource="[COMPLICATION.MONOCHROMATIC_IMAGE]"/>'
                .'</PartImage>';
        }
        if ($hasTitle) {
            $inners[] = $this->buildComplicationTextPartXml($title, $minX, $minY, 'TITLE', 16.0);
        }
        $inners[] = $this->buildComplicationTextPartXml($text, $minX, $minY, 'TEXT', 16.0);

        // isCustomizable=TRUE — выбор источника данных в редакторе циферблата (тап по слоту).
        // ComplicationSlot — только прямой потомок Scene (не внутри Group).
        // Variant AMBIENT — скрыть в AOD (усложнения только в interactive).
        return '<ComplicationSlot x="'.$this->fmtInt($minX).'" y="'.$this->fmtInt($minY)
            .'" width="'.$this->fmtInt($slotW).'" height="'.$this->fmtInt($slotH)
            .'" slotId="'.$slotId.'" supportedTypes="SHORT_TEXT EMPTY" isCustomizable="TRUE"'
            .' displayName="ComplicationData">'
            .'<BoundingBox x="0" y="0" width="'.$this->fmtInt($slotW).'" height="'.$this->fmtInt($slotH).'"/>'
            .'<Variant mode="AMBIENT" target="alpha" value="0"/>'
            .'<DefaultProviderPolicy defaultSystemProvider="'.$provider.'" defaultSystemProviderType="SHORT_TEXT"/>'
            .'<Complication type="SHORT_TEXT">'.implode('', $inners).'</Complication>'
            .'</ComplicationSlot>';
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function buildComplicationTextPartXml(
        array $part,
        float $slotX,
        float $slotY,
        string $expressionField,
        float $baseSp
    ): string {
        $sizePct = max(50.0, min(300.0, (float) ($part['fontSize'] ?? 100)));
        $fontSize = $this->widgetFontSizeOnCanvas($sizePct, $baseSp);
        $pos = is_array($part['position'] ?? null) ? $part['position'] : [];
        $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($pos['y'] ?? self::CANVAS_SIZE / 2);
        $width = (int) max(48, round($fontSize * 4.5));
        $height = (int) max(24, round($fontSize * 1.5));
        $x = (int) round($cx - $width / 2 - $slotX);
        $y = (int) round($cy - $height / 2 - $slotY);
        $alpha = $this->opacityToAlpha((float) ($part['opacity'] ?? 100));
        $color = $this->normalizeColor((string) ($part['color'] ?? '#ffffff'));
        $fontStyle = strtolower(trim((string) ($part['fontStyle'] ?? 'normal')));
        if ($fontStyle === 'system') {
            $fontStyle = 'normal';
        }
        $fontFamilyId = strtolower(trim((string) ($part['fontFamily'] ?? 'system')));
        $familyAttr = $this->digitalTimeFontResource($fontFamilyId, $fontStyle) ?? 'SYNC_TO_DEVICE';
        $weight = $familyAttr === 'SYNC_TO_DEVICE'
            ? match ($fontStyle) {
                'light' => 'LIGHT',
                'medium' => 'MEDIUM',
                'bold' => 'BOLD',
                'black' => 'BLACK',
                default => 'NORMAL',
            }
        : 'NORMAL';
        $align = $this->wffTextAlign((string) ($part['textAlign'] ?? 'center'));
        $expr = $expressionField === 'TITLE' ? '[COMPLICATION.TITLE]' : '[COMPLICATION.TEXT]';

        return '<PartText x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height
            .'" alpha="'.$alpha.'">'
            .'<Text align="'.$align.'" ellipsis="TRUE">'
            .'<Font family="'.$familyAttr.'" size="'.$fontSize.'" weight="'.$weight.'" color="'.$color.'">'
            .'<Template>%s<Parameter expression="'.$expr.'"/></Template>'
            .'</Font></Text></PartText>';
    }

    private function buildIndicesXml(array $indices, array &$resourceCollector): string
    {
        if (! (bool) ($indices['enabled'] ?? false)) {
            return '';
        }

        $opacity = $this->opacityToAlpha((float) ($indices['opacity'] ?? 100));
        $fillOpacity = max(0.0, min(100.0, (float) ($indices['fillOpacity'] ?? 0)));
        $radius = $this->indicesRadiusPx((float) ($indices['radius'] ?? 84));
        $sizeScale = max(0.5, min(1.6, ((float) ($indices['size'] ?? 100)) / 100.0));
        $color = $this->normalizeColor((string) ($indices['color'] ?? '#3b82f6'));
        $url = trim((string) ($indices['customImageUrl'] ?? ''));
        $style = strtolower(trim((string) ($indices['style'] ?? 'dots')));
        if (! in_array($style, ['dots', 'ticks', 'bars'], true)) {
            $style = 'dots';
        }
        $rotation = max(-180.0, min(180.0, (float) ($indices['rotation'] ?? 0)));
        $pos = is_array($indices['position'] ?? null) ? $indices['position'] : [];
        $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($pos['y'] ?? self::CANVAS_SIZE / 2);
        $cx = max(0.0, min((float) self::CANVAS_SIZE, $cx));
        $cy = max(0.0, min((float) self::CANVAS_SIZE, $cy));
        $withShadow = (bool) ($indices['shadow'] ?? false);
        $shadowAlpha = (int) max(0, min(255, (int) round($opacity * 0.45)));

        $main = $this->buildIndicesMarksXml(
            $cx,
            $cy,
            $radius,
            $sizeScale,
            $style,
            $color,
            $opacity,
            $url,
            $rotation,
            (float) ($indices['radius'] ?? 100),
            $fillOpacity,
            $resourceCollector,
            false
        );
        if (! $withShadow || $main === '') {
            return $main;
        }
        $shadow = $this->buildIndicesMarksXml(
            $cx + 3.0,
            $cy + 3.0,
            $radius,
            $sizeScale,
            $style,
            '#ff000000',
            $shadowAlpha,
            $url,
            $rotation,
            (float) ($indices['radius'] ?? 100),
            $fillOpacity > 0.5 ? 100.0 : 0.0,
            $resourceCollector,
            true
        );

        return $shadow."\n".$main;
    }

    /**
     * @param  array<int, array<string, mixed>>  $resourceCollector
     */
    private function buildIndicesMarksXml(
        float $cx,
        float $cy,
        float $radius,
        float $sizeScale,
        string $style,
        string $color,
        int $opacity,
        string $url,
        float $rotation,
        float $radiusPct,
        float $fillOpacity,
        array &$resourceCollector,
        bool $asShadow
    ): string {
        $parts = [];

        if ($url !== '' && $this->isDownloadableResourceUrl($url)) {
            // Накладка из каталога: размер от radius %, заливка запекается в PNG (без tintColor).
            $untintedResource = 'ctor_indices_'.substr(sha1($url), 0, 10);
            if ($asShadow) {
                // Тень всегда на исходном PNG + чёрный tintColor (силуэт по alpha).
                $resource = $untintedResource;
                if ($fillOpacity >= 0.5) {
                    // Основной слой запечён под другим именем — исходник тоже нужен в пакете.
                    $resourceCollector[] = ['resource' => $resource, 'url' => $url, 'role' => 'indices'];
                }
            } else {
                $fillTint = null;
                $key = $url;
                if ($fillOpacity >= 0.5) {
                    $key .= '|'.$color.'|'.(int) round($fillOpacity);
                    $fillTint = [
                        'color' => $color,
                        'fill_opacity' => $fillOpacity,
                    ];
                }
                $resource = 'ctor_indices_'.substr(sha1($key), 0, 10);
                $item = ['resource' => $resource, 'url' => $url, 'role' => 'indices'];
                if ($fillTint !== null) {
                    $item['fill_tint'] = $fillTint;
                }
                $resourceCollector[] = $item;
            }
            $size = self::CANVAS_SIZE * max(0.05, min(1.0, $radiusPct / 100.0));
            $x = (int) round($cx - $size / 2.0);
            $y = (int) round($cy - $size / 2.0);
            $attrs = 'x="'.$x.'" y="'.$y.'" width="'.$this->fmtInt($size).'" height="'.$this->fmtInt($size)
                .'" pivotX="0.5" pivotY="0.5" angle="'.$this->fmt($rotation).'" alpha="'.$opacity.'"';
            // 0% заливки / запечённая заливка — без tintColor; тень — чёрный tint
            if ($asShadow) {
                $attrs .= ' tintColor="#ff000000"';
            }

            return '<PartImage '.$attrs.'><Image resource="'.$resource.'"/></PartImage>';
        }

        // Legacy procedural (точки/засечки) — только если нет URL из каталога
        if ($style === 'ticks' || $style === 'bars') {
            for ($i = 0; $i < 12; $i++) {
                $angle = (($i - 3) * 30 * M_PI) / 180;
                $major = ($i % 3 === 0);
                [$len, $thickness] = $this->indicesMarkLenThickness($style, $major, $sizeScale);
                $outerX = $cx + $radius * cos($angle);
                $outerY = $cy + $radius * sin($angle);
                $innerX = $cx + ($radius - $len) * cos($angle);
                $innerY = $cy + ($radius - $len) * sin($angle);
                $parts[] = '<PartDraw x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'" alpha="'.$opacity.'">'
                    .'<Line startX="'.$this->fmtInt($innerX).'" startY="'.$this->fmtInt($innerY).'" endX="'.$this->fmtInt($outerX).'" endY="'.$this->fmtInt($outerY).'">'
                    .'<Stroke color="'.$color.'" thickness="'.$this->fmt($thickness).'" cap="ROUND"/>'
                    .'</Line>'
                    .'</PartDraw>';
            }

            return implode("\n", $parts);
        }

        for ($i = 0; $i < 12; $i++) {
            $angle = (($i - 3) * 30 * M_PI) / 180;
            $dotR = $this->indicesDotRadius(($i % 3 === 0), $sizeScale);
            $x = $cx + $radius * cos($angle) - $dotR;
            $y = $cy + $radius * sin($angle) - $dotR;
            $d = $dotR * 2;
            $parts[] = '<PartDraw x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'" alpha="'.$opacity.'">'
                .'<Ellipse x="'.$this->fmtInt($x).'" y="'.$this->fmtInt($y).'" width="'.$this->fmtInt($d).'" height="'.$this->fmtInt($d).'">'
                .'<Fill color="'.$color.'"/>'
                .'</Ellipse>'
                .'</PartDraw>';
        }

        return implode("\n", $parts);
    }

    /**
     * Длина и толщина метки индексов (единицы холста 450) — общий эталон для WFF, PNG и Android.
     *
     * @return array{0: float, 1: float} [length, thickness]
     */
    private function indicesMarkLenThickness(string $style, bool $major, float $sizeScale): array
    {
        $s = max(0.5, min(1.6, $sizeScale));
        if ($style === 'bars') {
            return [
                ($major ? 22.0 : 8.0) * $s,
                ($major ? 4.0 : 1.5) * $s,
            ];
        }

        // ticks
        return [
            ($major ? 14.0 : 8.0) * $s,
            ($major ? 3.0 : 2.0) * $s,
        ];
    }

    private function indicesDotRadius(bool $major, float $sizeScale): float
    {
        return ($major ? 5.0 : 3.0) * max(0.5, min(1.6, $sizeScale));
    }

    /**
     * Кегль виджета в единицах холста 450 (WFF Font size / эталон для превью и редактора).
     */
    private function widgetFontSizeOnCanvas(float $sizePct, float $baseSp): int
    {
        $pct = max(0.5, min(5.0, $sizePct / 100.0));

        return (int) max(12, round(self::CANVAS_SIZE * $baseSp / 280.0 * $pct));
    }

    /**
     * Радиус индексов в px. Семантика: процент от радиуса циферблата (0–100).
     * Legacy: ровно 42 означал ~84% (старый Android MVP через /50).
     */
    private function indicesRadiusPx(float $radiusParam): float
    {
        $maxR = self::CANVAS_SIZE / 2 - 8;
        if (abs($radiusParam - 42.0) < 0.01) {
            $fraction = 0.84;
        } else {
            $fraction = max(0.0, min(1.0, $radiusParam / 100.0));
        }

        return $maxR * $fraction;
    }

    private function handOffsetXY(array $hand): array
    {
        $pos = is_array($hand['position'] ?? null) ? $hand['position'] : [];
        $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($pos['y'] ?? self::CANVAS_SIZE / 2);
        $cx = max(0.0, min((float) self::CANVAS_SIZE, $cx));
        $cy = max(0.0, min((float) self::CANVAS_SIZE, $cy));

        return [
            (int) round($cx - self::CANVAS_SIZE / 2),
            (int) round($cy - self::CANVAS_SIZE / 2),
        ];
    }

    private function handLengthMul(array $hand): float
    {
        $len = (float) ($hand['length'] ?? 100);
        if ($len <= 0) {
            $s = strtolower(trim((string) ($hand['style'] ?? 'line')));

            return match ($s) {
                'thin' => 1.05,
                'bold' => 0.92,
                default => 1.0,
            };
        }

        return max(0.01, min(1.5, $len / 100.0));
    }

    /**
     * Размер PartImage/HourHand для PNG из каталога (length %); для procedural — всегда CANVAS_SIZE
     * (геометрия уже запечена в drawable).
     *
     * @param  array<string, mixed>  $hand
     */
    private function handPartSizePx(array $hand): int
    {
        $url = trim((string) ($hand['customImageUrl'] ?? ''));
        if ($url === '' || ! $this->isDownloadableResourceUrl($url)) {
            return self::CANVAS_SIZE;
        }

        return max(2, (int) round(self::CANVAS_SIZE * $this->handLengthMul($hand)));
    }

    /**
     * @param  array<string, mixed>  $hand
     * @return array{0:int,1:int}
     */
    private function handPartOriginXY(array $hand, int $size): array
    {
        $pos = is_array($hand['position'] ?? null) ? $hand['position'] : [];
        $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
        $cy = (float) ($pos['y'] ?? self::CANVAS_SIZE / 2);
        $cx = max(0.0, min((float) self::CANVAS_SIZE, $cx));
        $cy = max(0.0, min((float) self::CANVAS_SIZE, $cy));

        return [
            (int) round($cx - $size / 2.0),
            (int) round($cy - $size / 2.0),
        ];
    }

    private function handThicknessMul(array $hand): float
    {
        $t = (float) ($hand['thickness'] ?? 100);
        if ($t <= 0) {
            $s = strtolower(trim((string) ($hand['style'] ?? 'line')));

            return match ($s) {
                'thin' => 0.65,
                'bold' => 1.45,
                default => 1.0,
            };
        }

        return max(0.4, min(2.0, $t / 100.0));
    }

    /**
     * Атрибут tintColor для стрелки.
     * Стандартная (без URL) — всегда полный tint по color.
     * PNG/URL — заливка запекается в drawable (fill_tint), tintColor в XML не ставим:
     * на часах tintColor+alpha у SecondHand/Sweep часто не применяется.
     *
     * @param  array<string, mixed>  $hand
     */
    private function handTintColorAttribute(array $hand, string $fallbackHex, bool $asShadow = false): string
    {
        if ($asShadow) {
            return ' tintColor="#ff000000"';
        }
        $url = trim((string) ($hand['customImageUrl'] ?? ''));
        $color = $this->normalizeColor((string) ($hand['color'] ?? $fallbackHex));
        if ($url === '') {
            return ' tintColor="'.$color.'"';
        }

        // Кастомный PNG: цвет/заливка уже в ресурсе (см. collectHandResource).
        return '';
    }

    /**
     * Имя ресурса и запись в collector для PNG-стрелки (с учётом запечённой заливки).
     *
     * @param  array<string, mixed>  $hand
     * @param  array<int, array<string, mixed>>  $resourceCollector
     */
    private function collectHandResource(
        array $hand,
        string $prefix,
        string $fallbackHex,
        string $role,
        array &$resourceCollector
    ): string {
        $url = trim((string) ($hand['customImageUrl'] ?? ''));
        if ($url === '' || ! $this->isDownloadableResourceUrl($url)) {
            return $prefix.'_default';
        }

        $fillOpacity = max(0.0, min(100.0, (float) ($hand['fillOpacity'] ?? 0)));
        $color = $this->normalizeColor((string) ($hand['color'] ?? $fallbackHex));
        $key = $url;
        $fillTint = null;
        if ($fillOpacity >= 0.5) {
            $key .= '|'.$color.'|'.(int) round($fillOpacity);
            $fillTint = [
                'color' => $color,
                'fill_opacity' => $fillOpacity,
            ];
        }
        $resource = $prefix.'_'.substr(sha1($key), 0, 10);
        $item = [
            'resource' => $resource,
            'url' => $url,
            'role' => $role,
        ];
        if ($fillTint !== null) {
            $item['fill_tint'] = $fillTint;
        }
        $resourceCollector[] = $item;

        return $resource;
    }

    private function buildHourHandInner(array $hand, array &$resourceCollector): string
    {
        if (! (bool) ($hand['enabled'] ?? false)) {
            return '';
        }
        $resource = $this->collectHandResource($hand, 'ctor_hour', '#ffffff', 'hand', $resourceCollector);

        $alpha = $this->opacityToAlpha((float) ($hand['opacity'] ?? 100));
        $size = $this->handPartSizePx($hand);
        [$x, $y] = $this->handPartOriginXY($hand, $size);
        $tint = $this->handTintColorAttribute($hand, '#ffffff');
        $main = '<HourHand resource="'.$resource.'" x="'.$x.'" y="'.$y.'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" alpha="'.$alpha.'"'.$tint.'/>';
        if (! (bool) ($hand['shadow'] ?? false)) {
            return $main;
        }
        $sa = max(20, (int) round($alpha * 0.35));
        $shadowTint = $this->handTintColorAttribute($hand, '#ffffff', true);
        $shadow = '<HourHand resource="'.$resource.'" x="'.($x + 4).'" y="'.($y + 4).'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" alpha="'.$sa.'"'.$shadowTint.'/>';

        return $shadow.$main;
    }

    private function buildMinuteHandInner(array $hand, array &$resourceCollector): string
    {
        if (! (bool) ($hand['enabled'] ?? false)) {
            return '';
        }
        $resource = $this->collectHandResource($hand, 'ctor_minute', '#e0e0e0', 'hand', $resourceCollector);

        $alpha = $this->opacityToAlpha((float) ($hand['opacity'] ?? 100));
        $size = $this->handPartSizePx($hand);
        [$x, $y] = $this->handPartOriginXY($hand, $size);
        $tint = $this->handTintColorAttribute($hand, '#e0e0e0');
        $main = '<MinuteHand resource="'.$resource.'" x="'.$x.'" y="'.$y.'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" alpha="'.$alpha.'"'.$tint.'/>';
        if (! (bool) ($hand['shadow'] ?? false)) {
            return $main;
        }
        $sa = max(20, (int) round($alpha * 0.35));
        $shadowTint = $this->handTintColorAttribute($hand, '#e0e0e0', true);
        $shadow = '<MinuteHand resource="'.$resource.'" x="'.($x + 4).'" y="'.($y + 4).'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" alpha="'.$sa.'"'.$shadowTint.'/>';

        return $shadow.$main;
    }

    /**
     * sweep | bounce | quartz | off. Legacy tick → bounce.
     */
    private function normalizeHandsSecondMotion(string $motion): string
    {
        return match (strtolower(trim($motion))) {
            'tick', 'bounce' => 'bounce',
            'quartz' => 'quartz',
            'off' => 'off',
            default => 'sweep',
        };
    }

    /**
     * WFF: плавная (Sweep), с отскоком (Tick strength=1), кварц (резкий Tick).
     */
    private function secondHandMotionXml(string $motion): string
    {
        return match ($this->normalizeHandsSecondMotion($motion)) {
            'bounce' => '<Tick duration="0.25" strength="1"/>',
            'quartz' => '<Tick duration="0.05" strength="0.1"/>',
            default => '<Sweep frequency="15"/>',
        };
    }

    private function buildSecondHandInner(array $hand, string $motion, array &$resourceCollector): string
    {
        if (! (bool) ($hand['enabled'] ?? false) || $motion === 'off') {
            return '';
        }
        $resource = $this->collectHandResource($hand, 'ctor_second', '#ef4444', 'hand', $resourceCollector);

        $alpha = $this->opacityToAlpha((float) ($hand['opacity'] ?? 100));
        $size = $this->handPartSizePx($hand);
        [$x, $y] = $this->handPartOriginXY($hand, $size);
        $motionXml = $this->secondHandMotionXml($motion);
        $tint = $this->handTintColorAttribute($hand, '#ef4444');

        $main = '<SecondHand resource="'.$resource.'" x="'.$x.'" y="'.$y.'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" alpha="'.$alpha.'"'.$tint.'>'
            .$motionXml
            .'</SecondHand>';
        if (! (bool) ($hand['shadow'] ?? false)) {
            return $main;
        }
        $sa = max(20, (int) round($alpha * 0.35));
        $shadowTint = $this->handTintColorAttribute($hand, '#ef4444', true);
        $shadow = '<SecondHand resource="'.$resource.'" x="'.($x + 4).'" y="'.($y + 4).'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" alpha="'.$sa.'"'.$shadowTint.'>'
            .$motionXml
            .'</SecondHand>';

        return $shadow.$main;
    }

    private function otherHandResourceName(array $hand): string
    {
        $id = (string) ($hand['id'] ?? 'hand_other_0');
        if (preg_match('/hand_other_(\d+)/', $id, $m)) {
            return 'ctor_other_'.$m[1];
        }

        return 'ctor_other_'.substr(sha1($id), 0, 8);
    }

    private function buildOtherHandXml(array $hand, array &$resourceCollector): string
    {
        if (! (bool) ($hand['enabled'] ?? false)) {
            return '';
        }
        $url = trim((string) ($hand['customImageUrl'] ?? ''));
        if ($url !== '' && $this->isDownloadableResourceUrl($url)) {
            $resource = $this->collectHandResource($hand, 'ctor_other', '#22c55e', 'hand_other', $resourceCollector);
        } else {
            $resource = $this->otherHandResourceName($hand);
        }

        $alpha = $this->opacityToAlpha((float) ($hand['opacity'] ?? 100));
        $size = $this->handPartSizePx($hand);
        [$x, $y] = $this->handPartOriginXY($hand, $size);
        $expr = $this->otherHandAngleExpression((string) ($hand['dataType'] ?? 'steps_goal'));
        $transform = '<Transform target="angle" value="'.htmlspecialchars($expr, ENT_QUOTES | ENT_XML1).'"/>';
        $tint = $this->handTintColorAttribute($hand, '#22c55e');

        $main = '<PartImage x="'.$x.'" y="'.$y.'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" angle="0" alpha="'.$alpha.'"'.$tint.'>'
            .$transform
            .'<Image resource="'.$resource.'"/>'
            .'</PartImage>';
        if (! (bool) ($hand['shadow'] ?? false)) {
            return $main;
        }
        $sa = max(20, (int) round($alpha * 0.35));
        $shadowTint = $this->handTintColorAttribute($hand, '#22c55e', true);
        $shadow = '<PartImage x="'.($x + 4).'" y="'.($y + 4).'" width="'.$size.'" height="'.$size.'" pivotX="0.5" pivotY="0.5" angle="0" alpha="'.$sa.'"'.$shadowTint.'>'
            .$transform
            .'<Image resource="'.$resource.'"/>'
            .'</PartImage>';

        return $shadow.$main;
    }

    private function otherHandAngleExpression(string $dataType): string
    {
        return match (strtolower(trim($dataType))) {
            'heart' => '([HEART_RATE] / 240) * 360',
            'weekday' => '([DAY_OF_WEEK] - 1) * (360 / 7)',
            'battery' => '[BATTERY_PERCENT] * 3.6',
            default => '[STEP_PERCENT] * 3.6',
        };
    }

    /**
     * @deprecated Используйте buildHourHandInner внутри одного AnalogClock
     */
    private function buildHourHandXml(array $hand, array &$resourceCollector): string
    {
        $inner = $this->buildHourHandInner($hand, $resourceCollector);
        if ($inner === '') {
            return '';
        }

        return '<AnalogClock x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'">'.$inner.'</AnalogClock>';
    }

    /**
     * @deprecated Используйте buildMinuteHandInner внутри одного AnalogClock
     */
    private function buildMinuteHandXml(array $hand, array &$resourceCollector): string
    {
        $inner = $this->buildMinuteHandInner($hand, $resourceCollector);
        if ($inner === '') {
            return '';
        }

        return '<AnalogClock x="0" y="0" width="'.self::CANVAS_SIZE.'" height="'.self::CANVAS_SIZE.'">'.$inner.'</AnalogClock>';
    }

    private function buildWidgetXml(array $widget, int $slotId, array &$resourceCollector): string
    {
        if (! (bool) ($widget['enabled'] ?? false)) {
            return '';
        }
        $type = (string) ($widget['type'] ?? 'none');
        if ($type === 'none') {
            return '';
        }

        $width = max(20, (int) round((float) ($widget['width'] ?? 48)));
        $height = max(16, (int) round((float) ($widget['height'] ?? 32)));
        $pos = $widget['position'] ?? ['x' => self::CANVAS_SIZE / 2, 'y' => self::CANVAS_SIZE / 2];
        $x = (int) round((float) ($pos['x'] ?? self::CANVAS_SIZE / 2) - ($width / 2));
        $y = (int) round((float) ($pos['y'] ?? self::CANVAS_SIZE / 2) - ($height / 2));
        $alpha = $this->opacityToAlpha((float) ($widget['opacity'] ?? 100));
        $color = $this->normalizeColor((string) ($widget['color'] ?? '#ffffff'));

        $customUrl = (string) ($widget['customImageUrl'] ?? '');
        if ($customUrl !== '') {
            $resource = 'ctor_widget_'.$slotId.'_'.substr(sha1($customUrl), 0, 10);
            $resourceCollector[] = ['resource' => $resource, 'url' => $customUrl];

            return '<PartImage x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height.'" alpha="'.$alpha.'"><Image resource="'.$resource.'"/></PartImage>';
        }

        // Цифровое время — DigitalClock / TimeText (формат, 12/24, шрифт, размер)
        if ($type === 'time' || $type === 'digital_time') {
            $sizePct = max(50.0, min(500.0, (float) ($widget['fontSize'] ?? 100)));
            $fontSize = $this->widgetFontSizeOnCanvas($sizePct, 22.0);
            $timeFormat = strtolower(trim((string) ($widget['timeFormat'] ?? 'hh_mm')));
            if (! in_array($timeFormat, ['hh_mm', 'hh_mm_ss', 'stacked'], true)) {
                $timeFormat = 'hh_mm';
            }
            $hourFormat = ((string) ($widget['hourFormat'] ?? '24')) === '12' ? '12' : '24';
            $fontStyle = strtolower(trim((string) ($widget['fontStyle'] ?? 'normal')));
            if ($fontStyle === 'system') {
                $fontStyle = 'normal'; // legacy
            }
            $fontFamilyId = strtolower(trim((string) ($widget['fontFamily'] ?? 'system')));
            $familyAttr = $this->digitalTimeFontResource($fontFamilyId, $fontStyle) ?? 'SYNC_TO_DEVICE';
            // Файл уже нужного веса → NORMAL; для system — атрибут weight.
            $weight = $familyAttr === 'SYNC_TO_DEVICE'
                ? match ($fontStyle) {
                    'light' => 'LIGHT',
                    'medium' => 'MEDIUM',
                    'bold' => 'BOLD',
                    'black' => 'BLACK',
                    default => 'NORMAL',
                }
            : 'NORMAL';
            $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
            $cy = (float) ($pos['y'] ?? 120);
            $withShadow = (bool) ($widget['shadow'] ?? false);
            $shadowAlpha = (int) max(0, min(255, (int) round($alpha * 0.45)));
            $align = $this->wffTextAlign((string) ($widget['textAlign'] ?? 'center'));
            $shadowFont = '<Font family="'.$familyAttr.'" size="'.$fontSize.'" weight="'.$weight.'" color="#ff000000"/>';
            $mainFont = '<Font family="'.$familyAttr.'" size="'.$fontSize.'" weight="'.$weight.'" color="'.$color.'"/>';

            if ($timeFormat === 'stacked') {
                $lineH = (int) max(20, round($fontSize * 1.2));
                $spacingPct = max(0.0, min(200.0, (float) ($widget['lineSpacing'] ?? 100)));
                // Базовый шаг между строками ≈ 1.05×size; 100% = как раньше по ощущению
                $step = (int) max(1, round($fontSize * 1.05 * ($spacingPct / 100.0)));
                $width = (int) max(80, round($fontSize * 2.2));
                $height = $lineH + $step;
                $x = (int) round($cx - ($width / 2));
                $y = (int) round($cy - ($height / 2));
                $buildStacked = static function (string $fontXml, int $ox, int $oy, int $a) use ($width, $height, $lineH, $step, $hourFormat, $align): string {
                    return '<Group x="'.($ox).'" y="'.($oy).'" width="'.$width.'" height="'.$height.'" name="ctor_time" alpha="'.$a.'">'
                        .'<DigitalClock x="0" y="0" width="'.$width.'" height="'.$lineH.'">'
                        .'<TimeText x="0" y="0" width="'.$width.'" height="'.$lineH.'" format="hh" hourFormat="'.$hourFormat.'" align="'.$align.'">'
                        .$fontXml
                        .'</TimeText>'
                        .'</DigitalClock>'
                        .'<DigitalClock x="0" y="'.$step.'" width="'.$width.'" height="'.$lineH.'">'
                        .'<TimeText x="0" y="0" width="'.$width.'" height="'.$lineH.'" format="mm" hourFormat="'.$hourFormat.'" align="'.$align.'">'
                        .$fontXml
                        .'</TimeText>'
                        .'</DigitalClock>'
                        .'</Group>';
                };
                $main = $buildStacked($mainFont, $x, $y, $alpha);
                if (! $withShadow) {
                    return $main;
                }

                return $buildStacked($shadowFont, $x + 3, $y + 3, $shadowAlpha).$main;
            }

            $formatAttr = $timeFormat === 'hh_mm_ss' ? 'hh:mm:ss' : 'hh:mm';
            $width = (int) max(
                $timeFormat === 'hh_mm_ss' ? 200 : 160,
                round($fontSize * ($timeFormat === 'hh_mm_ss' ? 5.4 : 4.2))
            );
            $height = (int) max(48, round($fontSize * 1.5));
            $x = (int) round($cx - ($width / 2));
            $y = (int) round($cy - ($height / 2));
            // DigitalClock в XSD WFF не допускает атрибут name (в отличие от Group/PartText).
            $buildClock = static function (string $fontXml, int $ox, int $oy, int $a) use ($width, $height, $formatAttr, $hourFormat, $align): string {
                return '<DigitalClock x="'.$ox.'" y="'.$oy.'" width="'.$width.'" height="'.$height.'" alpha="'.$a.'">'
                    .'<TimeText x="0" y="0" width="'.$width.'" height="'.$height.'" format="'.$formatAttr.'" hourFormat="'.$hourFormat.'" align="'.$align.'">'
                    .$fontXml
                    .'</TimeText>'
                    .'</DigitalClock>';
            };
            $main = $buildClock($mainFont, $x, $y, $alpha);
            if (! $withShadow) {
                return $main;
            }

            return $buildClock($shadowFont, $x + 3, $y + 3, $shadowAlpha).$main;
        }

        // Дата — PartText + Template с выражениями [DAY]/[MONTH_S]/…
        if ($type === 'date') {
            $sizePct = max(50.0, min(500.0, (float) ($widget['fontSize'] ?? 100)));
            $fontSize = $this->widgetFontSizeOnCanvas($sizePct, 18.0);
            $dateFormat = strtolower(trim((string) ($widget['dateFormat'] ?? 'dd_mm')));
            if (! in_array($dateFormat, ['dd_mm', 'dd_mmm', 'weekday', 'weekday_dd', 'weekday_dd_mmm', 'dd_mm_yyyy'], true)) {
                $dateFormat = 'dd_mm';
            }
            $fontStyle = strtolower(trim((string) ($widget['fontStyle'] ?? 'normal')));
            if ($fontStyle === 'system') {
                $fontStyle = 'normal';
            }
            $fontFamilyId = strtolower(trim((string) ($widget['fontFamily'] ?? 'system')));
            $familyAttr = $this->digitalTimeFontResource($fontFamilyId, $fontStyle) ?? 'SYNC_TO_DEVICE';
            $weight = $familyAttr === 'SYNC_TO_DEVICE'
                ? match ($fontStyle) {
                    'light' => 'LIGHT',
                    'medium' => 'MEDIUM',
                    'bold' => 'BOLD',
                    'black' => 'BLACK',
                    default => 'NORMAL',
                }
            : 'NORMAL';
            $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
            $cy = (float) ($pos['y'] ?? 330);
            $withShadow = (bool) ($widget['shadow'] ?? false);
            $shadowAlpha = (int) max(0, min(255, (int) round($alpha * 0.45)));
            $align = $this->wffTextAlign((string) ($widget['textAlign'] ?? 'center'));
            [$template, $params] = $this->dateFormatTemplate($dateFormat);
            $width = (int) max(80, round($fontSize * match ($dateFormat) {
                'dd_mm_yyyy', 'weekday_dd_mmm' => 6.5,
                'weekday_dd', 'dd_mmm' => 4.5,
                'weekday' => 3.2,
                default => 3.8,
            }));
            $height = (int) max(36, round($fontSize * 1.5));
            $x = (int) round($cx - ($width / 2));
            $y = (int) round($cy - ($height / 2));
            $paramXml = '';
            foreach ($params as $expr) {
                $paramXml .= '<Parameter expression="'.$expr.'"/>';
            }
            $buildDate = static function (string $fontOpen, string $fontClose, int $ox, int $oy, int $a, string $name) use ($width, $height, $template, $paramXml, $align): string {
                return '<PartText x="'.$ox.'" y="'.$oy.'" width="'.$width.'" height="'.$height.'" alpha="'.$a.'" name="'.$name.'">'
                    .'<Text align="'.$align.'" ellipsis="FALSE">'
                    .$fontOpen
                    .'<Template>'.$template.$paramXml.'</Template>'
                    .$fontClose
                    .'</Text>'
                    .'</PartText>';
            };
            $mainOpen = '<Font family="'.$familyAttr.'" size="'.$fontSize.'" weight="'.$weight.'" color="'.$color.'">';
            $shadowOpen = '<Font family="'.$familyAttr.'" size="'.$fontSize.'" weight="'.$weight.'" color="#ff000000">';
            $fontClose = '</Font>';
            $main = $buildDate($mainOpen, $fontClose, $x, $y, $alpha, 'ctor_date');
            if (! $withShadow) {
                return $main;
            }

            return $buildDate($shadowOpen, $fontClose, $x + 3, $y + 3, $shadowAlpha, 'ctor_date_shadow').$main;
        }

        // Произвольный / data-driven текст — PartText
        if ($type === 'text' || $type === 'label') {
            $sizePct = max(50.0, min(500.0, (float) ($widget['fontSize'] ?? 100)));
            $fontSize = $this->widgetFontSizeOnCanvas($sizePct, 16.0);
            $textSource = strtolower(trim((string) ($widget['textSource'] ?? 'free')));
            if (! in_array($textSource, ['free', 'battery', 'heart', 'steps', 'steps_goal', 'steps_percent', 'notifications', 'seconds'], true)) {
                $textSource = 'free';
            }
            $fontStyle = strtolower(trim((string) ($widget['fontStyle'] ?? 'normal')));
            if ($fontStyle === 'system') {
                $fontStyle = 'normal';
            }
            $fontFamilyId = strtolower(trim((string) ($widget['fontFamily'] ?? 'system')));
            $familyAttr = $this->digitalTimeFontResource($fontFamilyId, $fontStyle) ?? 'SYNC_TO_DEVICE';
            $weight = $familyAttr === 'SYNC_TO_DEVICE'
                ? match ($fontStyle) {
                    'light' => 'LIGHT',
                    'medium' => 'MEDIUM',
                    'bold' => 'BOLD',
                    'black' => 'BLACK',
                    default => 'NORMAL',
                }
            : 'NORMAL';
            $cx = (float) ($pos['x'] ?? self::CANVAS_SIZE / 2);
            $cy = (float) ($pos['y'] ?? 380);
            $withShadow = (bool) ($widget['shadow'] ?? false);
            $shadowAlpha = (int) max(0, min(255, (int) round($alpha * 0.45)));
            $align = $this->wffTextAlign((string) ($widget['textAlign'] ?? 'center'));
            [$innerContent, $widthMul] = $this->textWidgetInnerContent($textSource, (string) ($widget['textContent'] ?? 'Текст'));
            $width = (int) max(60, round($fontSize * $widthMul));
            $height = (int) max(32, round($fontSize * 1.5));
            $x = (int) round($cx - ($width / 2));
            $y = (int) round($cy - ($height / 2));
            $buildLabel = static function (string $fontOpen, string $fontClose, int $ox, int $oy, int $a, string $name) use ($width, $height, $innerContent, $align): string {
                return '<PartText x="'.$ox.'" y="'.$oy.'" width="'.$width.'" height="'.$height.'" alpha="'.$a.'" name="'.$name.'">'
                    .'<Text align="'.$align.'" ellipsis="FALSE">'
                    .$fontOpen
                    .$innerContent
                    .$fontClose
                    .'</Text>'
                    .'</PartText>';
            };
            $mainOpen = '<Font family="'.$familyAttr.'" size="'.$fontSize.'" weight="'.$weight.'" color="'.$color.'">';
            $shadowOpen = '<Font family="'.$familyAttr.'" size="'.$fontSize.'" weight="'.$weight.'" color="#ff000000">';
            $fontClose = '</Font>';
            $main = $buildLabel($mainOpen, $fontClose, $x, $y, $alpha, 'ctor_text_'.$slotId);
            if (! $withShadow) {
                return $main;
            }

            return $buildLabel($shadowOpen, $fontClose, $x + 3, $y + 3, $shadowAlpha, 'ctor_text_shadow_'.$slotId).$main;
        }

        $provider = $this->defaultSystemProviderForType($type);

        return '<ComplicationSlot x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height.'" slotId="'.$slotId.'" supportedTypes="SHORT_TEXT" isCustomizable="true" alpha="'.$alpha.'">'.
            '<BoundingRoundBox x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height.'" cornerRadius="8"/>'.
            '<DefaultProviderPolicy defaultSystemProvider="'.$provider.'" defaultSystemProviderType="SHORT_TEXT"/>'.
            '<Complication type="SHORT_TEXT"><PartText x="'.$x.'" y="'.$y.'" width="'.$width.'" height="'.$height.'" alpha="'.$alpha.'"><Text align="CENTER" ellipsis="true"><Font family="SYNC_TO_DEVICE" size="14" color="'.$color.'"><Template>%s<Parameter expression="[COMPLICATION.TEXT]"/></Template></Font></Text></PartText></Complication>'.
            '</ComplicationSlot>';
    }

    private function wffTextAlign(string $align): string
    {
        return match (strtolower(trim($align))) {
            'left', 'start' => 'START',
            'right', 'end' => 'END',
            default => 'CENTER',
        };
    }

    /**
     * Шаблон и параметры WFF для формата даты.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function dateFormatTemplate(string $dateFormat): array
    {
        return match ($dateFormat) {
            'dd_mmm' => ['%s %s', ['[DAY]', '[MONTH_S]']],
            'weekday' => ['%s', ['[DAY_OF_WEEK_S]']],
            'weekday_dd' => ['%s %s', ['[DAY_OF_WEEK_S]', '[DAY]']],
            'weekday_dd_mmm' => ['%s, %s %s', ['[DAY_OF_WEEK_S]', '[DAY]', '[MONTH_S]']],
            'dd_mm_yyyy' => ['%s.%s.%s', ['[DAY_Z]', '[MONTH_Z]', '[YEAR]']],
            default => ['%s.%s', ['[DAY_Z]', '[MONTH_Z]']], // dd_mm
        };
    }

    /**
     * Внутренность Font для текстового виджета + множитель ширины.
     *
     * @return array{0: string, 1: float}
     */
    private function textWidgetInnerContent(string $textSource, string $freeText): array
    {
        return match ($textSource) {
            'battery' => ['<Template>%s%%<Parameter expression="[BATTERY_PERCENT]"/></Template>', 3.5],
            'heart' => ['<Template>%s<Parameter expression="round([HEART_RATE])"/></Template>', 3.0],
            'steps' => ['<Template>%s<Parameter expression="[STEP_COUNT]"/></Template>', 4.5],
            'steps_goal' => ['<Template>%s<Parameter expression="[STEP_GOAL]"/></Template>', 4.5],
            'steps_percent' => ['<Template>%s%%<Parameter expression="[STEP_PERCENT]"/></Template>', 3.5],
            'notifications' => ['<Template>%s<Parameter expression="[UNREAD_NOTIFICATION_COUNT]"/></Template>', 3.0],
            'seconds' => ['<Template>%s<Parameter expression="[SECOND_Z]"/></Template>', 2.5],
            default => [
                htmlspecialchars(mb_substr(trim($freeText) !== '' ? trim($freeText) : 'Текст', 0, 48), ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                max(3.0, min(8.0, 0.55 * mb_strlen(trim($freeText) !== '' ? trim($freeText) : 'Текст') + 1.5)),
            ],
        };
    }

    /**
     * Имя TTF в res/font для семейства + начертания; null = SYNC_TO_DEVICE.
     * Встроенные семейства + активные ассеты type=font (slug).
     */
    private function digitalTimeFontResource(string $familyId, string $styleId): ?string
    {
        $familyId = strtolower(trim($familyId));
        if ($familyId === '' || $familyId === 'system') {
            return null;
        }
        $map = [
            'roboto' => 'ctor_roboto',
            'opensans' => 'ctor_opensans',
            'montserrat' => 'ctor_montserrat',
            'manrope' => 'ctor_manrope',
            'nunito' => 'ctor_nunito',
            'raleway' => 'ctor_raleway',
            'rubik' => 'ctor_rubik',
            'oswald' => 'ctor_oswald',
            'comfortaa' => 'ctor_comfortaa',
            'orbitron' => 'ctor_orbitron',
            'unbounded' => 'ctor_unbounded',
            'playfair' => 'ctor_playfair',
            'philosopher' => 'ctor_philosopher',
            'dseg' => 'ctor_dseg',
            'caveat' => 'ctor_caveat',
        ];
        $base = $map[$familyId] ?? null;
        if ($base === null) {
            $base = $this->catalogFontResourceBase($familyId);
            if ($base === null) {
                return null;
            }
        }
        $style = strtolower(trim($styleId));
        if ($style === 'system') {
            $style = 'normal';
        }
        if (! in_array($style, ['light', 'medium', 'bold', 'black'], true)) {
            return $base;
        }

        return $base.'_'.$style;
    }

    /**
     * Базовое имя ресурса для шрифта из каталога ассетов (ctor_{slug}).
     */
    private function catalogFontResourceBase(string $familyId): ?string
    {
        $safe = preg_replace('/[^a-z0-9_]+/', '', str_replace('-', '_', $familyId)) ?: '';
        if ($safe === '') {
            return null;
        }
        try {
            $exists = \App\Models\ConstructorAsset::query()
                ->where('type', \App\Models\ConstructorAsset::TYPE_FONT)
                ->where('slug', $familyId)
                ->where('is_active', true)
                ->exists();
        } catch (\Throwable) {
            return null;
        }
        if (! $exists) {
            return null;
        }

        return 'ctor_'.$safe;
    }

    /**
     * URL файла шрифта из каталога для ресурса ctor_{slug}[_weight].
     */
    private function catalogFontSourceUrl(string $resourceName): ?string
    {
        if (! str_starts_with($resourceName, 'ctor_')) {
            return null;
        }
        $rest = substr($resourceName, 5);
        $weight = 'normal';
        foreach (['light', 'medium', 'bold', 'black'] as $w) {
            if (str_ends_with($rest, '_'.$w)) {
                $weight = $w;
                $rest = substr($rest, 0, -strlen('_'.$w));
                break;
            }
        }
        $slugCandidates = [$rest, str_replace('_', '-', $rest)];
        try {
            $asset = \App\Models\ConstructorAsset::query()
                ->where('type', \App\Models\ConstructorAsset::TYPE_FONT)
                ->where('is_active', true)
                ->where(function ($q) use ($slugCandidates) {
                    $q->whereIn('slug', $slugCandidates);
                })
                ->first();
        } catch (\Throwable) {
            return null;
        }
        if ($asset === null) {
            return null;
        }
        $meta = is_array($asset->meta) ? $asset->meta : [];
        $weights = is_array($meta['weights'] ?? null) ? $meta['weights'] : [];
        $url = trim((string) ($weights[$weight] ?? ''));
        if ($url === '' && $weight !== 'normal') {
            $url = trim((string) ($weights['normal'] ?? ''));
        }
        if ($url === '') {
            $url = trim((string) $asset->file_url);
        }

        return $url !== '' ? $url : null;
    }

    /**
     * Копирует выбранный TTF цифрового времени в res/font (имя = family в WFF).
     * Сначала локальный каталог resources/…/fonts, иначе скачивание из constructor_assets.
     *
     * @return array{success: bool, resources?: list<string>, errors?: list<string>}
     */
    private function ensureDigitalTimeFonts(string $decodedDir, array $design): array
    {
        $needed = [];
        foreach ($design['widgets'] ?? [] as $widget) {
            if (! is_array($widget) || ! (bool) ($widget['enabled'] ?? false)) {
                continue;
            }
            $type = (string) ($widget['type'] ?? '');
            if ($type !== 'time' && $type !== 'digital_time' && $type !== 'date' && $type !== 'text' && $type !== 'label') {
                continue;
            }
            $familyId = strtolower(trim((string) ($widget['fontFamily'] ?? 'system')));
            $styleId = strtolower(trim((string) ($widget['fontStyle'] ?? 'normal')));
            $resource = $this->digitalTimeFontResource($familyId, $styleId);
            if ($resource !== null) {
                $needed[$resource] = true;
            }
        }
        foreach ($design['complications'] ?? [] as $comp) {
            if (! is_array($comp) || ! (bool) ($comp['enabled'] ?? false)) {
                continue;
            }
            foreach (['title', 'text'] as $partKey) {
                $part = is_array($comp[$partKey] ?? null) ? $comp[$partKey] : [];
                $familyId = strtolower(trim((string) ($part['fontFamily'] ?? 'system')));
                $styleId = strtolower(trim((string) ($part['fontStyle'] ?? 'normal')));
                $resource = $this->digitalTimeFontResource($familyId, $styleId);
                if ($resource !== null) {
                    $needed[$resource] = true;
                }
            }
        }
        if ($needed === []) {
            return ['success' => true, 'resources' => []];
        }

        $fontDir = $decodedDir.'/res/font';
        if (! is_dir($fontDir) && ! @mkdir($fontDir, 0755, true) && ! is_dir($fontDir)) {
            return ['success' => false, 'errors' => ['constructor_font_dir_failed']];
        }

        $sourceDir = resource_path('watchface-constructor/fonts');
        $copied = [];
        foreach (array_keys($needed) as $resourceName) {
            $dst = $fontDir.'/'.$resourceName.'.ttf';
            $src = $sourceDir.'/'.$resourceName.'.ttf';
            if (! is_file($src)) {
                $base = preg_replace('/_(light|medium|bold|black)$/', '', $resourceName) ?: $resourceName;
                $src = $sourceDir.'/'.$base.'.ttf';
            }
            if (is_file($src)) {
                if (! @copy($src, $dst)) {
                    return ['success' => false, 'errors' => ['constructor_font_copy_failed', $resourceName]];
                }
                $copied[] = $resourceName;

                continue;
            }

            $remoteUrl = $this->catalogFontSourceUrl($resourceName);
            if ($remoteUrl === null || ! $this->isDownloadableResourceUrl($remoteUrl)) {
                return ['success' => false, 'errors' => ['constructor_font_missing', $resourceName]];
            }
            $downloaded = $this->downloadBinaryToPath($remoteUrl, $dst);
            if (! $downloaded) {
                return ['success' => false, 'errors' => ['constructor_font_download_failed', $resourceName]];
            }
            $copied[] = $resourceName;
        }

        return ['success' => true, 'resources' => $copied];
    }

    /**
     * Дефолтные стрелки — белые PNG на весь холст 450×450 (как в превью: hour≈0.45R, minute≈0.65R).
     * pivot по центру; tintColor в watchface.xml задаёт цвет.
     *
     * Учитывает интерактив, AOD и варианты handsStyleOptions: иначе в XML может
     * остаться ctor_*_default без PNG в пакете (валидатор WFF падает).
     *
     * @return array{success: bool, resources?: array<int, string>, errors?: array<int, string>}
     */
    private function ensureDefaultHandDrawables(string $drawableDir, array $design): array
    {
        $handSets = [$design];
        $aod = is_array($design['aod'] ?? null) ? $design['aod'] : null;
        if (is_array($aod)) {
            $handSets[] = $aod;
        }
        foreach ($this->normalizeHandsStyleOptions($design['handsStyleOptions'] ?? []) as $opt) {
            $handSets[] = $opt;
        }

        $needsHour = false;
        $needsMinute = false;
        $needsSecond = false;
        $hourHand = [];
        $minuteHand = [];
        $secondHand = [];
        $otherHandsNeedingDefault = [];

        foreach ($handSets as $set) {
            if (! is_array($set)) {
                continue;
            }
            foreach ($set['handHours'] ?? [] as $hand) {
                if (! is_array($hand) || ! $this->handNeedsDefaultDrawable($hand)) {
                    continue;
                }
                $needsHour = true;
                if ($hourHand === []) {
                    $hourHand = $hand;
                }
            }
            foreach ($set['handMinutes'] ?? [] as $hand) {
                if (! is_array($hand) || ! $this->handNeedsDefaultDrawable($hand)) {
                    continue;
                }
                $needsMinute = true;
                if ($minuteHand === []) {
                    $minuteHand = $hand;
                }
            }
            $secondMotion = strtolower(trim((string) ($set['handsSecondMotion'] ?? 'sweep')));
            if ($secondMotion !== 'off') {
                foreach ($set['handSeconds'] ?? [] as $hand) {
                    if (! is_array($hand) || ! $this->handNeedsDefaultDrawable($hand)) {
                        continue;
                    }
                    $needsSecond = true;
                    if ($secondHand === []) {
                        $secondHand = $hand;
                    }
                }
            }
            foreach ($set['handOthers'] ?? [] as $hand) {
                if (! is_array($hand) || ! $this->handNeedsDefaultDrawable($hand)) {
                    continue;
                }
                $name = $this->otherHandResourceName($hand);
                if (! isset($otherHandsNeedingDefault[$name])) {
                    $otherHandsNeedingDefault[$name] = $hand;
                }
            }
        }

        // Убрать устаревшие vector XML из drawable и drawable-nodpi
        foreach (['ctor_hour_default.xml', 'ctor_minute_default.xml', 'ctor_second_default.xml', 'ctor_other_default.xml'] as $legacy) {
            foreach ([$drawableDir.'/'.$legacy, dirname($drawableDir).'/drawable/'.$legacy] as $legacyPath) {
                if (is_file($legacyPath)) {
                    @unlink($legacyPath);
                }
            }
        }

        $resources = [];
        if ($needsHour) {
            if (! $this->writeDefaultHandPng(
                $drawableDir.'/ctor_hour_default.png',
                max(2, (int) round(8 * $this->handThicknessMul($hourHand))),
                0.45 * $this->handLengthMul($hourHand),
                (bool) ($hourHand['roundedCaps'] ?? true)
            )) {
                return ['success' => false, 'errors' => ['constructor_default_hand_png_failed', 'ctor_hour_default']];
            }
            $resources[] = 'ctor_hour_default';
        }
        if ($needsMinute) {
            if (! $this->writeDefaultHandPng(
                $drawableDir.'/ctor_minute_default.png',
                max(2, (int) round(5 * $this->handThicknessMul($minuteHand))),
                0.65 * $this->handLengthMul($minuteHand),
                (bool) ($minuteHand['roundedCaps'] ?? true)
            )) {
                return ['success' => false, 'errors' => ['constructor_default_hand_png_failed', 'ctor_minute_default']];
            }
            $resources[] = 'ctor_minute_default';
        }
        if ($needsSecond) {
            if (! $this->writeDefaultHandPng(
                $drawableDir.'/ctor_second_default.png',
                max(2, (int) round(3 * $this->handThicknessMul($secondHand))),
                0.72 * $this->handLengthMul($secondHand),
                (bool) ($secondHand['roundedCaps'] ?? true)
            )) {
                return ['success' => false, 'errors' => ['constructor_default_hand_png_failed', 'ctor_second_default']];
            }
            $resources[] = 'ctor_second_default';
        }
        foreach ($otherHandsNeedingDefault as $name => $hand) {
            if (! $this->writeDefaultHandPng(
                $drawableDir.'/'.$name.'.png',
                max(2, (int) round(4 * $this->handThicknessMul($hand))),
                0.58 * $this->handLengthMul($hand),
                (bool) ($hand['roundedCaps'] ?? true)
            )) {
                return ['success' => false, 'errors' => ['constructor_default_hand_png_failed', $name]];
            }
            $resources[] = $name;
        }

        return ['success' => true, 'resources' => $resources];
    }

    /**
     * Нужен ли PNG ctor_*_default: нет URL или URL нельзя скачать
     * (тогда в XML остаётся resource="ctor_*_default").
     *
     * @param  array<string,mixed>  $hand
     */
    private function handNeedsDefaultDrawable(array $hand): bool
    {
        if (! (bool) ($hand['enabled'] ?? false)) {
            return false;
        }
        $url = trim((string) ($hand['customImageUrl'] ?? ''));
        if ($url === '') {
            return true;
        }

        return ! $this->isDownloadableResourceUrl($url);
    }

    /**
     * Рисует белую стрелку вверх от центра на прозрачном холсте CANVAS_SIZE (pivot 0.5/0.5).
     *
     * @param  bool  $roundedCaps  закруглённый кончик (ellipse) или прямоугольный «с углами»
     */
    private function writeDefaultHandPng(string $path, int $thickness, float $lengthFraction, bool $roundedCaps = true): bool
    {
        if (! function_exists('imagecreatetruecolor')) {
            return false;
        }

        $size = self::CANVAS_SIZE;
        $img = imagecreatetruecolor($size, $size);
        if ($img === false) {
            return false;
        }

        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);

        $white = imagecolorallocatealpha($img, 255, 255, 255, 0);
        $cx = (int) ($size / 2);
        $cy = (int) ($size / 2);
        $length = (int) round(($size / 2) * max(0.005, min(0.9, $lengthFraction)));
        $length = max(1, $length);

        $half = max(1, (int) floor($thickness / 2));
        $tipY = $cy - $length;
        $bodyTop = $roundedCaps ? $tipY + $half : $tipY;
        imagefilledrectangle(
            $img,
            $cx - $half,
            $bodyTop,
            $cx + $half,
            $cy + (int) round($thickness * 1.2),
            $white
        );
        if ($roundedCaps) {
            $cap = max(2, $thickness);
            imagefilledellipse($img, $cx, $tipY, $cap, $cap, $white);
        }
        // Центральный круг (ось), как точка в превью
        imagefilledellipse($img, $cx, $cy, 16, 16, $white);

        $ok = imagepng($img, $path);
        imagedestroy($img);

        return $ok !== false && is_file($path);
    }

    /**
     * Белые PNG-иконки для tintColor (battery, heart, pulse, steps…).
     *
     * @return array{success: bool, resources?: array<int, string>, errors?: array<int, string>}
     */
    private function ensureIconDrawables(string $drawableDir, array $design): array
    {
        $needed = [];
        foreach ($design['icons'] ?? [] as $icon) {
            if (! is_array($icon) || ! (bool) ($icon['enabled'] ?? false)) {
                continue;
            }
            $customUrl = trim((string) ($icon['customImageUrl'] ?? ''));
            if ($customUrl !== '' && $this->isDownloadableResourceUrl($customUrl)) {
                continue; // качается через resourceCollector
            }
            $type = strtolower(trim((string) ($icon['icon'] ?? 'battery')));
            $allowed = ['battery', 'heart', 'pulse', 'steps', 'steps_goal', 'notifications', 'calendar'];
            if (! in_array($type, $allowed, true)) {
                $type = 'battery';
            }
            $needed[$type] = true;
        }
        if ($needed === []) {
            return ['success' => true, 'resources' => []];
        }

        $resources = [];
        foreach (array_keys($needed) as $type) {
            $name = 'ctor_icon_'.$type;
            $path = $drawableDir.'/'.$name.'.png';
            if (! $this->writeIconPng($path, $type)) {
                return ['success' => false, 'errors' => ['constructor_icon_png_failed', $name]];
            }
            $resources[] = $name;
        }

        return ['success' => true, 'resources' => $resources];
    }

    private function writeIconPng(string $path, string $type): bool
    {
        if (! function_exists('imagecreatetruecolor')) {
            return false;
        }

        $size = 128;
        $img = imagecreatetruecolor($size, $size);
        if ($img === false) {
            return false;
        }

        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);
        $white = imagecolorallocatealpha($img, 255, 255, 255, 0);
        $cx = (int) ($size / 2);
        $cy = (int) ($size / 2);
        $s = (int) round($size * 0.78);
        $half = (int) round($s / 2);

        switch ($type) {
            case 'heart':
                $points = [];
                for ($i = 0; $i <= 64; $i++) {
                    $t = $i / 64.0 * 2.0 * M_PI;
                    // кардиоида / сердце
                    $x = 16 * pow(sin($t), 3);
                    $y = -(13 * cos($t) - 5 * cos(2 * $t) - 2 * cos(3 * $t) - cos(4 * $t));
                    $points[] = (int) round($cx + $x * ($half / 18.0));
                    $points[] = (int) round($cy + $y * ($half / 18.0));
                }
                imagefilledpolygon($img, $points, $white);
                break;
            case 'pulse':
                imagesetthickness($img, max(3, (int) round($size * 0.06)));
                $pts = [
                    [$cx - $half, $cy],
                    [$cx - (int) ($half * 0.45), $cy],
                    [$cx - (int) ($half * 0.2), $cy - (int) ($half * 0.65)],
                    [$cx + (int) ($half * 0.05), $cy + (int) ($half * 0.7)],
                    [$cx + (int) ($half * 0.35), $cy - (int) ($half * 0.25)],
                    [$cx + (int) ($half * 0.55), $cy],
                    [$cx + $half, $cy],
                ];
                for ($i = 0; $i < count($pts) - 1; $i++) {
                    imageline($img, $pts[$i][0], $pts[$i][1], $pts[$i + 1][0], $pts[$i + 1][1], $white);
                }
                imagesetthickness($img, 1);
                break;
            case 'steps':
            case 'steps_goal':
                imagefilledellipse($img, $cx - (int) ($half * 0.4), $cy, (int) ($half * 0.55), (int) ($half * 1.1), $white);
                imagefilledellipse($img, $cx + (int) ($half * 0.4), $cy + (int) ($half * 0.15), (int) ($half * 0.55), (int) ($half * 1.1), $white);
                if ($type === 'steps_goal') {
                    imagesetthickness($img, max(2, (int) round($size * 0.04)));
                    imageellipse($img, $cx, $cy - (int) ($half * 0.85), (int) ($half * 0.35), (int) ($half * 0.35), $white);
                    imagesetthickness($img, 1);
                }
                break;
            case 'notifications':
                $bw = (int) ($half * 1.1);
                $bh = (int) ($half * 1.0);
                imagefilledellipse($img, $cx, $cy - (int) ($half * 0.15), $bw, $bh, $white);
                $poly = [
                    $cx - (int) ($half * 0.75), $cy + (int) ($half * 0.25),
                    $cx + (int) ($half * 0.75), $cy + (int) ($half * 0.25),
                    $cx + (int) ($half * 0.55), $cy + (int) ($half * 0.55),
                    $cx - (int) ($half * 0.55), $cy + (int) ($half * 0.55),
                ];
                imagefilledpolygon($img, $poly, $white);
                imagefilledellipse($img, $cx, $cy + (int) ($half * 0.7), (int) ($half * 0.55), (int) ($half * 0.28), $white);
                break;
            case 'calendar':
                imagesetthickness($img, max(3, (int) round($size * 0.06)));
                $l = $cx - (int) ($half * 0.7);
                $t = $cy - (int) ($half * 0.45);
                $r = $cx + (int) ($half * 0.7);
                $b = $cy + (int) ($half * 0.75);
                imagerectangle($img, $l, $t, $r, $b, $white);
                imageline($img, $l, $cy - (int) ($half * 0.15), $r, $cy - (int) ($half * 0.15), $white);
                imageline($img, $cx - (int) ($half * 0.35), $cy - (int) ($half * 0.7), $cx - (int) ($half * 0.35), $cy - (int) ($half * 0.35), $white);
                imageline($img, $cx + (int) ($half * 0.35), $cy - (int) ($half * 0.7), $cx + (int) ($half * 0.35), $cy - (int) ($half * 0.35), $white);
                imagefilledellipse($img, $cx - (int) ($half * 0.25), $cy + (int) ($half * 0.25), (int) ($half * 0.22), (int) ($half * 0.22), $white);
                imagefilledellipse($img, $cx + (int) ($half * 0.25), $cy + (int) ($half * 0.25), (int) ($half * 0.22), (int) ($half * 0.22), $white);
                imagesetthickness($img, 1);
                break;
            default: // battery
                imagesetthickness($img, max(3, (int) round($size * 0.06)));
                $bw = (int) ($half * 1.1);
                $bh = (int) ($half * 1.5);
                $l = $cx - (int) ($bw / 2);
                $t = $cy - (int) ($bh / 2) + (int) ($half * 0.08);
                imagerectangle($img, $l, $t, $l + $bw, $t + $bh, $white);
                imagefilledrectangle(
                    $img,
                    $cx - (int) ($bw * 0.22),
                    $t - (int) ($half * 0.18),
                    $cx + (int) ($bw * 0.22),
                    $t,
                    $white
                );
                imagefilledrectangle(
                    $img,
                    $cx - (int) ($bw * 0.32),
                    $cy - (int) ($bh * 0.1),
                    $cx + (int) ($bw * 0.32),
                    $cy + (int) ($bh * 0.35),
                    $white
                );
                imagesetthickness($img, 1);
                break;
        }

        $ok = imagepng($img, $path);
        imagedestroy($img);

        return $ok !== false && is_file($path);
    }

    /**
     * @param  array{color?:string,fill_opacity?:float}|null  $fillTint
     */
    private function saveDrawableFromUrl(
        string $drawableDir,
        string $resourceName,
        string $url,
        string $role = 'generic',
        ?array $fillTint = null
    ): array {
        if (! $this->isDownloadableResourceUrl($url)) {
            return ['success' => false];
        }

        $resourceName = preg_replace('/[^a-z0-9_]/', '_', strtolower($resourceName ?? '')) ?: 'ctor_res_'.substr(sha1($url), 0, 8);
        $binary = $this->readBinaryFromUrl($url);
        if ($binary === null) {
            return ['success' => false];
        }

        // WFF надёжно ест PNG; WebP/JPEG и неквадратный фон выглядят иначе, чем Crop в превью.
        // Индексы/иконки/стрелки — через каталожные нормализаторы (прозрачный фон + contain в квадрат).
        $png = match ($role) {
            'indices' => (new ConstructorIndicesNormalizer)->toTransparentPng($binary),
            'icon' => (new ConstructorIconNormalizer)->toTransparentPng($binary),
            'hand' => (new ConstructorHandNormalizer)->toTransparentSquarePng(
                $binary,
                ConstructorHandNormalizer::SIZE
            ),
            'hand_other' => (new ConstructorHandNormalizer)->toTransparentSquarePng(
                $binary,
                ConstructorHandNormalizer::SIZE_OTHER
            ),
            default => $this->normalizeImageToPng($binary, $role === 'background'),
        };
        if ($png === null) {
            return ['success' => false];
        }

        // Заливка стрелок: запекаем в PNG (как превью Android), без tintColor в XML.
        if (is_array($fillTint) && in_array($role, ['hand', 'hand_other', 'indices'], true)) {
            $fillOpacity = max(0.0, min(100.0, (float) ($fillTint['fill_opacity'] ?? 0)));
            $color = (string) ($fillTint['color'] ?? '#ffffffff');
            if ($fillOpacity >= 0.5) {
                $baked = $this->applyFillOpacityTintToPng($png, $color, $fillOpacity);
                if ($baked !== null) {
                    $png = $baked;
                }
            }
        }

        // Убрать одноименные ресурсы другого формата (webp/jpg) из шаблона/прошлой сборки
        foreach (glob($drawableDir.'/'.$resourceName.'.*') ?: [] as $existing) {
            @unlink($existing);
        }

        $path = $drawableDir.'/'.$resourceName.'.png';
        if (@file_put_contents($path, $png) === false) {
            return ['success' => false];
        }

        return ['success' => true];
    }

    /**
     * SrcIn-заливка цветом с силой fillOpacity % (как Compose ColorFilter.tint + blend в превью).
     * Сохраняет alpha исходного PNG.
     */
    private function applyFillOpacityTintToPng(string $pngBinary, string $colorHex, float $fillOpacity): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) {
            return null;
        }
        $fillAmt = max(0.0, min(1.0, $fillOpacity / 100.0));
        if ($fillAmt < 0.005) {
            return $pngBinary;
        }

        $src = @imagecreatefromstring($pngBinary);
        if ($src === false) {
            return null;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        if ($w < 1 || $h < 1) {
            imagedestroy($src);

            return null;
        }

        imagealphablending($src, false);
        imagesavealpha($src, true);

        [$tr, $tg, $tb] = $this->hexToRgbBytes($this->normalizeColor($colorHex));
        $dst = imagecreatetruecolor($w, $h);
        if ($dst === false) {
            imagedestroy($src);

            return null;
        }
        imagealphablending($dst, false);
        imagesavealpha($dst, true);

        $keepOriginal = 1.0 - $fillAmt;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($src, $x, $y);
                $a = ($rgba & 0x7F000000) >> 24;
                if ($a >= 127) {
                    imagesetpixel($dst, $x, $y, imagecolorallocatealpha($dst, 0, 0, 0, 127));

                    continue;
                }
                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;
                $outR = (int) round($r * $keepOriginal + $tr * $fillAmt);
                $outG = (int) round($g * $keepOriginal + $tg * $fillAmt);
                $outB = (int) round($b * $keepOriginal + $tb * $fillAmt);
                imagesetpixel(
                    $dst,
                    $x,
                    $y,
                    imagecolorallocatealpha($dst, $outR, $outG, $outB, $a)
                );
            }
        }
        imagedestroy($src);

        ob_start();
        $ok = imagepng($dst, null, 6);
        $out = ob_get_clean();
        imagedestroy($dst);

        if ($ok === false || $out === false || $out === '') {
            return null;
        }

        return $out;
    }

    /**
     * Декодирует PNG/JPEG/WebP → PNG. Для фона: center-crop в квадрат и resize 450×450 (как ContentScale.Crop).
     * Важно: без imagesavealpha GD при imagepng превращает прозрачные пиксели в непрозрачный чёрный.
     */
    private function normalizeImageToPng(string $binary, bool $centerCropToCanvas): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagepng')) {
            return null;
        }

        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return null;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw < 1 || $sh < 1) {
            imagedestroy($src);

            return null;
        }

        if ($centerCropToCanvas) {
            $side = min($sw, $sh);
            $sx = (int) floor(($sw - $side) / 2);
            $sy = (int) floor(($sh - $side) / 2);
            $dstSize = self::CANVAS_SIZE;
            $dst = imagecreatetruecolor($dstSize, $dstSize);
            if ($dst === false) {
                imagedestroy($src);

                return null;
            }
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefill($dst, 0, 0, $transparent);
            // alphablending=false: копируем с альфой, иначе прозрачность «запекается» в чёрный
            imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $dstSize, $dstSize, $side, $side);
            imagedestroy($src);
            $src = $dst;
        } else {
            imagealphablending($src, false);
            imagesavealpha($src, true);
        }

        ob_start();
        $ok = imagepng($src, null, 6);
        $png = ob_get_clean();
        imagedestroy($src);

        if ($ok === false || $png === false || $png === '') {
            return null;
        }

        return $png;
    }

    private function readBinaryFromUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        if (preg_match('#/storage/uploads/([^?\#]+)#', $url, $m)) {
            $filename = basename($m[1]);
            $local = storage_path('app/public/uploads/'.$filename);
            if (is_file($local)) {
                $bin = @file_get_contents($local);
                if ($bin !== false) {
                    return $bin;
                }
            }
        }

        if (str_starts_with($url, '/storage/uploads/')) {
            $filename = basename($url);
            $local = storage_path('app/public/uploads/'.$filename);
            if (is_file($local)) {
                $bin = @file_get_contents($local);
                if ($bin !== false) {
                    return $bin;
                }
            }
        }

        $ctx = stream_context_create([
            'http' => ['timeout' => 15],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $bin = @file_get_contents($url, false, $ctx);

        return $bin === false ? null : $bin;
    }

    private function downloadBinaryToPath(string $url, string $destinationPath): bool
    {
        $bin = $this->readBinaryFromUrl($url);
        if ($bin === null || $bin === '') {
            return false;
        }
        $dir = dirname($destinationPath);
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return false;
        }

        return @file_put_contents($destinationPath, $bin) !== false;
    }

    private function detectImageExtension(string $url, string $binary): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            return $ext === 'jpeg' ? 'jpg' : $ext;
        }

        $sig = substr($binary, 0, 12);
        if (str_starts_with($sig, "\x89PNG")) {
            return 'png';
        }
        if (str_starts_with($sig, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($sig, 'RIFF') && str_contains(substr($sig, 0, 12), 'WEBP')) {
            return 'webp';
        }

        return null;
    }

    private function indexById($items): array
    {
        $result = [];
        if (! is_array($items)) {
            return $result;
        }
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $result[$id] = $item;
        }

        return $result;
    }

    /**
     * Системные провайдеры WFF для ComplicationSlot.
     * dataType из конструктора — id провайдера или legacy-алиас (battery, weather, …).
     */
    private function defaultSystemProviderForType(string $type): string
    {
        $raw = strtoupper(trim($type));
        $legacy = [
            'DATE' => 'DAY_AND_DATE',
            'STEPS' => 'STEP_COUNT',
            'WEATHER' => 'SUNRISE_SUNSET',
            'BATTERY' => 'WATCH_BATTERY',
            'HEART' => 'HEART_RATE',
        ];
        if (isset($legacy[$raw])) {
            return $legacy[$raw];
        }
        $allowed = [
            'WATCH_BATTERY',
            'STEP_COUNT',
            'HEART_RATE',
            'DAY_AND_DATE',
            'DATE',
            'DAY_OF_WEEK',
            'TIME_AND_DATE',
            'SUNRISE_SUNSET',
            'WORLD_CLOCK',
            'UNREAD_NOTIFICATION_COUNT',
            'NEXT_EVENT',
            'APP_SHORTCUT',
            'FAVORITE_CONTACT',
            'EMPTY',
        ];
        if (in_array($raw, $allowed, true)) {
            return $raw;
        }

        return 'WATCH_BATTERY';
    }

    /** Демо-значения для превью усложнения (PNG). */
    private function complicationPreviewSamples(string $dataType): array
    {
        $provider = $this->defaultSystemProviderForType($dataType);

        return match ($provider) {
            'HEART_RATE' => ['BPM', '72', 'heart'],
            'STEP_COUNT' => ['STEPS', '4.2K', 'steps'],
            'DAY_AND_DATE', 'DATE', 'DAY_OF_WEEK', 'TIME_AND_DATE' => ['MON', '19', 'calendar'],
            'SUNRISE_SUNSET' => ['SUN', '06:42', 'notifications'],
            'WORLD_CLOCK' => ['TZ', 'NYC', 'notifications'],
            'UNREAD_NOTIFICATION_COUNT' => ['NTF', '3', 'notifications'],
            'NEXT_EVENT' => ['EVT', '14:00', 'calendar'],
            'APP_SHORTCUT' => ['APP', '…', 'notifications'],
            'FAVORITE_CONTACT' => ['TEL', '…', 'notifications'],
            'EMPTY' => ['—', '—', 'notifications'],
            default => ['BAT', '85%', 'battery'],
        };
    }

    private function saveGeneratedStyleIcon(string $nodpiDir, string $resourceName, array $opt): bool
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagepng')) {
            return false;
        }
        $size = 96;
        $img = imagecreatetruecolor($size, $size);
        if ($img === false) {
            return false;
        }
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);

        $type = $opt['type'] ?? 'color';
        $cx = (int) ($size / 2);
        $cy = (int) ($size / 2);
        $r = (int) ($size / 2) - 2;

        if ($type === 'indices') {
            $bg = imagecolorallocate($img, 26, 26, 46);
            imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $bg);
            $layers = is_array($opt['layers'] ?? null) ? $opt['layers'] : [];
            $scale = $size / self::CANVAS_SIZE;
            foreach ($layers as $layer) {
                if (! is_array($layer) || ! (bool) ($layer['enabled'] ?? true)) {
                    continue;
                }
                $idxR = $this->indicesRadiusPx((float) ($layer['radius'] ?? 84)) * $scale;
                $pos = is_array($layer['position'] ?? null) ? $layer['position'] : [];
                $icx = (int) round(((float) ($pos['x'] ?? self::CANVAS_SIZE / 2)) * $scale);
                $icy = (int) round(((float) ($pos['y'] ?? self::CANVAS_SIZE / 2)) * $scale);
                [$ir, $ig, $ib] = $this->hexToRgbBytes($this->normalizeColor((string) ($layer['color'] ?? '#ffffff')));
                $idxColor = imagecolorallocate($img, $ir, $ig, $ib);
                $style = strtolower(trim((string) ($layer['style'] ?? 'dots')));
                for ($i = 0; $i < 12; $i++) {
                    $angle = deg2rad($i * 30 - 90);
                    $x = (int) round($icx + cos($angle) * $idxR);
                    $y = (int) round($icy + sin($angle) * $idxR);
                    if ($style === 'ticks' || $style === 'bars') {
                        $len = ($style === 'bars' ? (($i % 3 === 0) ? 6 : 3) : (($i % 3 === 0) ? 5 : 3));
                        $x2 = (int) round($icx + cos($angle) * max(2, $idxR - $len));
                        $y2 = (int) round($icy + sin($angle) * max(2, $idxR - $len));
                        imagesetthickness($img, ($i % 3 === 0) ? 2 : 1);
                        imageline($img, $x2, $y2, $x, $y, $idxColor);
                        imagesetthickness($img, 1);
                    } else {
                        $dot = ($i % 3 === 0) ? 4 : 2;
                        imagefilledellipse($img, $x, $y, $dot * 2, $dot * 2, $idxColor);
                    }
                }
            }
        } elseif ($type === 'hands') {
            $bg = imagecolorallocate($img, 26, 26, 46);
            imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $bg);
            $hour = is_array($opt['handHours'][0] ?? null) ? $opt['handHours'][0] : [];
            $minute = is_array($opt['handMinutes'][0] ?? null) ? $opt['handMinutes'][0] : [];
            $second = is_array($opt['handSeconds'][0] ?? null) ? $opt['handSeconds'][0] : [];
            $motion = strtolower(trim((string) ($opt['handsSecondMotion'] ?? 'sweep')));
            [$hr, $hg, $hb] = $this->hexToRgbBytes($this->normalizeColor((string) ($hour['color'] ?? '#ffffff')));
            [$mr, $mg, $mb] = $this->hexToRgbBytes($this->normalizeColor((string) ($minute['color'] ?? '#e0e0e0')));
            [$sr, $sg, $sb] = $this->hexToRgbBytes($this->normalizeColor((string) ($second['color'] ?? '#ef4444')));
            $hourColor = imagecolorallocate($img, $hr, $hg, $hb);
            $minuteColor = imagecolorallocate($img, $mr, $mg, $mb);
            $secondColor = imagecolorallocate($img, $sr, $sg, $sb);
            imagesetthickness($img, 3);
            imageline($img, $cx, $cy, $cx + (int) ($r * 0.45), $cy - (int) ($r * 0.25), $hourColor);
            imagesetthickness($img, 2);
            imageline($img, $cx, $cy, $cx - (int) ($r * 0.15), $cy - (int) ($r * 0.55), $minuteColor);
            if ($motion !== 'off' && (bool) ($second['enabled'] ?? true)) {
                imagesetthickness($img, 1);
                imageline($img, $cx, $cy, $cx + (int) ($r * 0.35), $cy + (int) ($r * 0.35), $secondColor);
            }
            imagesetthickness($img, 1);
        } elseif ($type === 'image') {
            $url = trim((string) ($opt['imageUrl'] ?? ''));
            $binary = $url !== '' ? $this->readBinaryFromUrl($url) : null;
            if ($binary !== null) {
                $png = $this->normalizeImageToPng($binary, true);
                $src = $png !== null ? @imagecreatefromstring($png) : false;
                if ($src !== false) {
                    imagecopyresampled($img, $src, 0, 0, 0, 0, $size, $size, imagesx($src), imagesy($src));
                    imagedestroy($src);
                } else {
                    $fill = imagecolorallocate($img, 30, 30, 46);
                    imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $fill);
                }
            } else {
                $fill = imagecolorallocate($img, 30, 30, 46);
                imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $fill);
            }
        } elseif ($type === 'gradient') {
            $colors = $opt['colors'] ?? [];
            if (count($colors) < 2) {
                $colors = ['#1a1a2e', '#3b82f6'];
            }
            $c1 = $this->hexToRgbBytes($this->normalizeColor((string) $colors[0]));
            $c2 = $this->hexToRgbBytes($this->normalizeColor((string) $colors[min(1, count($colors) - 1)]));
            for ($y = 0; $y < $size; $y++) {
                $t = $size <= 1 ? 0 : $y / ($size - 1);
                $rr = (int) round($c1[0] + ($c2[0] - $c1[0]) * $t);
                $gg = (int) round($c1[1] + ($c2[1] - $c1[1]) * $t);
                $bb = (int) round($c1[2] + ($c2[2] - $c1[2]) * $t);
                $col = imagecolorallocate($img, $rr, $gg, $bb);
                imageline($img, 0, $y, $size, $y, $col);
            }
        } else {
            $hex = (string) (($opt['colors'][0] ?? '#1a1a2e'));
            if (! $this->isColorValue($hex)) {
                $hex = '#1a1a2e';
            }
            [$rr, $gg, $bb] = $this->hexToRgbBytes($this->normalizeColor($hex));
            $fill = imagecolorallocate($img, $rr, $gg, $bb);
            imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $fill);
        }

        // Круглая маска для иконки списка
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if (($x - $cx) * ($x - $cx) + ($y - $cy) * ($y - $cy) > $r * $r) {
                    imagesetpixel($img, $x, $y, $transparent);
                }
            }
        }

        $path = rtrim($nodpiDir, '/').'/'.$resourceName.'.png';
        $ok = imagepng($img, $path);
        imagedestroy($img);

        return $ok !== false;
    }

    private function ensureBackgroundStyleStrings(string $decodedDir, array $design): void
    {
        $options = $this->normalizeBackgroundStyleOptions($design['backgroundStyleOptions'] ?? []);
        if ($options === []) {
            return;
        }
        $valuesDir = $decodedDir.'/res/values';
        if (! is_dir($valuesDir) && ! @mkdir($valuesDir, 0755, true) && ! is_dir($valuesDir)) {
            return;
        }
        $path = $valuesDir.'/strings.xml';
        $xml = is_file($path) ? (string) @file_get_contents($path) : '';
        if ($xml === '' || ! str_contains($xml, '<resources')) {
            $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<resources>\n</resources>\n";
        }
        if (! str_contains($xml, 'name="Background"')) {
            $xml = preg_replace(
                '/<\/resources>/',
                "    <string name=\"Background\">Цвет фона</string>\n</resources>",
                $xml,
                1
            ) ?? $xml;
        }
        foreach ($options as $i => $opt) {
            $name = 'ctor_bg_opt_'.$i;
            $label = match ($opt['type']) {
                'gradient' => 'Градиент '.($i + 1),
                'image' => 'Фон '.($i + 1),
                default => 'Цвет '.($i + 1),
            };
            $safe = htmlspecialchars($label, ENT_QUOTES | ENT_XML1);
            if (str_contains($xml, 'name="'.$name.'"')) {
                $xml = preg_replace(
                    '/<string name="'.preg_quote($name, '/').'">[^<]*<\/string>/',
                    '<string name="'.$name.'">'.$safe.'</string>',
                    $xml,
                    1
                ) ?? $xml;
            } else {
                $xml = preg_replace(
                    '/<\/resources>/',
                    "    <string name=\"{$name}\">{$safe}</string>\n</resources>",
                    $xml,
                    1
                ) ?? $xml;
            }
        }
        @file_put_contents($path, $xml);
    }

    private function ensureIndicesStyleStrings(string $decodedDir, array $design): void
    {
        $options = $this->normalizeIndicesStyleOptions($design['indicesStyleOptions'] ?? []);
        if ($options === []) {
            return;
        }
        $valuesDir = $decodedDir.'/res/values';
        if (! is_dir($valuesDir) && ! @mkdir($valuesDir, 0755, true) && ! is_dir($valuesDir)) {
            return;
        }
        $path = $valuesDir.'/strings.xml';
        $xml = is_file($path) ? (string) @file_get_contents($path) : '';
        if ($xml === '' || ! str_contains($xml, '<resources')) {
            $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<resources>\n</resources>\n";
        }
        if (! str_contains($xml, 'name="Indices"')) {
            $xml = preg_replace(
                '/<\/resources>/',
                "    <string name=\"Indices\">Индексы</string>\n</resources>",
                $xml,
                1
            ) ?? $xml;
        }
        foreach ($options as $i => $opt) {
            $name = 'ctor_indices_opt_'.$i;
            $layerCount = count($opt['layers'] ?? []);
            $label = 'Набор '.($i + 1).($layerCount > 0 ? ' ('.$layerCount.')' : '');
            $safe = htmlspecialchars($label, ENT_QUOTES | ENT_XML1);
            if (str_contains($xml, 'name="'.$name.'"')) {
                $xml = preg_replace(
                    '/<string name="'.preg_quote($name, '/').'">[^<]*<\/string>/',
                    '<string name="'.$name.'">'.$safe.'</string>',
                    $xml,
                    1
                ) ?? $xml;
            } else {
                $xml = preg_replace(
                    '/<\/resources>/',
                    "    <string name=\"{$name}\">{$safe}</string>\n</resources>",
                    $xml,
                    1
                ) ?? $xml;
            }
        }
        @file_put_contents($path, $xml);
    }

    private function ensureHandsStyleStrings(string $decodedDir, array $design): void
    {
        $options = $this->normalizeHandsStyleOptions($design['handsStyleOptions'] ?? []);
        if ($options === []) {
            return;
        }
        $valuesDir = $decodedDir.'/res/values';
        if (! is_dir($valuesDir) && ! @mkdir($valuesDir, 0755, true) && ! is_dir($valuesDir)) {
            return;
        }
        $path = $valuesDir.'/strings.xml';
        $xml = is_file($path) ? (string) @file_get_contents($path) : '';
        if ($xml === '' || ! str_contains($xml, '<resources')) {
            $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<resources>\n</resources>\n";
        }
        if (! str_contains($xml, 'name="Hands"')) {
            $xml = preg_replace(
                '/<\/resources>/',
                "    <string name=\"Hands\">Стрелки</string>\n</resources>",
                $xml,
                1
            ) ?? $xml;
        }
        foreach ($options as $i => $opt) {
            $name = 'ctor_hands_opt_'.$i;
            $preset = (string) ($opt['handsSetPreset'] ?? 'classic');
            $label = 'Набор '.($i + 1).' ('.$preset.')';
            $safe = htmlspecialchars($label, ENT_QUOTES | ENT_XML1);
            if (str_contains($xml, 'name="'.$name.'"')) {
                $xml = preg_replace(
                    '/<string name="'.preg_quote($name, '/').'">[^<]*<\/string>/',
                    '<string name="'.$name.'">'.$safe.'</string>',
                    $xml,
                    1
                ) ?? $xml;
            } else {
                $xml = preg_replace(
                    '/<\/resources>/',
                    "    <string name=\"{$name}\">{$safe}</string>\n</resources>",
                    $xml,
                    1
                ) ?? $xml;
            }
        }
        @file_put_contents($path, $xml);
    }

    private function ensureComplicationDataStrings(string $decodedDir, array $design): void
    {
        $has = false;
        foreach ($design['complications'] ?? [] as $comp) {
            if (is_array($comp) && (bool) ($comp['enabled'] ?? false)) {
                $has = true;
                break;
            }
        }
        if (! $has) {
            return;
        }
        $valuesDir = $decodedDir.'/res/values';
        if (! is_dir($valuesDir) && ! @mkdir($valuesDir, 0755, true) && ! is_dir($valuesDir)) {
            return;
        }
        $path = $valuesDir.'/strings.xml';
        $xml = is_file($path) ? (string) @file_get_contents($path) : '';
        if ($xml === '' || ! str_contains($xml, '<resources')) {
            $xml = "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<resources>\n</resources>\n";
        }
        if (! str_contains($xml, 'name="ComplicationData"')) {
            $xml = preg_replace(
                '/<\/resources>/',
                "    <string name=\"ComplicationData\">Усложнение</string>\n</resources>",
                $xml,
                1
            ) ?? $xml;
        }
        @file_put_contents($path, $xml);
    }

    /**
     * Без Editable=true система скрывает кнопку «Изменить» — UserConfigurations
     * и усложнения на часах недоступны, даже если они есть в watchface.xml.
     */
    private function ensureWatchFaceInfoEditable(string $decodedDir, array $design): void
    {
        $path = $decodedDir.'/res/xml/watch_face_info.xml';
        if (! is_file($path)) {
            return;
        }
        $xml = (string) @file_get_contents($path);
        if ($xml === '' || ! str_contains($xml, '<WatchFaceInfo')) {
            return;
        }

        // Сборка конструктора всегда редактируема: иначе система скрывает
        // кнопку «Изменить» и UserConfigurations / слоты недоступны.
        $editable = true;

        if (preg_match('/<Editable\b[^>]*\/?>/', $xml)) {
            $xml = preg_replace(
                '/<Editable\b[^>]*\/?>/',
                '<Editable value="true" />',
                $xml,
                1
            ) ?? $xml;
        } else {
            $xml = preg_replace(
                '/<\/WatchFaceInfo>/',
                "    <Editable value=\"true\" />\n</WatchFaceInfo>",
                $xml,
                1
            ) ?? $xml;
        }

        // Несколько экземпляров удобны при смене стилей из конструктора.
        if (preg_match('/<MultipleInstancesAllowed\b[^>]*\/?>/', $xml)) {
            $xml = preg_replace(
                '/<MultipleInstancesAllowed\b[^>]*\/?>/',
                '<MultipleInstancesAllowed value="true" />',
                $xml,
                1
            ) ?? $xml;
        }

        @file_put_contents($path, $xml);
    }

    private function updateManifestLabel(string $manifestPath, string $watchfaceName): void
    {
        if (! is_file($manifestPath)) {
            return;
        }
        $xml = @file_get_contents($manifestPath);
        if ($xml === false || trim($xml) === '') {
            return;
        }

        $safeLabel = htmlspecialchars($watchfaceName !== '' ? $watchfaceName : 'Watchface Constructor', ENT_QUOTES | ENT_XML1);
        if (preg_match('/<application[^>]*android:label="[^"]*"/', $xml)) {
            $xml = preg_replace('/(<application[^>]*android:label=")[^"]*(")/', '$1'.$safeLabel.'$2', $xml, 1) ?? $xml;
        } elseif (preg_match('/<application\b/', $xml)) {
            $xml = preg_replace('/<application\b/', '<application android:label="'.$safeLabel.'"', $xml, 1) ?? $xml;
        }

        @file_put_contents($manifestPath, $xml);
    }

    private function isColorValue(string $value): bool
    {
        $v = trim($value);
        if ($v === '') {
            return false;
        }
        if (! str_starts_with($v, '#')) {
            $v = '#'.$v;
        }

        return (bool) preg_match('/^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/', $v);
    }

    private function isDownloadableResourceUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || $this->isColorValue($url)) {
            return false;
        }
        if (str_starts_with($url, '/') || str_starts_with($url, 'storage/')) {
            return true;
        }

        return (bool) preg_match('#^https?://#i', $url);
    }

    private function normalizeColor(string $hex): string
    {
        $v = trim($hex);
        if ($v === '') {
            return '#ffffffff';
        }
        if (! str_starts_with($v, '#')) {
            $v = '#'.$v;
        }
        $v = strtolower($v);
        if (preg_match('/^#[0-9a-f]{6}$/', $v)) {
            return '#ff'.substr($v, 1);
        }
        if (preg_match('/^#[0-9a-f]{8}$/', $v)) {
            return $v;
        }

        return '#ffffffff';
    }

    private function opacityToAlpha(float $opacity): int
    {
        $o = max(0, min(100, $opacity));

        return (int) round(($o / 100) * 255);
    }

    private function fmt(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }

    /** x/y/width/height в WFF — integer (XSD). */
    private function fmtInt(float $v): string
    {
        return (string) (int) round($v);
    }

    /**
     * PNG-превью дизайна для списка «Мои работы» (круглый циферблат, как в редакторе).
     */
    public function renderPreviewPng(array $design, int $size = 256): ?string
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagepng')) {
            return null;
        }

        $img = imagecreatetruecolor($size, $size);
        if ($img === false) {
            return null;
        }
        imagesavealpha($img, true);
        imagealphablending($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);

        $cx = (int) ($size / 2);
        $cy = (int) ($size / 2);
        $r = (int) ($size / 2) - 2;
        $scale = $size / self::CANVAS_SIZE;

        // Непрозрачная подложка как фон редактора — чтобы opacity фона выглядела так же
        $underlay = imagecolorallocate($img, 26, 26, 46); // #1a1a2e
        imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $underlay);

        // Фон
        $bg = is_array($design['backgrounds'][0] ?? null) ? $design['backgrounds'][0] : [];
        $bgEnabled = (bool) ($bg['enabled'] ?? true);
        $customUrl = trim((string) ($bg['customImageUrl'] ?? ''));
        $bgOpacity = max(0, min(100, (float) ($bg['opacity'] ?? 100))) / 100.0;
        $bgDrawn = false;
        if ($bgEnabled && $customUrl !== '' && ! $this->isColorValue($customUrl) && $this->isDownloadableResourceUrl($customUrl)) {
            $binary = $this->readBinaryFromUrl($customUrl);
            if ($binary !== null) {
                $png = $this->normalizeImageToPng($binary, true);
                if ($png !== null) {
                    $src = @imagecreatefromstring($png);
                    if ($src !== false) {
                        $mask = imagecreatetruecolor($size, $size);
                        imagesavealpha($mask, true);
                        imagealphablending($mask, false);
                        imagefill($mask, 0, 0, $transparent);
                        // Center-crop в квадрат — как ContentScale.Crop в редакторе
                        $sw = imagesx($src);
                        $sh = imagesy($src);
                        $side = max(1, min($sw, $sh));
                        $sx = (int) max(0, ($sw - $side) / 2);
                        $sy = (int) max(0, ($sh - $side) / 2);
                        imagecopyresampled($mask, $src, 0, 0, $sx, $sy, $size, $size, $side, $side);
                        imagedestroy($src);
                        for ($y = 0; $y < $size; $y++) {
                            for ($x = 0; $x < $size; $x++) {
                                if (($x - $cx) * ($x - $cx) + ($y - $cy) * ($y - $cy) > $r * $r) {
                                    imagesetpixel($mask, $x, $y, $transparent);
                                }
                            }
                        }
                        if ($bgOpacity < 0.999) {
                            imagefilter($mask, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round((1 - $bgOpacity) * 127));
                        }
                        imagealphablending($img, true);
                        imagecopy($img, $mask, 0, 0, 0, 0, $size, $size);
                        imagedestroy($mask);
                        $bgDrawn = true;
                    }
                }
            }
        }
        if (! $bgDrawn && $bgEnabled) {
            $fillType = strtolower(trim((string) ($bg['fillType'] ?? 'color')));
            $gColors = is_array($bg['gradientColors'] ?? null) ? $bg['gradientColors'] : [];
            if ($fillType === 'gradient' && count($gColors) >= 2) {
                $c1 = $this->hexToRgbBytes($this->normalizeColor((string) $gColors[0]));
                $c2 = $this->hexToRgbBytes($this->normalizeColor((string) $gColors[min(1, count($gColors) - 1)]));
                // Как в Android: linearGradient вдоль gradientAngle
                $angleRad = deg2rad((float) ($bg['gradientAngle'] ?? 0));
                $dx = cos($angleRad) * $r * 1.4;
                $dy = sin($angleRad) * $r * 1.4;
                $x0 = $cx - $dx;
                $y0 = $cy - $dy;
                $vx = 2 * $dx;
                $vy = 2 * $dy;
                $len2 = max(1e-6, $vx * $vx + $vy * $vy);
                $gdA = $this->gdAlphaFromOpacity($bgOpacity * 100);
                for ($y = 0; $y < $size; $y++) {
                    for ($x = 0; $x < $size; $x++) {
                        if (($x - $cx) * ($x - $cx) + ($y - $cy) * ($y - $cy) > $r * $r) {
                            continue;
                        }
                        $t = (($x - $x0) * $vx + ($y - $y0) * $vy) / $len2;
                        $t = max(0.0, min(1.0, $t));
                        $rr = (int) round($c1[0] + ($c2[0] - $c1[0]) * $t);
                        $gg = (int) round($c1[1] + ($c2[1] - $c1[1]) * $t);
                        $bb = (int) round($c1[2] + ($c2[2] - $c1[2]) * $t);
                        $col = imagecolorallocatealpha($img, $rr, $gg, $bb, $gdA);
                        imagesetpixel($img, $x, $y, $col);
                    }
                }
                $bgDrawn = true;
            }
        }
        if (! $bgDrawn && $bgEnabled) {
            $hex = (string) ($bg['value'] ?? '#1a1a2e');
            if (! $this->isColorValue($hex)) {
                $hex = '#1a1a2e';
            }
            [$rr, $gg, $bb] = $this->hexToRgbBytes($this->normalizeColor($hex));
            $fill = imagecolorallocatealpha($img, $rr, $gg, $bb, $this->gdAlphaFromOpacity($bgOpacity * 100));
            imagefilledellipse($img, $cx, $cy, $r * 2, $r * 2, $fill);
        }

        // Фигуры — сразу над фоном, под остальными слоями
        $shapeList = is_array($design['shapes'] ?? null) ? $design['shapes'] : [];
        foreach ($shapeList as $shape) {
            if (! is_array($shape) || ! (bool) ($shape['enabled'] ?? false)) {
                continue;
            }
            $pos = is_array($shape['position'] ?? null) ? $shape['position'] : [];
            $scx = ((float) ($pos['x'] ?? self::CANVAS_SIZE / 2)) * $scale;
            $scy = ((float) ($pos['y'] ?? self::CANVAS_SIZE / 2)) * $scale;
            $type = strtolower(trim((string) ($shape['type'] ?? 'circle')));
            $lengthPct = max(5.0, min(90.0, (float) ($shape['length'] ?? 40)));
            $widthPct = max(1.0, min(90.0, (float) ($shape['width'] ?? 40)));
            if ($type === 'line') {
                $lengthPct = max(10.0, min(90.0, $lengthPct));
                $widthPct = max(1.0, min(25.0, $widthPct));
            }
            $len = self::CANVAS_SIZE * ($lengthPct / 100.0) * $scale;
            $wid = self::CANVAS_SIZE * ($widthPct / 100.0) * $scale;
            $op = max(0.0, min(100.0, (float) ($shape['opacity'] ?? 100)));
            [$rr, $gg, $bb] = $this->hexToRgbBytes($this->normalizeColor((string) ($shape['color'] ?? '#ffffff')));
            $col = imagecolorallocatealpha($img, $rr, $gg, $bb, $this->gdAlphaFromOpacity($op));
            $rotation = (float) ($shape['rotation'] ?? 0);
            $rotRad = deg2rad($rotation);
            $cosR = cos($rotRad);
            $sinR = sin($rotRad);
            $map = static function (float $lx, float $ly) use ($scx, $scy, $cosR, $sinR): array {
                return [$scx + $lx * $cosR - $ly * $sinR, $scy + $lx * $sinR + $ly * $cosR];
            };
            if ($type === 'line') {
                $half = $len / 2.0;
                [$x1, $y1] = $map(-$half, 0.0);
                [$x2, $y2] = $map($half, 0.0);
                $this->drawPreviewThickLine($img, $x1, $y1, $x2, $y2, max(1.0, $wid), $col);
            } elseif ($type === 'square') {
                $cornerPct = max(0.0, min(100.0, (float) ($shape['cornerRadius'] ?? 0))) / 100.0;
                $cornerPx = min($len, $wid) / 2.0 * $cornerPct;
                $this->drawPreviewFilledRotatedRoundRect($img, $scx, $scy, $len, $wid, $rotation, $cornerPx, $col);
            } else {
                $this->drawPreviewFilledRotatedEllipse($img, $scx, $scy, $len, $wid, $rotation, $col);
            }
        }

        // Иконки — над фигурами, под индексами (каталог PNG + tint, иначе procedural)
        $iconList = is_array($design['icons'] ?? null) ? $design['icons'] : [];
        foreach ($iconList as $icon) {
            if (! is_array($icon) || ! (bool) ($icon['enabled'] ?? false)) {
                continue;
            }
            $pos = is_array($icon['position'] ?? null) ? $icon['position'] : [];
            $icx = ((float) ($pos['x'] ?? self::CANVAS_SIZE / 2)) * $scale;
            $icy = ((float) ($pos['y'] ?? 120)) * $scale;
            $sizePct = max(1.0, min(50.0, (float) ($icon['size'] ?? 18)));
            $sz = self::CANVAS_SIZE * ($sizePct / 100.0) * $scale;
            $op = max(0.0, min(100.0, (float) ($icon['opacity'] ?? 100)));
            [$rr, $gg, $bb] = $this->hexToRgbBytes($this->normalizeColor((string) ($icon['color'] ?? '#ffffff')));
            $col = imagecolorallocatealpha($img, $rr, $gg, $bb, $this->gdAlphaFromOpacity($op));
            $rotation = (float) ($icon['rotation'] ?? 0);
            $url = trim((string) ($icon['customImageUrl'] ?? ''));
            if ($url !== '' && $this->isDownloadableResourceUrl($url)) {
                $bin = $this->readBinaryFromUrl($url);
                $overlay = $bin !== null ? @imagecreatefromstring($bin) : false;
                if ($overlay !== false) {
                    $dstSize = max(2, (int) round($sz));
                    $dx = (int) round($icx - $dstSize / 2);
                    $dy = (int) round($icy - $dstSize / 2);
                    $tmp = imagecreatetruecolor($dstSize, $dstSize);
                    if ($tmp !== false) {
                        imagealphablending($tmp, false);
                        imagesavealpha($tmp, true);
                        $transparent = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
                        imagefill($tmp, 0, 0, $transparent);
                        imagealphablending($tmp, true);
                        imagecopyresampled(
                            $tmp,
                            $overlay,
                            0,
                            0,
                            0,
                            0,
                            $dstSize,
                            $dstSize,
                            imagesx($overlay),
                            imagesy($overlay)
                        );
                        // Как WFF tintColor: заливка цветом слоя
                        imagefilter($tmp, IMG_FILTER_COLORIZE, $rr - 255, $gg - 255, $bb - 255, 0);
                        if ($op < 99.5) {
                            imagefilter($tmp, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round((1 - $op / 100.0) * 127));
                        }
                        if (abs($rotation) > 0.5) {
                            $rotated = imagerotate($tmp, -$rotation, $transparent);
                            if ($rotated !== false) {
                                imagedestroy($tmp);
                                $tmp = $rotated;
                                imagesavealpha($tmp, true);
                                $rw = imagesx($tmp);
                                $rh = imagesy($tmp);
                                $dx = (int) round($icx - $rw / 2);
                                $dy = (int) round($icy - $rh / 2);
                                imagealphablending($img, true);
                                imagecopy($img, $tmp, $dx, $dy, 0, 0, $rw, $rh);
                                imagedestroy($tmp);
                                imagedestroy($overlay);

                                continue;
                            }
                        }
                        imagealphablending($img, true);
                        imagecopy($img, $tmp, $dx, $dy, 0, 0, $dstSize, $dstSize);
                        imagedestroy($tmp);
                    }
                    imagedestroy($overlay);

                    continue;
                }
            }
            $type = strtolower(trim((string) ($icon['icon'] ?? 'battery')));
            $this->drawPreviewIcon($img, $type, $icx, $icy, $sz, $col, $rotation);
        }

        // Индексы (все слои) — размеры как в WFF / Android Canvas
        $indicesList = is_array($design['indicesLayers'] ?? null) ? $design['indicesLayers'] : [];
        foreach ($indicesList as $indices) {
            if (! is_array($indices) || ! (bool) ($indices['enabled'] ?? false)) {
                continue;
            }
            $idxR = $this->indicesRadiusPx((float) ($indices['radius'] ?? 84)) * $scale;
            $sizeScale = max(0.5, min(1.6, ((float) ($indices['size'] ?? 100)) / 100.0));
            $idxOpacity = max(0.0, min(100.0, (float) ($indices['opacity'] ?? 100)));
            $fillOpacity = max(0.0, min(100.0, (float) ($indices['fillOpacity'] ?? 0)));
            $pos = is_array($indices['position'] ?? null) ? $indices['position'] : [];
            $icx = (int) round(((float) ($pos['x'] ?? self::CANVAS_SIZE / 2)) * $scale);
            $icy = (int) round(((float) ($pos['y'] ?? self::CANVAS_SIZE / 2)) * $scale);
            [$ir, $ig, $ib] = $this->hexToRgbBytes($this->normalizeColor((string) ($indices['color'] ?? '#ffffff')));
            $idxColor = imagecolorallocatealpha($img, $ir, $ig, $ib, $this->gdAlphaFromOpacity($idxOpacity));
            $style = strtolower(trim((string) ($indices['style'] ?? 'dots')));
            $url = trim((string) ($indices['customImageUrl'] ?? ''));
            $rotation = (float) ($indices['rotation'] ?? 0);
            $radiusPct = max(0.05, min(1.0, ((float) ($indices['radius'] ?? 100)) / 100.0));
            if ($url !== '' && $this->isDownloadableResourceUrl($url)) {
                $bin = $this->readBinaryFromUrl($url);
                $overlay = $bin !== null ? @imagecreatefromstring($bin) : false;
                if ($overlay !== false) {
                    $dstSize = (int) round(self::CANVAS_SIZE * $scale * $radiusPct);
                    $dstSize = max(2, $dstSize);
                    $dx = (int) round($icx - $dstSize / 2);
                    $dy = (int) round($icy - $dstSize / 2);
                    $tmp = imagecreatetruecolor($dstSize, $dstSize);
                    if ($tmp !== false) {
                        imagealphablending($tmp, false);
                        imagesavealpha($tmp, true);
                        $transparent = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
                        imagefill($tmp, 0, 0, $transparent);
                        imagealphablending($tmp, true);
                        imagecopyresampled(
                            $tmp,
                            $overlay,
                            0,
                            0,
                            0,
                            0,
                            $dstSize,
                            $dstSize,
                            imagesx($overlay),
                            imagesy($overlay)
                        );
                        // Tint только при fillOpacity > 0
                        if ($fillOpacity >= 0.5) {
                            imagefilter($tmp, IMG_FILTER_COLORIZE, $ir - 255, $ig - 255, $ib - 255, 0);
                        }
                        if ($idxOpacity < 99.5) {
                            imagefilter($tmp, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round((1 - $idxOpacity / 100.0) * 127));
                        }
                        if (abs($rotation) > 0.5) {
                            $rotated = imagerotate($tmp, -$rotation, $transparent);
                            if ($rotated !== false) {
                                imagedestroy($tmp);
                                $tmp = $rotated;
                                imagesavealpha($tmp, true);
                                $rw = imagesx($tmp);
                                $rh = imagesy($tmp);
                                $dx = (int) round($icx - $rw / 2);
                                $dy = (int) round($icy - $rh / 2);
                                imagealphablending($img, true);
                                imagecopy($img, $tmp, $dx, $dy, 0, 0, $rw, $rh);
                                imagedestroy($tmp);
                                imagedestroy($overlay);

                                continue;
                            }
                        }
                        imagealphablending($img, true);
                        imagecopy($img, $tmp, $dx, $dy, 0, 0, $dstSize, $dstSize);
                        imagedestroy($tmp);
                    }
                    imagedestroy($overlay);
                }

                continue;
            }
            $drawMarks = function (int $ox, int $oy, $color) use ($img, $idxR, $style, $scale, $sizeScale): void {
                // Те же len/thickness, что WFF и Android (без доп. коэффициентов)
                for ($i = 0; $i < 12; $i++) {
                    $angle = deg2rad($i * 30 - 90);
                    $major = ($i % 3 === 0);
                    $cosA = cos($angle);
                    $sinA = sin($angle);
                    if ($style === 'bars' || $style === 'ticks') {
                        [$lenCanvas, $strokeCanvas] = $this->indicesMarkLenThickness($style, $major, $sizeScale);
                        $len = $lenCanvas * $scale;
                        $stroke = max(1.0, $strokeCanvas * $scale);
                        $x1 = $ox + $cosA * max(2, $idxR - $len);
                        $y1 = $oy + $sinA * max(2, $idxR - $len);
                        $x2 = $ox + $cosA * $idxR;
                        $y2 = $oy + $sinA * $idxR;
                        $this->drawPreviewThickLine($img, $x1, $y1, $x2, $y2, $stroke, $color);
                    } else {
                        $dot = $this->indicesDotRadius($major, $sizeScale) * $scale;
                        $d = max(2, (int) round($dot * 2));
                        $x = (int) round($ox + $cosA * $idxR);
                        $y = (int) round($oy + $sinA * $idxR);
                        imagefilledellipse($img, $x, $y, $d, $d, $color);
                    }
                }
            };
            if ((bool) ($indices['shadow'] ?? false)) {
                $shadowA = $this->gdAlphaFromOpacity(min(100.0, $idxOpacity * 0.45));
                $shadowColor = imagecolorallocatealpha($img, 0, 0, 0, $shadowA);
                $off = max(1, (int) round(3 * $scale));
                $drawMarks($icx + $off, $icy + $off, $shadowColor);
            }
            $drawMarks($icx, $icy, $idxColor);
        }

        // Прогрессбары (демо-%)
        $progressList = is_array($design['progressBars'] ?? null) ? $design['progressBars'] : [];
        foreach ($progressList as $bar) {
            if (! is_array($bar) || ! (bool) ($bar['enabled'] ?? false)) {
                continue;
            }
            $pos = is_array($bar['position'] ?? null) ? $bar['position'] : [];
            $pcx = ((float) ($pos['x'] ?? self::CANVAS_SIZE / 2)) * $scale;
            $pcy = ((float) ($pos['y'] ?? self::CANVAS_SIZE / 2)) * $scale;
            $thicknessPct = max(40.0, min(200.0, (float) ($bar['thickness'] ?? 100)));
            $stroke = max(1.0, (self::CANVAS_SIZE * 0.025) * ($thicknessPct / 100.0) * $scale);
            $dataType = strtolower(trim((string) ($bar['dataType'] ?? 'steps')));
            $percent = match ($dataType) {
                'battery' => 85.0,
                'heart' => 30.0,
                // Эталон превью 10:08:36 → 36/60 = 60%
                'seconds' => 60.0,
                default => 45.0,
            };
            $trackOp = max(0.0, min(100.0, (float) ($bar['trackOpacity'] ?? 25)));
            $fillOp = max(0.0, min(100.0, (float) ($bar['opacity'] ?? 100)));
            [$tr, $tg, $tb] = $this->hexToRgbBytes($this->normalizeColor((string) ($bar['trackColor'] ?? '#ffffff')));
            [$fr, $fg, $fb] = $this->hexToRgbBytes($this->normalizeColor((string) ($bar['color'] ?? '#3b82f6')));
            $trackColor = imagecolorallocatealpha($img, $tr, $tg, $tb, $this->gdAlphaFromOpacity($trackOp));
            $fillColor = imagecolorallocatealpha($img, $fr, $fg, $fb, $this->gdAlphaFromOpacity($fillOp));
            $reverse = strtolower(trim((string) ($bar['direction'] ?? 'forward'))) === 'reverse';
            $rotation = (float) ($bar['rotation'] ?? 0);
            $shape = strtolower(trim((string) ($bar['shape'] ?? 'circular')));

            if ($shape === 'linear') {
                $len = self::CANVAS_SIZE * (max(20.0, min(95.0, (float) ($bar['length'] ?? 70))) / 100.0) * $scale;
                $half = $len / 2.0;
                $fillLen = $len * ($percent / 100.0);
                $rotRad = deg2rad($rotation);
                $cosR = cos($rotRad);
                $sinR = sin($rotRad);
                $map = static function (float $lx, float $ly) use ($pcx, $pcy, $cosR, $sinR): array {
                    return [$pcx + $lx * $cosR - $ly * $sinR, $pcy + $lx * $sinR + $ly * $cosR];
                };
                [$tx1, $ty1] = $map(-$half, 0.0);
                [$tx2, $ty2] = $map($half, 0.0);
                $this->drawPreviewThickLine($img, $tx1, $ty1, $tx2, $ty2, $stroke, $trackColor);
                if ($fillLen > 0.5) {
                    if ($reverse) {
                        [$fx1, $fy1] = $map($half, 0.0);
                        [$fx2, $fy2] = $map($half - $fillLen, 0.0);
                    } else {
                        [$fx1, $fy1] = $map(-$half, 0.0);
                        [$fx2, $fy2] = $map(-$half + $fillLen, 0.0);
                    }
                    $this->drawPreviewThickLine($img, $fx1, $fy1, $fx2, $fy2, $stroke, $fillColor);
                }
            } else {
                $radius = $this->indicesRadiusPx((float) ($bar['radius'] ?? 78)) * $scale;
                $start = (float) ($bar['startAngle'] ?? -90);
                if (array_key_exists('endAngle', $bar)) {
                    $sweep = (float) $bar['endAngle'] - $start;
                } else {
                    $sweep = (float) ($bar['sweepMax'] ?? 360);
                }
                if (abs($sweep) < 1.0) {
                    $sweep = 360.0;
                }
                $start += $rotation;
                $drawStart = $reverse ? $start + $sweep : $start;
                $drawSweep = $reverse ? -$sweep : $sweep;
                $this->drawPreviewArc($img, (int) round($pcx), (int) round($pcy), $radius, $stroke, $drawStart, $drawSweep, $trackColor);
                $this->drawPreviewArc($img, (int) round($pcx), (int) round($pcy), $radius, $stroke, $drawStart, $drawSweep * ($percent / 100.0), $fillColor);
            }
        }

        // Стрелки (фиксированное время 10:08:36 — превью сохранённых работ)
        $hour = is_array($design['handHours'][0] ?? null) ? $design['handHours'][0] : null;
        $minute = is_array($design['handMinutes'][0] ?? null) ? $design['handMinutes'][0] : null;
        $second = is_array($design['handSeconds'][0] ?? null) ? $design['handSeconds'][0] : null;
        $secondMotion = strtolower(trim((string) ($design['handsSecondMotion'] ?? 'sweep')));
        $hourAngle = deg2rad((10 + 8 / 60 + 36 / 3600) * 30 - 90);
        $minuteAngle = deg2rad((8 + 36 / 60) * 6 - 90);
        $secondAngle = deg2rad(36 * 6 - 90);
        $handPivot = static function (array $hand, float $scale, int $fallbackCx, int $fallbackCy): array {
            $pos = is_array($hand['position'] ?? null) ? $hand['position'] : [];
            $hx = isset($pos['x']) ? (int) round(((float) $pos['x']) * $scale) : $fallbackCx;
            $hy = isset($pos['y']) ? (int) round(((float) $pos['y']) * $scale) : $fallbackCy;

            return [$hx, $hy];
        };
        $drawSized = function ($img, array $hand, int $hx, int $hy, float $baseLen, float $angle, float $baseThick) use ($size, $scale): void {
            $url = trim((string) ($hand['customImageUrl'] ?? ''));
            $op = max(0.0, min(100.0, (float) ($hand['opacity'] ?? 100)));
            $fillOpacity = max(0.0, min(100.0, (float) ($hand['fillOpacity'] ?? 0)));
            [$rr, $gg, $bb] = $this->hexToRgbBytes($this->normalizeColor((string) ($hand['color'] ?? '#ffffff')));
            if ($url !== '' && $this->isDownloadableResourceUrl($url)) {
                $bin = $this->readBinaryFromUrl($url);
                $overlay = $bin !== null ? @imagecreatefromstring($bin) : false;
                if ($overlay !== false) {
                    $sizeMul = $this->handLengthMul($hand);
                    $box = (int) round(self::CANVAS_SIZE * $scale * $sizeMul);
                    $box = max(2, $box);
                    $sw = imagesx($overlay);
                    $sh = imagesy($overlay);
                    $fit = min($box / max(1, $sw), $box / max(1, $sh));
                    $dw = max(1, (int) round($sw * $fit));
                    $dh = max(1, (int) round($sh * $fit));
                    $tmp = imagecreatetruecolor($dw, $dh);
                    if ($tmp !== false) {
                        imagealphablending($tmp, false);
                        imagesavealpha($tmp, true);
                        $transparent = imagecolorallocatealpha($tmp, 0, 0, 0, 127);
                        imagefill($tmp, 0, 0, $transparent);
                        imagealphablending($tmp, true);
                        imagecopyresampled($tmp, $overlay, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
                        if ($fillOpacity >= 0.5) {
                            ob_start();
                            imagepng($tmp);
                            $tmpPng = ob_get_clean();
                            if (is_string($tmpPng) && $tmpPng !== '') {
                                $baked = $this->applyFillOpacityTintToPng(
                                    $tmpPng,
                                    (string) ($hand['color'] ?? '#ffffff'),
                                    $fillOpacity
                                );
                                if ($baked !== null) {
                                    $bakedImg = @imagecreatefromstring($baked);
                                    if ($bakedImg !== false) {
                                        imagedestroy($tmp);
                                        $tmp = $bakedImg;
                                        imagesavealpha($tmp, true);
                                    }
                                }
                            }
                        }
                        if ($op < 99.5) {
                            imagefilter($tmp, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round((1 - $op / 100.0) * 127));
                        }
                        // Угол превью: 0 = 3 часа в GD rotate; стрелки: angle уже от 12:00 (−90 в rad)
                        $deg = rad2deg($angle) + 90.0;
                        $rotated = abs($deg) > 0.5 ? imagerotate($tmp, -$deg, $transparent) : $tmp;
                        if ($rotated !== false) {
                            if ($rotated !== $tmp) {
                                imagedestroy($tmp);
                                $tmp = $rotated;
                                imagesavealpha($tmp, true);
                            }
                            $rw = imagesx($tmp);
                            $rh = imagesy($tmp);
                            $dx = (int) round($hx - $rw / 2);
                            $dy = (int) round($hy - $rh / 2);
                            if ((bool) ($hand['shadow'] ?? false)) {
                                $shadowTmp = imagecreatetruecolor($rw, $rh);
                                if ($shadowTmp !== false) {
                                    imagealphablending($shadowTmp, false);
                                    imagesavealpha($shadowTmp, true);
                                    imagefill($shadowTmp, 0, 0, imagecolorallocatealpha($shadowTmp, 0, 0, 0, 127));
                                    imagecopy($shadowTmp, $tmp, 0, 0, 0, 0, $rw, $rh);
                                    imagefilter($shadowTmp, IMG_FILTER_COLORIZE, -255, -255, -255, 0);
                                    imagefilter($shadowTmp, IMG_FILTER_COLORIZE, 0, 0, 0, 70);
                                    imagealphablending($img, true);
                                    imagecopy($img, $shadowTmp, $dx + 2, $dy + 2, 0, 0, $rw, $rh);
                                    imagedestroy($shadowTmp);
                                }
                            }
                            imagealphablending($img, true);
                            imagecopy($img, $tmp, $dx, $dy, 0, 0, $rw, $rh);
                            imagedestroy($tmp);
                            imagedestroy($overlay);

                            return;
                        }
                        imagedestroy($tmp);
                    }
                    imagedestroy($overlay);
                }
            }
            $len = $baseLen * $this->handLengthMul($hand);
            // Толщина как в редакторе (dp-база относительно ~280dp-лица)
            $thick = max(1, (int) round($baseThick * ($size / 280.0) * $this->handThicknessMul($hand)));
            $rounded = (bool) ($hand['roundedCaps'] ?? true);
            if ((bool) ($hand['shadow'] ?? false)) {
                $this->drawPreviewHand($img, $hx + 2, $hy + 2, $len, $angle, $thick, 0, 0, 0, min(100.0, $op * 0.45), $rounded);
            }
            $this->drawPreviewHand($img, $hx, $hy, $len, $angle, $thick, $rr, $gg, $bb, $op, $rounded);
        };
        // Доп. стрелки и цифровое время — под стрелками времени
        $otherList = is_array($design['handOthers'] ?? null) ? $design['handOthers'] : [];
        foreach ($otherList as $other) {
            if (! is_array($other) || ! (bool) ($other['enabled'] ?? false)) {
                continue;
            }
            [$hx, $hy] = $handPivot($other, $scale, $cx, $cy);
            $dataType = strtolower(trim((string) ($other['dataType'] ?? 'steps_goal')));
            $otherAngle = match ($dataType) {
                'heart' => deg2rad((72 / 240) * 360 - 90),
                'weekday' => deg2rad((3 - 1) * (360 / 7) - 90),
                'battery' => deg2rad(0.55 * 360 - 90),
                default => deg2rad(0.45 * 360 - 90),
            };
            $drawSized($img, $other, $hx, $hy, $r * 0.58, $otherAngle, 2.5);
        }

        // Усложнение SHORT_TEXT (превью с демо-значениями)
        foreach ($design['complications'] ?? [] as $comp) {
            if (! is_array($comp) || ! (bool) ($comp['enabled'] ?? false)) {
                continue;
            }
            $hasIcon = true;
            $hasTitle = true;
            $dataType = trim((string) ($comp['dataType'] ?? 'WATCH_BATTERY'));
            [$demoTitle, $demoText, $demoIcon] = $this->complicationPreviewSamples($dataType);
            if ($hasIcon) {
                $icon = is_array($comp['icon'] ?? null) ? $comp['icon'] : [];
                $pos = is_array($icon['position'] ?? null) ? $icon['position'] : [];
                $icx = ((float) ($pos['x'] ?? self::CANVAS_SIZE / 2)) * $scale;
                $icy = ((float) ($pos['y'] ?? 300)) * $scale;
                $sizePct = max(1.0, min(40.0, (float) ($icon['size'] ?? 10)));
                $sz = self::CANVAS_SIZE * ($sizePct / 100.0) * $scale;
                $op = max(0.0, min(100.0, (float) ($icon['opacity'] ?? 100)));
                [$rr, $gg, $bb] = $this->hexToRgbBytes($this->normalizeColor((string) ($icon['color'] ?? '#ffffff')));
                $col = imagecolorallocatealpha($img, $rr, $gg, $bb, $this->gdAlphaFromOpacity($op));
                $this->drawPreviewIcon($img, $demoIcon, $icx, $icy, $sz, $col, 0.0);
            }
            foreach (
                array_filter([
                    $hasTitle ? ['title', $demoTitle] : null,
                    ['text', $demoText],
                ]) as $pair
            ) {
                [$partKey, $label] = $pair;
                $part = is_array($comp[$partKey] ?? null) ? $comp[$partKey] : [];
                $pos = is_array($part['position'] ?? null) ? $part['position'] : [];
                $tx = (int) round(((float) ($pos['x'] ?? self::CANVAS_SIZE / 2)) * $scale);
                $ty = (int) round(((float) ($pos['y'] ?? 360)) * $scale);
                $sizePct = max(50.0, min(300.0, (float) ($part['fontSize'] ?? 100)));
                $align = strtolower(trim((string) ($part['textAlign'] ?? 'center')));
                if (! in_array($align, ['left', 'center', 'right'], true)) {
                    $align = 'center';
                }
                $textOpacity = max(0.0, min(100.0, (float) ($part['opacity'] ?? 100)));
                [$tr, $tg, $tb] = $this->hexToRgbBytes($this->normalizeColor((string) ($part['color'] ?? '#ffffff')));
                $fontPath = $this->resolvePreviewFontPath(
                    (string) ($part['fontFamily'] ?? 'system'),
                    (string) ($part['fontStyle'] ?? 'normal')
                );
                $fontPx = $this->previewFontPx($size, $sizePct, 16.0);
                $this->drawPreviewAlignedText($img, $label, $fontPath, $fontPx, $tx, $ty, $tr, $tg, $tb, $align, false, $textOpacity);
            }
        }

        // Цифровое время / дата / текст — TTF + fontSize% (как в редакторе и WFF)
        foreach ($design['widgets'] ?? [] as $widget) {
            if (! is_array($widget) || ! (bool) ($widget['enabled'] ?? false)) {
                continue;
            }
            $wType = (string) ($widget['type'] ?? '');
            if ($wType !== 'time' && $wType !== 'digital_time' && $wType !== 'date' && $wType !== 'text' && $wType !== 'label') {
                continue;
            }
            [$tr, $tg, $tb] = $this->hexToRgbBytes($this->normalizeColor((string) ($widget['color'] ?? '#ffffff')));
            $tx = (int) round(((float) (($widget['position']['x'] ?? self::CANVAS_SIZE / 2))) * $scale);
            $ty = (int) round(((float) (($widget['position']['y'] ?? 120))) * $scale);
            $sizePct = max(50.0, min(500.0, (float) ($widget['fontSize'] ?? 100)));
            $align = strtolower(trim((string) ($widget['textAlign'] ?? 'center')));
            if (! in_array($align, ['left', 'center', 'right'], true)) {
                $align = 'center';
            }
            $withShadow = (bool) ($widget['shadow'] ?? false);
            $textOpacity = max(0.0, min(100.0, (float) ($widget['opacity'] ?? 100)));
            $fontPath = $this->resolvePreviewFontPath(
                (string) ($widget['fontFamily'] ?? 'system'),
                (string) ($widget['fontStyle'] ?? 'normal')
            );
            $baseSp = match ($wType) {
                'time', 'digital_time' => 22.0,
                'date' => 18.0,
                default => 16.0,
            };
            $fontPx = $this->previewFontPx($size, $sizePct, $baseSp);

            if ($wType === 'time' || $wType === 'digital_time') {
                $fmt = strtolower(trim((string) ($widget['timeFormat'] ?? 'hh_mm')));
                if ($fmt === 'stacked') {
                    $spacingPct = max(0.0, min(200.0, (float) ($widget['lineSpacing'] ?? 100)));
                    $gap = $fontPx * 1.05 * ($spacingPct / 100.0);
                    $this->drawPreviewAlignedText($img, '10', $fontPath, $fontPx, $tx, (int) round($ty - $gap * 0.35), $tr, $tg, $tb, $align, $withShadow, $textOpacity);
                    $this->drawPreviewAlignedText($img, '08', $fontPath, $fontPx, $tx, (int) round($ty + $gap * 0.65), $tr, $tg, $tb, $align, $withShadow, $textOpacity);

                    continue;
                }
                $label = $fmt === 'hh_mm_ss' ? '10:08:36' : '10:08';
            } elseif ($wType === 'date') {
                $label = $this->previewDateLabel(strtolower(trim((string) ($widget['dateFormat'] ?? 'dd_mm'))));
            } else {
                $src = strtolower(trim((string) ($widget['textSource'] ?? 'free')));
                $label = match ($src) {
                    'battery' => '85%',
                    'heart' => '72',
                    'steps' => '4520',
                    'steps_goal' => '10000',
                    'steps_percent' => '45%',
                    'notifications' => '3',
                    'seconds' => '36',
                    default => mb_substr(trim((string) ($widget['textContent'] ?? 'Текст')) ?: 'Текст', 0, 24),
                };
            }
            $this->drawPreviewAlignedText($img, $label, $fontPath, $fontPx, $tx, $ty, $tr, $tg, $tb, $align, $withShadow, $textOpacity);
        }

        // Стрелки времени всегда сверху
        $hourOn = $hour && (bool) ($hour['enabled'] ?? false);
        $minuteOn = $minute && (bool) ($minute['enabled'] ?? false);
        $secondOn = $second && (bool) ($second['enabled'] ?? false) && $secondMotion !== 'off';
        if ($hourOn) {
            [$hx, $hy] = $handPivot($hour, $scale, $cx, $cy);
            $drawSized($img, $hour, $hx, $hy, $r * 0.45, $hourAngle, 5.0);
        }
        if ($minuteOn) {
            [$hx, $hy] = $handPivot($minute, $scale, $cx, $cy);
            $drawSized($img, $minute, $hx, $hy, $r * 0.65, $minuteAngle, 3.0);
        }
        if ($secondOn) {
            [$hx, $hy] = $handPivot($second, $scale, $cx, $cy);
            $drawSized($img, $second, $hx, $hy, $r * 0.72, $secondAngle, 1.5);
        }
        // Hub только если есть стрелки времени (как смысл редактора для цифровых макетов)
        if ($hourOn || $minuteOn || $secondOn) {
            $hubX = $cx;
            $hubY = $cy;
            $editMode = strtolower(trim((string) ($design['handsEditMode'] ?? 'set')));
            if ($editMode === 'set' && is_array($design['handsSetPosition'] ?? null)) {
                $hubX = (int) round(((float) ($design['handsSetPosition']['x'] ?? self::CANVAS_SIZE / 2)) * $scale);
                $hubY = (int) round(((float) ($design['handsSetPosition']['y'] ?? self::CANVAS_SIZE / 2)) * $scale);
            } elseif ($hourOn) {
                [$hubX, $hubY] = $handPivot($hour, $scale, $cx, $cy);
            }
            $hub = imagecolorallocate($img, 255, 255, 255);
            imagefilledellipse($img, $hubX, $hubY, max(4, (int) round(8 * $scale)), max(4, (int) round(8 * $scale)), $hub);
        }

        ob_start();
        $ok = imagepng($img, null, 6);
        $png = ob_get_clean();
        imagedestroy($img);

        return ($ok && is_string($png) && $png !== '') ? $png : null;
    }

    /** GD alpha: 0 = непрозрачный, 127 = прозрачный. */
    private function gdAlphaFromOpacity(float $opacityPct): int
    {
        $o = max(0.0, min(100.0, $opacityPct)) / 100.0;

        return (int) round((1.0 - $o) * 127);
    }

    /**
     * Дуга превью (углы как в Android Canvas: 0° = 3 часа, по часовой).
     */
    private function drawPreviewArc($img, int $cx, int $cy, float $radius, float $stroke, float $startDeg, float $sweepDeg, $color): void
    {
        if ($radius < 1 || $stroke < 0.5 || abs($sweepDeg) < 0.1) {
            return;
        }
        $steps = max(8, (int) ceil(abs($sweepDeg) / 3));
        for ($i = 0; $i <= $steps; $i++) {
            $a = deg2rad($startDeg + ($sweepDeg * $i / $steps));
            $x = (int) round($cx + cos($a) * $radius);
            $y = (int) round($cy + sin($a) * $radius);
            $d = max(2, (int) round($stroke));
            imagefilledellipse($img, $x, $y, $d, $d, $color);
            if ($i > 0) {
                $prevA = deg2rad($startDeg + ($sweepDeg * ($i - 1) / $steps));
                $x0 = $cx + cos($prevA) * $radius;
                $y0 = $cy + sin($prevA) * $radius;
                $this->drawPreviewThickLine($img, $x0, $y0, (float) $x, (float) $y, $stroke, $color);
            }
        }
    }

    private function drawPreviewFilledRotatedRect($img, float $cx, float $cy, float $w, float $h, float $rotationDeg, $color): void
    {
        $this->drawPreviewFilledRotatedRoundRect($img, $cx, $cy, $w, $h, $rotationDeg, 0.0, $color);
    }

    /**
     * Залитый прямоугольник со скруглением углов (cornerR в пикселях превью), с поворотом.
     */
    private function drawPreviewFilledRotatedRoundRect(
        $img,
        float $cx,
        float $cy,
        float $w,
        float $h,
        float $rotationDeg,
        float $cornerR,
        $color
    ): void {
        $cornerR = max(0.0, min($cornerR, min($w, $h) / 2.0));
        $hw = $w / 2.0;
        $hh = $h / 2.0;
        $rot = deg2rad($rotationDeg);
        $cosR = cos($rot);
        $sinR = sin($rot);
        $map = static function (float $lx, float $ly) use ($cx, $cy, $cosR, $sinR): array {
            return [
                (int) round($cx + $lx * $cosR - $ly * $sinR),
                (int) round($cy + $lx * $sinR + $ly * $cosR),
            ];
        };

        if ($cornerR < 0.5) {
            $corners = [
                [-$hw, -$hh],
                [$hw, -$hh],
                [$hw, $hh],
                [-$hw, $hh],
            ];
            $pts = [];
            foreach ($corners as [$lx, $ly]) {
                [$px, $py] = $map($lx, $ly);
                $pts[] = $px;
                $pts[] = $py;
            }
            imagefilledpolygon($img, $pts, 4, $color);

            return;
        }

        $steps = 6;
        $centers = [
            [$hw - $cornerR, -$hh + $cornerR, -M_PI_2, 0.0],
            [$hw - $cornerR, $hh - $cornerR, 0.0, M_PI_2],
            [-$hw + $cornerR, $hh - $cornerR, M_PI_2, M_PI],
            [-$hw + $cornerR, -$hh + $cornerR, M_PI, 3 * M_PI_2],
        ];
        $pts = [];
        foreach ($centers as [$ox, $oy, $a0, $a1]) {
            for ($i = 0; $i <= $steps; $i++) {
                $t = $i / $steps;
                $a = $a0 + ($a1 - $a0) * $t;
                [$px, $py] = $map($ox + cos($a) * $cornerR, $oy + sin($a) * $cornerR);
                $pts[] = $px;
                $pts[] = $py;
            }
        }
        $n = intdiv(count($pts), 2);
        if ($n >= 3) {
            imagefilledpolygon($img, $pts, $n, $color);
        }
    }

    private function drawPreviewFilledRotatedEllipse($img, float $cx, float $cy, float $w, float $h, float $rotationDeg, $color): void
    {
        $steps = 48;
        $hw = $w / 2.0;
        $hh = $h / 2.0;
        $rot = deg2rad($rotationDeg);
        $cosR = cos($rot);
        $sinR = sin($rot);
        $pts = [];
        for ($i = 0; $i < $steps; $i++) {
            $a = 2 * M_PI * $i / $steps;
            $lx = cos($a) * $hw;
            $ly = sin($a) * $hh;
            $pts[] = (int) round($cx + $lx * $cosR - $ly * $sinR);
            $pts[] = (int) round($cy + $lx * $sinR + $ly * $cosR);
        }
        if (count($pts) >= 6) {
            imagefilledpolygon($img, $pts, $steps, $color);
        }
    }

    private function drawPreviewHand(
        $img,
        int $cx,
        int $cy,
        float $length,
        float $angle,
        int $thickness,
        int $r,
        int $g,
        int $b,
        float $opacityPct = 100.0,
        bool $roundedCaps = true
    ): void {
        $color = imagecolorallocatealpha($img, $r, $g, $b, $this->gdAlphaFromOpacity($opacityPct));
        $x2 = (float) ($cx + cos($angle) * $length);
        $y2 = (float) ($cy + sin($angle) * $length);
        $this->drawPreviewThickLine($img, (float) $cx, (float) $cy, $x2, $y2, (float) $thickness, $color, $roundedCaps);
    }

    /**
     * Упрощённая иконка в PNG-превью (цвет уже в $color).
     *
     * @param  resource  $img
     */
    private function drawPreviewIcon($img, string $type, float $cx, float $cy, float $size, $color, float $rotationDeg = 0.0): void
    {
        $half = max(2.0, $size / 2.0);
        $rot = deg2rad($rotationDeg);
        $cosR = cos($rot);
        $sinR = sin($rot);
        $map = static function (float $lx, float $ly) use ($cx, $cy, $cosR, $sinR): array {
            return [$cx + $lx * $cosR - $ly * $sinR, $cy + $lx * $sinR + $ly * $cosR];
        };

        switch ($type) {
            case 'heart':
                $points = [];
                for ($i = 0; $i <= 48; $i++) {
                    $t = $i / 48.0 * 2.0 * M_PI;
                    $x = 16 * pow(sin($t), 3);
                    $y = -(13 * cos($t) - 5 * cos(2 * $t) - 2 * cos(3 * $t) - cos(4 * $t));
                    [$px, $py] = $map($x * ($half / 18.0), $y * ($half / 18.0));
                    $points[] = (int) round($px);
                    $points[] = (int) round($py);
                }
                imagefilledpolygon($img, $points, $color);
                break;
            case 'pulse':
                $pts = [
                    [-$half, 0.0],
                    [-$half * 0.45, 0.0],
                    [-$half * 0.2, -$half * 0.65],
                    [$half * 0.05, $half * 0.7],
                    [$half * 0.35, -$half * 0.25],
                    [$half * 0.55, 0.0],
                    [$half, 0.0],
                ];
                $thickness = max(1.0, $size * 0.1);
                for ($i = 0; $i < count($pts) - 1; $i++) {
                    [$x1, $y1] = $map($pts[$i][0], $pts[$i][1]);
                    [$x2, $y2] = $map($pts[$i + 1][0], $pts[$i + 1][1]);
                    $this->drawPreviewThickLine($img, $x1, $y1, $x2, $y2, $thickness, $color);
                }
                break;
            case 'steps':
            case 'steps_goal':
                [$x1, $y1] = $map(-$half * 0.4, 0.0);
                [$x2, $y2] = $map($half * 0.4, $half * 0.15);
                imagefilledellipse($img, (int) round($x1), (int) round($y1), (int) round($half * 0.55), (int) round($half * 1.1), $color);
                imagefilledellipse($img, (int) round($x2), (int) round($y2), (int) round($half * 0.55), (int) round($half * 1.1), $color);
                break;
            case 'notifications':
                [$bx, $by] = $map(0.0, -$half * 0.1);
                imagefilledellipse($img, (int) round($bx), (int) round($by), (int) round($half * 1.1), (int) round($half * 1.0), $color);
                break;
            case 'calendar':
                [$l, $t] = $map(-$half * 0.7, -$half * 0.45);
                [$r, $b] = $map($half * 0.7, $half * 0.75);
                imagesetthickness($img, max(1, (int) round($size * 0.08)));
                imagerectangle($img, (int) round(min($l, $r)), (int) round(min($t, $b)), (int) round(max($l, $r)), (int) round(max($t, $b)), $color);
                imagesetthickness($img, 1);
                break;
            default:
                [$l, $t] = $map(-$half * 0.55, -$half * 0.65);
                [$r, $b] = $map($half * 0.55, $half * 0.75);
                imagesetthickness($img, max(1, (int) round($size * 0.08)));
                imagerectangle($img, (int) round(min($l, $r)), (int) round(min($t, $b)), (int) round(max($l, $r)), (int) round(max($t, $b)), $color);
                imagesetthickness($img, 1);
                [$tx1, $ty1] = $map(-$half * 0.2, -$half * 0.85);
                [$tx2, $ty2] = $map($half * 0.2, -$half * 0.65);
                imagefilledrectangle(
                    $img,
                    (int) round(min($tx1, $tx2)),
                    (int) round(min($ty1, $ty2)),
                    (int) round(max($tx1, $tx2)),
                    (int) round(max($ty1, $ty2)),
                    $color
                );
                break;
        }
    }

    /** Размер шрифта превью = WFF/редактор: face × (baseSp/280) × fontSize%. */
    private function previewFontPx(int $previewSize, float $sizePct, float $baseSp): float
    {
        $onCanvas = $this->widgetFontSizeOnCanvas($sizePct, $baseSp);

        return max(8.0, $onCanvas * ($previewSize / self::CANVAS_SIZE));
    }

    /**
     * Толстая линия с круглыми концами — ближе к Compose Stroke(cap=Round), чем imagesetthickness.
     *
     * @param  resource  $img
     */
    private function drawPreviewThickLine($img, float $x1, float $y1, float $x2, float $y2, float $thickness, $color, bool $roundedCaps = true): void
    {
        $t = max(1.0, $thickness);
        $dx = $x2 - $x1;
        $dy = $y2 - $y1;
        $len = hypot($dx, $dy);
        if ($len < 0.5) {
            $d = max(2, (int) round($t));
            imagefilledellipse($img, (int) round($x1), (int) round($y1), $d, $d, $color);

            return;
        }
        $nx = -$dy / $len * ($t / 2.0);
        $ny = $dx / $len * ($t / 2.0);
        $points = [
            (int) round($x1 + $nx), (int) round($y1 + $ny),
            (int) round($x1 - $nx), (int) round($y1 - $ny),
            (int) round($x2 - $nx), (int) round($y2 - $ny),
            (int) round($x2 + $nx), (int) round($y2 + $ny),
        ];
        imagefilledpolygon($img, $points, $color);
        if ($roundedCaps) {
            $cap = max(2, (int) round($t));
            imagefilledellipse($img, (int) round($x1), (int) round($y1), $cap, $cap, $color);
            imagefilledellipse($img, (int) round($x2), (int) round($y2), $cap, $cap, $color);
        }
    }

    private function resolvePreviewFontPath(string $familyId, string $styleId): string
    {
        $dir = resource_path('watchface-constructor/fonts');
        $resource = $this->digitalTimeFontResource($familyId, $styleId);
        if ($resource !== null) {
            $path = $dir.'/'.$resource.'.ttf';
            if (is_file($path)) {
                return $path;
            }
            $base = preg_replace('/_(light|medium|bold|black)$/', '', $resource) ?: $resource;
            $fallback = $dir.'/'.$base.'.ttf';
            if (is_file($fallback)) {
                return $fallback;
            }
            $remoteUrl = $this->catalogFontSourceUrl($resource);
            if ($remoteUrl !== null) {
                $cacheDir = storage_path('app/tmp/ctor_fonts');
                if (! is_dir($cacheDir)) {
                    @mkdir($cacheDir, 0755, true);
                }
                $cachePath = $cacheDir.'/'.$resource.'.ttf';
                if (is_file($cachePath) || $this->downloadBinaryToPath($remoteUrl, $cachePath)) {
                    if (is_file($cachePath)) {
                        return $cachePath;
                    }
                }
            }
        }

        $heavy = in_array(strtolower(trim($styleId)), ['medium', 'bold', 'black'], true);
        $system = $heavy
            ? '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'
            : '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
        if (is_file($system)) {
            return $system;
        }

        return '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf';
    }

    /** Дата для превью — русская локаль, как в Android-редакторе. */
    private function previewDateLabel(string $dateFormat): string
    {
        $now = \Carbon\Carbon::now()->locale('ru');

        return match ($dateFormat) {
            'dd_mmm' => str_replace('.', '', $now->isoFormat('D MMM')),
            'weekday' => str_replace('.', '', $now->isoFormat('dd')),
            'weekday_dd' => str_replace('.', '', $now->isoFormat('dd D')),
            'weekday_dd_mmm' => str_replace('.', '', $now->isoFormat('dd, D MMM')),
            'dd_mm_yyyy' => $now->format('d.m.Y'),
            default => $now->format('d.m'),
        };
    }

    /**
     * @param  resource  $img
     */
    private function drawPreviewAlignedText(
        $img,
        string $text,
        string $fontPath,
        float $fontPx,
        int $cx,
        int $cy,
        int $r,
        int $g,
        int $b,
        string $align,
        bool $withShadow,
        float $opacityPct = 100.0
    ): void {
        if ($text === '' || ! is_file($fontPath) || ! function_exists('imagettftext')) {
            $color = imagecolorallocatealpha($img, $r, $g, $b, $this->gdAlphaFromOpacity($opacityPct));
            $font = 5;
            $tw = imagefontwidth($font) * strlen($text);
            $th = imagefontheight($font);
            imagestring($img, $font, (int) ($cx - $tw / 2), (int) ($cy - $th / 2), $text, $color);

            return;
        }

        $bbox = imagettfbbox($fontPx, 0, $fontPath, $text);
        if ($bbox === false) {
            return;
        }
        $textW = (float) abs($bbox[2] - $bbox[0]);
        $pad = max(4.0, $fontPx * 0.35);
        $boxHalfW = $textW / 2.0 + $pad;
        $x = match ($align) {
            'left' => (int) round($cx - $boxHalfW),
            'right' => (int) round($cx + $boxHalfW - $textW),
            default => (int) round($cx - $textW / 2.0),
        };
        // Как в Android: cy + textSize/3 ≈ визуальный центр строки
        $y = (int) round($cy + $fontPx / 3.0);

        if ($withShadow) {
            $shadow = imagecolorallocatealpha($img, 0, 0, 0, $this->gdAlphaFromOpacity(min(100.0, $opacityPct * 0.45)));
            $off = max(1, (int) round($fontPx * 0.08));
            imagettftext($img, $fontPx, 0, $x + $off, $y + $off, $shadow, $fontPath, $text);
        }
        $color = imagecolorallocatealpha($img, $r, $g, $b, $this->gdAlphaFromOpacity($opacityPct));
        imagettftext($img, $fontPx, 0, $x, $y, $color, $fontPath, $text);
    }

    /** @return array{0:int,1:int,2:int} */
    private function hexToRgbBytes(string $normalized): array
    {
        $v = ltrim(strtolower($normalized), '#');
        if (strlen($v) === 8) {
            $v = substr($v, 2); // drop AA
        }
        if (strlen($v) !== 6) {
            return [26, 26, 46];
        }

        return [
            hexdec(substr($v, 0, 2)),
            hexdec(substr($v, 2, 2)),
            hexdec(substr($v, 4, 2)),
        ];
    }

    private function prepareFrameworkDir(): string
    {
        $frameworkDir = storage_path('wff/apktool-framework');
        if (! is_dir($frameworkDir)) {
            @mkdir($frameworkDir, 0755, true);
        }
        $frameworkApk = rtrim($frameworkDir, '/').'/1.apk';
        if (! file_exists($frameworkApk)) {
            $candidates = [
                '/root/.local/share/apktool/framework/1.apk',
                '/var/www/.local/share/apktool/framework/1.apk',
            ];
            foreach ($candidates as $candidate) {
                if (file_exists($candidate)) {
                    @copy($candidate, $frameworkApk);
                    break;
                }
            }
        }

        return $frameworkDir;
    }

    private function runProcess(array $command): array
    {
        $process = new Process($command);
        $process->setTimeout(180);
        $process->run();

        return [
            'success' => $process->isSuccessful(),
            'output' => trim($process->getOutput()."\n".$process->getErrorOutput()),
        ];
    }

    private function cleanupDir(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
