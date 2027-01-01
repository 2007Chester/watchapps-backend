<?php

namespace App\Services;

use App\Models\Upload;
use App\Models\WatchfaceFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class WffRepackagerService
{
    public function repackage(WatchfaceFile $file, string $sourceApkPath): array
    {
        $enabled = (bool) config('wff.repackage.enabled', false);
        $apktoolJar = (string) config('wff.repackage.apktool_jar', '');
        $zipalignPath = (string) config('wff.repackage.zipalign_path', '');
        $apksignerPath = (string) config('wff.repackage.apksigner_path', '');
        $keystorePath = (string) config('wff.repackage.keystore_path', '');
        $keystorePassword = (string) config('wff.repackage.keystore_password', '');
        $keyAlias = (string) config('wff.repackage.key_alias', '');
        $keyPassword = (string) config('wff.repackage.key_password', '');
        $clientPackage = (string) config('wff.client_package', '');

        \Log::info('WFF repackaging: starting', [
            'watchface_file_id' => $file->id,
            'client_package' => $clientPackage,
            'client_package_from_config' => config('wff.client_package', ''),
            'enabled' => $enabled,
            'has_apktool' => ! empty($apktoolJar) && file_exists($apktoolJar),
            'has_zipalign' => ! empty($zipalignPath) && file_exists($zipalignPath),
            'has_apksigner' => ! empty($apksignerPath) && file_exists($apksignerPath),
            'has_keystore' => ! empty($keystorePath) && file_exists($keystorePath),
        ]);

        if (! $enabled) {
            return [
                'success' => false,
                'errors' => ['repackage_disabled'],
                'normalized' => null,
            ];
        }

        $missing = [];
        if ($apktoolJar === '' || ! file_exists($apktoolJar)) {
            $missing[] = 'repackage_apktool_missing';
        }
        if ($zipalignPath === '' || ! file_exists($zipalignPath)) {
            $missing[] = 'repackage_zipalign_missing';
        }
        if ($apksignerPath === '' || ! file_exists($apksignerPath)) {
            $missing[] = 'repackage_apksigner_missing';
        }
        if ($keystorePath === '' || ! file_exists($keystorePath)) {
            $missing[] = 'repackage_keystore_missing';
        }
        if ($keystorePassword === '' || $keyAlias === '') {
            $missing[] = 'repackage_signing_credentials_missing';
        }
        if ($clientPackage === '') {
            $missing[] = 'repackage_client_package_missing';
        }

        if ($missing !== []) {
            return [
                'success' => false,
                'errors' => $missing,
                'normalized' => null,
            ];
        }

        // КРИТИЧНО: apktool зависит от framework directory (иначе aapt ругается на android:* атрибуты).
        // При запуске из php-fpm переменная HOME может отличаться от shell, из-за чего framework "теряется"
        // и сборка падает с "No resource identifier found for attribute ... in package 'android'".
        // Фикс: используем стабильный framework path внутри storage.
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
        \Log::info('WFF repackaging: using apktool framework dir', [
            'watchface_file_id' => $file->id,
            'framework_dir' => $frameworkDir,
            'framework_1_apk_exists' => file_exists($frameworkApk),
        ]);

        $identifier = (string) $file->id;
        $normalizedPackage = $this->buildPackageName($clientPackage, $identifier);
        $baseDir = storage_path('app/wff-repackage');
        if (! is_dir($baseDir) && ! @mkdir($baseDir, 0775, true) && ! is_dir($baseDir)) {
            $baseDir = rtrim(sys_get_temp_dir(), '/').'/watchapps-wff-repackage';
            if (! is_dir($baseDir) && ! @mkdir($baseDir, 0775, true) && ! is_dir($baseDir)) {
                return [
                    'success' => false,
                    'errors' => ['repackage_workdir_failed'],
                    'normalized' => null,
                ];
            }
        }
        $workDir = $baseDir.'/'.$file->id.'-'.time();
        $decodedDir = $workDir.'/decoded';
        $unsignedApk = $workDir.'/unsigned.apk';
        $alignedApk = $workDir.'/aligned.apk';
        $signedApk = $workDir.'/signed.apk';

        $errors = [];
        try {
            if (! is_dir($decodedDir) && ! mkdir($decodedDir, 0755, true) && ! is_dir($decodedDir)) {
                return [
                    'success' => false,
                    'errors' => ['repackage_workdir_failed'],
                    'normalized' => null,
                ];
            }

            $decode = $this->runProcess([
                'java',
                '-jar',
                $apktoolJar,
                'd',
                '-p',
                $frameworkDir,
                '-f',
                '-s', // КРИТИЧНО: Не декодировать ресурсы (используем исходные ресурсы)
                '-o',
                $decodedDir,
                $sourceApkPath,
            ]);
            if (! $decode['success']) {
                $errors[] = 'repackage_decode_failed';
                $errors[] = $decode['output'];

                return [
                    'success' => false,
                    'errors' => $errors,
                    'normalized' => null,
                ];
            }

            $manifestPath = $decodedDir.'/AndroidManifest.xml';
            if (! file_exists($manifestPath)) {
                return [
                    'success' => false,
                    'errors' => ['repackage_manifest_missing'],
                    'normalized' => null,
                ];
            }

            $manifest = file_get_contents($manifestPath);
            if ($manifest === false) {
                return [
                    'success' => false,
                    'errors' => ['repackage_manifest_read_failed'],
                    'normalized' => null,
                ];
            }

            // КРИТИЧНО: Проверяем, что манифест не пустой и имеет правильный формат
            if (empty(trim($manifest))) {
                \Log::error('WFF repackage: manifest is empty after decode', [
                    'watchface_file_id' => $file->id,
                ]);

                return [
                    'success' => false,
                    'errors' => ['repackage_manifest_empty'],
                    'normalized' => null,
                ];
            }

            // КРИТИЧНО: Сохраняем оригинальный манифест для отладки
            \Log::info('WFF repackage: original manifest preview', [
                'watchface_file_id' => $file->id,
                'manifest_length' => strlen($manifest),
                'manifest_preview' => substr($manifest, 0, 500),
                'has_xmlns_android' => preg_match('/xmlns:android=/i', $manifest),
                'has_versionCode' => preg_match('/versionCode/i', $manifest),
                'has_versionName' => preg_match('/versionName/i', $manifest),
            ]);

            // Сначала исправляем манифест, затем меняем package
            $manifest = $this->sanitizeManifest($manifest);

            // КРИТИЧНО: Проверяем результат после sanitize
            \Log::info('WFF repackage: after sanitize manifest preview', [
                'watchface_file_id' => $file->id,
                'manifest_length' => strlen($manifest),
                'manifest_preview' => substr($manifest, 0, 500),
                'has_xmlns_android' => preg_match('/xmlns:android=/i', $manifest),
                'has_versionCode' => preg_match('/android:versionCode/i', $manifest),
                'has_versionName' => preg_match('/android:versionName/i', $manifest),
                'has_uses_sdk' => preg_match('/uses-sdk/i', $manifest),
            ]);

            // Ищем и заменяем package name
            $count = 0;
            $oldPackage = null;
            // Пробуем разные варианты поиска package
            if (preg_match('/package\s*=\s*["\']([^"\']+)["\']/i', $manifest, $matches)) {
                $oldPackage = $matches[1];
                \Log::info('WFF repackage: found package name in manifest', [
                    'watchface_file_id' => $file->id,
                    'old_package' => $oldPackage,
                    'new_package' => $normalizedPackage,
                ]);
                $manifest = str_replace(
                    'package="'.$oldPackage.'"',
                    'package="'.$normalizedPackage.'"',
                    $manifest
                );
                $manifest = str_replace(
                    "package='".$oldPackage."'",
                    "package='".$normalizedPackage."'",
                    $manifest
                );
                $count = 1;
            } elseif (preg_match('/package\s*=\s*["\']([^"\']+)["\']/i', $manifest)) {
                $oldPackage = $matches[1];
                $manifest = preg_replace('/package\s*=\s*["\']([^"\']+)["\']/i', 'package="'.$normalizedPackage.'"', $manifest, 1, $count);
            }

            if ($count === 0) {
                // Если package не найден, пытаемся добавить его вручную
                if (preg_match('/<manifest\b([^>]*)>/i', $manifest, $manifestMatches)) {
                    $manifestAttrs = $manifestMatches[1];
                    if (! preg_match('/\bpackage\s*=/i', $manifestAttrs)) {
                        $manifest = preg_replace(
                            '/<manifest\b([^>]*)>/i',
                            '<manifest$1 package="'.$normalizedPackage.'">',
                            $manifest,
                            1,
                            $count
                        );
                    }
                }

                if ($count === 0) {
                    \Log::error('WFF repackage: package name not found in manifest', [
                        'watchface_file_id' => $file->id,
                        'manifest_preview' => substr($manifest, 0, 500),
                    ]);

                    return [
                        'success' => false,
                        'errors' => ['repackage_manifest_package_not_found'],
                        'normalized' => null,
                    ];
                }
            }

            // КРИТИЧНО: Проверяем, что package name был изменен
            if (! preg_match('/package\s*=\s*["\']'.preg_quote($normalizedPackage, '/').'["\']/i', $manifest)) {
                \Log::error('WFF repackage: package name was not changed correctly', [
                    'watchface_file_id' => $file->id,
                    'expected_package' => $normalizedPackage,
                    'manifest_preview' => substr($manifest, 0, 500),
                ]);

                return [
                    'success' => false,
                    'errors' => ['repackage_manifest_package_not_changed'],
                    'normalized' => null,
                ];
            }

            \Log::info('WFF repackage: package name changed successfully', [
                'watchface_file_id' => $file->id,
                'old_package' => $oldPackage,
                'new_package' => $normalizedPackage,
            ]);

            // Звезда в списке циферблатов на часах: отличает установки из Watch Apps в системном выборе.
            $manifest = $this->prefixWatchfaceLabel($manifest, $decodedDir, $file);

            // КРИТИЧНО: Пересобираем тег <manifest> после замены package name
            // Это гарантирует правильный порядок атрибутов и формат для aapt1
            if (preg_match('/<manifest\b([^>]*)>/i', $manifest, $matches)) {
                $fullTag = $matches[0];
                $innerContent = $matches[1];

                // Извлекаем все атрибуты
                $attrs = [];
                if (preg_match_all('/([a-z0-9_:]+)\s*=\s*(["\'])((?:[^"\'\\\\]|\\\\.)*)\2/i', $innerContent, $attrMatches, PREG_SET_ORDER)) {
                    foreach ($attrMatches as $am) {
                        $attrs[$am[1]] = $am[3];
                    }
                }

                // Удаляем platformBuildVersion* атрибуты
                unset($attrs['platformBuildVersionCode']);
                unset($attrs['platformBuildVersionName']);

                // Убеждаемся что package правильный
                $attrs['package'] = $normalizedPackage;

                // Убеждаемся что xmlns:android установлен
                $attrs['xmlns:android'] = 'http://schemas.android.com/apk/res/android';

                // Убеждаемся что versionCode и versionName установлены
                if (! isset($attrs['android:versionCode']) || $attrs['android:versionCode'] === '') {
                    $attrs['android:versionCode'] = '1';
                }
                if (! isset($attrs['android:versionName']) || $attrs['android:versionName'] === '') {
                    $attrs['android:versionName'] = '1.0.0';
                }

                // Экранируем значения
                $escapeXml = function ($value) {
                    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                };

                // Собираем атрибуты: xmlns:android ПЕРВЫМ, потом package, потом versionCode, versionName, остальные
                $newInnerContent = ' xmlns:android="'.$escapeXml($attrs['xmlns:android']).'"';
                unset($attrs['xmlns:android']);

                $orderedAttrs = [];
                if (isset($attrs['package'])) {
                    $orderedAttrs['package'] = $attrs['package'];
                    unset($attrs['package']);
                }
                if (isset($attrs['android:versionCode'])) {
                    $orderedAttrs['android:versionCode'] = $attrs['android:versionCode'];
                    unset($attrs['android:versionCode']);
                }
                if (isset($attrs['android:versionName'])) {
                    $orderedAttrs['android:versionName'] = $attrs['android:versionName'];
                    unset($attrs['android:versionName']);
                }
                foreach ($attrs as $name => $val) {
                    $orderedAttrs[$name] = $val;
                }

                foreach ($orderedAttrs as $name => $val) {
                    $newInnerContent .= ' '.$name.'="'.$escapeXml($val).'"';
                }

                $manifest = str_replace($fullTag, '<manifest'.$newInnerContent.'>', $manifest);
            }

            // КРИТИЧНО: Проверяем, что манифест валиден перед записью
            // Проверяем наличие критических атрибутов
            $hasXmlnsAndroid = preg_match('/xmlns:android\s*=\s*["\']http:\/\/schemas\.android\.com\/apk\/res\/android["\']/i', $manifest);
            $hasVersionCode = preg_match('/android:versionCode\s*=\s*["\'][^"\']+["\']/i', $manifest);
            $hasVersionName = preg_match('/android:versionName\s*=\s*["\'][^"\']+["\']/i', $manifest);
            $hasPackage = preg_match('/package\s*=\s*["\']'.preg_quote($normalizedPackage, '/').'["\']/i', $manifest);

            \Log::info('WFF repackage: final manifest validation', [
                'watchface_file_id' => $file->id,
                'has_xmlns_android' => $hasXmlnsAndroid,
                'has_versionCode' => $hasVersionCode,
                'has_versionName' => $hasVersionName,
                'has_package' => $hasPackage,
                'package_name' => $normalizedPackage,
                'manifest_preview' => substr($manifest, 0, 300),
            ]);

            if (! $hasXmlnsAndroid || ! $hasVersionCode || ! $hasVersionName || ! $hasPackage) {
                \Log::error('WFF repackage: manifest validation failed before build', [
                    'watchface_file_id' => $file->id,
                    'has_xmlns_android' => $hasXmlnsAndroid,
                    'has_versionCode' => $hasVersionCode,
                    'has_versionName' => $hasVersionName,
                    'has_package' => $hasPackage,
                    'manifest_preview' => substr($manifest, 0, 500),
                ]);

                return [
                    'success' => false,
                    'errors' => ['repackage_manifest_invalid'],
                    'normalized' => null,
                ];
            }

            if (file_put_contents($manifestPath, $manifest) === false) {
                return [
                    'success' => false,
                    'errors' => ['repackage_manifest_write_failed'],
                    'normalized' => null,
                ];
            }

            // КРИТИЧНО: Проверяем, что файл записан корректно
            $writtenManifest = file_get_contents($manifestPath);
            if ($writtenManifest !== $manifest) {
                \Log::error('WFF repackage: manifest write verification failed', [
                    'watchface_file_id' => $file->id,
                    'expected_length' => strlen($manifest),
                    'written_length' => strlen($writtenManifest),
                ]);

                return [
                    'success' => false,
                    'errors' => ['repackage_manifest_write_verification_failed'],
                    'normalized' => null,
                ];
            }

            // КРИТИЧНО: Логируем полное содержимое манифеста перед сборкой для отладки
            \Log::info('WFF repackage: manifest before build', [
                'watchface_file_id' => $file->id,
                'manifest_full' => $writtenManifest,
                'manifest_length' => strlen($writtenManifest),
                'manifest_first_200_chars' => substr($writtenManifest, 0, 200),
            ]);

            // КРИТИЧНО: Переименовываем font-файлы с дефисами и обновляем public.xml
            $this->renameFontFilesForAapt1($decodedDir, $file);
            // КРИТИЧНО: Переименовываем resource-файлы с недопустимыми символами
            // (например wfs_an(1).png), иначе apktool/aapt1 падает с "Invalid file name".
            $this->renameInvalidResourceFilesForAapt1($decodedDir, $file);

            // Используем --use-aapt1 для более терпимой проверки манифеста
            // aapt2 очень строг к формату манифеста и может не найти атрибуты android:*
            $build = $this->runProcess([
                'java',
                '-jar',
                $apktoolJar,
                'b',
                '--use-aapt1',
                '-p',
                $frameworkDir,
                $decodedDir,
                '-o',
                $unsignedApk,
            ]);
            if (! $build['success']) {
                $errors[] = 'repackage_build_failed';
                $errors[] = $build['output'];
                \Log::error('WFF repackage: build failed', [
                    'watchface_file_id' => $file->id,
                    'output' => $build['output'],
                    'error' => $build['error'] ?? '',
                ]);

                return [
                    'success' => false,
                    'errors' => $errors,
                    'normalized' => null,
                ];
            }

            // КРИТИЧНО: Проверяем, что собранный APK существует
            if (! file_exists($unsignedApk)) {
                \Log::error('WFF repackage: unsigned APK not created', [
                    'watchface_file_id' => $file->id,
                    'unsigned_apk_path' => $unsignedApk,
                ]);

                return [
                    'success' => false,
                    'errors' => ['repackage_build_output_missing'],
                    'normalized' => null,
                ];
            }

            // КРИТИЧНО: Проверяем package name в собранном APK (бинарный формат)
            // Используем aapt для извлечения package name из бинарного манифеста
            $aaptPath = config('wff.repackage.aapt_path', '');
            if ($aaptPath && file_exists($aaptPath)) {
                $aaptOutput = shell_exec("$aaptPath dump badging '$unsignedApk' 2>/dev/null | grep 'package: name='");
                if ($aaptOutput && preg_match("/package: name='([^']+)'/", $aaptOutput, $aaptMatches)) {
                    $packageInApk = $aaptMatches[1];
                    \Log::info('WFF repackage: package name in built APK', [
                        'watchface_file_id' => $file->id,
                        'expected_package' => $normalizedPackage,
                        'actual_package' => $packageInApk,
                    ]);
                    if ($packageInApk !== $normalizedPackage) {
                        \Log::error('WFF repackage: package name mismatch in built APK', [
                            'watchface_file_id' => $file->id,
                            'expected_package' => $normalizedPackage,
                            'actual_package' => $packageInApk,
                        ]);
                        // Не возвращаем ошибку, так как это может быть проблема с aapt или бинарным форматом
                    }
                }
            }

            $align = $this->runProcess([
                $zipalignPath,
                '-f',
                '4',
                $unsignedApk,
                $alignedApk,
            ]);
            if (! $align['success']) {
                $errors[] = 'repackage_zipalign_failed';
                $errors[] = $align['output'];

                return [
                    'success' => false,
                    'errors' => $errors,
                    'normalized' => null,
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
                $errors[] = 'repackage_sign_failed';
                $errors[] = $sign['output'];

                return [
                    'success' => false,
                    'errors' => $errors,
                    'normalized' => null,
                ];
            }

            $destFilename = 'wff_normalized_'.$file->id.'_'.$clientPackage.'_'.basename($sourceApkPath);
            $destPath = Storage::disk('public')->path('uploads/'.$destFilename);
            if (! copy($signedApk, $destPath)) {
                return [
                    'success' => false,
                    'errors' => ['repackage_copy_failed'],
                    'normalized' => null,
                ];
            }

            // Имя детерминированное: повторная нормализация перезаписывает тот же файл.
            // Обновляем существующую строку, чтобы не оставлять сироту с тем же filename
            // (очистка сирот иначе удалит файл, который ещё нужен актуальной записи).
            $upload = Upload::query()->where('filename', $destFilename)->first();
            $payload = [
                'filename' => $destFilename,
                'original_name' => $destFilename,
                'mime' => 'application/zip',
                'size' => filesize($destPath),
                'user_id' => $file->upload?->user_id,
            ];
            if ($upload) {
                $upload->fill($payload)->save();
            } else {
                $upload = Upload::create($payload);
            }

            return [
                'success' => true,
                'errors' => [],
                'normalized' => [
                    'upload' => $upload,
                    'package' => $normalizedPackage,
                    'path' => $destPath,
                    'filename' => $destFilename,
                ],
            ];
        } finally {
            $this->cleanupDir($workDir);
        }
    }

    /**
     * Переименовывает файлы шрифтов с дефисами на подчёркивания и обновляет public.xml,
     * чтобы aapt1 не падал на «Invalid file name».
     */
    private function renameFontFilesForAapt1(string $decodedDir, WatchfaceFile $file): void
    {
        $fontDir = $decodedDir.'/res/font';
        if (! is_dir($fontDir)) {
            return;
        }

        $renamedFiles = [];
        $renameMap = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($fontDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isFile()) {
                $oldName = $item->getFilename();
                $newName = $this->sanitizeAaptResourceFilename($oldName);
                if ($newName !== $oldName) {
                    $oldPath = $item->getPathname();
                    $newPath = $item->getPath().'/'.$newName;

                    if (@rename($oldPath, $newPath)) {
                        $renamedFiles[] = ['old' => $oldName, 'new' => $newName];
                        $renameMap[] = [
                            'old_base' => pathinfo($oldName, PATHINFO_FILENAME),
                            'new_base' => pathinfo($newName, PATHINFO_FILENAME),
                            'old_file' => $oldName,
                            'new_file' => $newName,
                        ];
                        \Log::info('WFF repackage: renamed font file for aapt1 compatibility', [
                            'watchface_file_id' => $file->id,
                            'old_name' => $oldName,
                            'new_name' => $newName,
                        ]);
                    } else {
                        \Log::warning('WFF repackage: failed to rename font file', [
                            'watchface_file_id' => $file->id,
                            'old_name' => $oldName,
                            'new_name' => $newName,
                        ]);
                    }
                }
            }
        }

        $referenceMap = $renameMap;

        // Даже если apktool уже "нормализовал" имена шрифтов в res/font (например roboto_bold.ttf),
        // в watchface.xml могут остаться семейства вида "Roboto-Bold".
        // Добавляем алиасы old->new, чтобы принудительно синхронизировать ссылки family.
        $fontFilesIterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($fontDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($fontFilesIterator as $fontItem) {
            if (! $fontItem->isFile()) {
                continue;
            }
            $newFile = $fontItem->getFilename();
            $newBase = pathinfo($newFile, PATHINFO_FILENAME);
            $ext = pathinfo($newFile, PATHINFO_EXTENSION);
            if (! str_contains($newBase, '_')) {
                continue;
            }

            $kebab = str_replace('_', '-', $newBase);
            $parts = explode('-', $kebab);
            $title = implode('-', array_map(
                static fn (string $p): string => $p === '' ? $p : (strtoupper(substr($p, 0, 1)).substr($p, 1)),
                $parts
            ));
            $aliases = array_values(array_unique([$kebab, $title]));

            foreach ($aliases as $oldBaseAlias) {
                if ($oldBaseAlias === $newBase) {
                    continue;
                }
                $exists = false;
                foreach ($referenceMap as $existingMap) {
                    if (($existingMap['old_base'] ?? null) === $oldBaseAlias && ($existingMap['new_base'] ?? null) === $newBase) {
                        $exists = true;
                        break;
                    }
                }
                if ($exists) {
                    continue;
                }
                $referenceMap[] = [
                    'old_base' => $oldBaseAlias,
                    'new_base' => $newBase,
                    'old_file' => $oldBaseAlias.($ext !== '' ? ('.'.$ext) : ''),
                    'new_file' => $newFile,
                ];
            }
        }

        if ($renamedFiles === [] && $referenceMap === []) {
            return;
        }

        $publicXmlPath = $decodedDir.'/res/values/public.xml';
        \Log::info('WFF repackage: checking public.xml after font rename', [
            'watchface_file_id' => $file->id,
            'public_xml_path' => $publicXmlPath,
            'public_xml_exists' => file_exists($publicXmlPath),
        ]);

        if (file_exists($publicXmlPath)) {
            $publicXml = file_get_contents($publicXmlPath);
            if ($publicXml === false) {
                \Log::warning('WFF repackage: cannot read public.xml for font rename', [
                    'watchface_file_id' => $file->id,
                ]);
            } else {
                $originalPublicXml = $publicXml;
                preg_match_all('/<public[^>]*type=["\']font["\'][^>]*>/i', $publicXml, $fontMatches);
                $fontLines = $fontMatches[0] ?? [];

                \Log::info('WFF repackage: public.xml before update', [
                    'watchface_file_id' => $file->id,
                    'public_xml_preview' => substr($publicXml, 0, 500),
                    'font_lines' => $fontLines,
                ]);

                foreach ($renamedFiles as $renamed) {
                    $oldResourceName = pathinfo($renamed['old'], PATHINFO_FILENAME);
                    $newResourceName = pathinfo($renamed['new'], PATHINFO_FILENAME);

                    $publicXml = preg_replace(
                        '/name=["\']'.preg_quote($oldResourceName, '/').'["\']/i',
                        'name="'.$newResourceName.'"',
                        $publicXml
                    );
                    $publicXml = str_replace(
                        'font/'.$oldResourceName,
                        'font/'.$newResourceName,
                        $publicXml
                    );
                }

                if ($publicXml !== $originalPublicXml) {
                    file_put_contents($publicXmlPath, $publicXml);
                    \Log::info('WFF repackage: updated public.xml for renamed font files', [
                        'watchface_file_id' => $file->id,
                        'updated_count' => count($renamedFiles),
                        'public_xml_after_preview' => substr($publicXml, 0, 500),
                    ]);
                } else {
                    \Log::warning('WFF repackage: public.xml unchanged after font rename', [
                        'watchface_file_id' => $file->id,
                        'public_xml_preview' => substr($publicXml, 0, 500),
                    ]);
                }
            }
        }

        $updatedXmlFiles = $this->updateFontReferencesInXml($decodedDir, $file, $referenceMap);
        $updatedTextFiles = $this->updateFontReferencesInTextFiles($decodedDir, $file, $referenceMap);

        \Log::info('WFF repackage: font rename summary', [
            'watchface_file_id' => $file->id,
            'renamed_files' => $renamedFiles,
            'reference_map_count' => count($referenceMap),
            'updated_xml_files' => $updatedXmlFiles,
            'updated_text_files' => $updatedTextFiles,
        ]);
    }

    /**
     * Обновляет ссылки на переименованные font-ресурсы в XML файлах.
     */
    private function updateFontReferencesInXml(string $decodedDir, WatchfaceFile $file, array $renameMap): array
    {
        $resDir = $decodedDir.'/res';
        if (! is_dir($resDir) || $renameMap === []) {
            return [];
        }

        $updatedFiles = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $path = $item->getPathname();
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xml') {
                continue;
            }

            $contents = file_get_contents($path);
            if ($contents === false) {
                \Log::warning('WFF repackage: cannot read xml for font update', [
                    'watchface_file_id' => $file->id,
                    'xml_path' => $path,
                ]);

                continue;
            }

            $updated = $contents;
            foreach ($renameMap as $rename) {
                $oldBase = $rename['old_base'];
                $newBase = $rename['new_base'];
                $oldFile = $rename['old_file'];
                $newFile = $rename['new_file'];

                $updated = str_replace('font/'.$oldBase, 'font/'.$newBase, $updated);
                $updated = str_replace('@font/'.$oldBase, '@font/'.$newBase, $updated);
                $updated = str_replace('font/'.$oldFile, 'font/'.$newFile, $updated);
                $updated = str_replace('@font/'.$oldFile, '@font/'.$newFile, $updated);
                $updated = str_replace($oldFile, $newFile, $updated);
                $updated = preg_replace(
                    '/name=["\']'.preg_quote($oldBase, '/').'["\']/i',
                    'name="'.$newBase.'"',
                    $updated
                );
                // КРИТИЧНО: для watchface.xml и похожих файлов шрифт часто задается как
                // Font family="Roboto-Bold" (без префикса font/ и без расширения).
                // Если файл переименовали в roboto_bold.ttf, но family оставить старым,
                // на часах включается fallback и визуально "не тот шрифт".
                $updated = preg_replace(
                    '/(["\'])'.preg_quote($oldBase, '/').'\\1/',
                    '$1'.$newBase.'$1',
                    $updated
                );
                $updated = preg_replace(
                    '/(["\'])'.preg_quote($oldFile, '/').'\\1/',
                    '$1'.$newFile.'$1',
                    $updated
                );
            }

            if ($updated !== $contents) {
                file_put_contents($path, $updated);
                $updatedFiles[] = $path;
                \Log::info('WFF repackage: updated xml references for renamed fonts', [
                    'watchface_file_id' => $file->id,
                    'xml_path' => $path,
                ]);
            }
        }

        return $updatedFiles;
    }

    /**
     * Обновляет ссылки на переименованные font-ресурсы в текстовых файлах вне res/*.xml.
     */
    private function updateFontReferencesInTextFiles(string $decodedDir, WatchfaceFile $file, array $renameMap): array
    {
        if ($renameMap === []) {
            return [];
        }

        $allowedExtensions = [
            'json', 'js', 'mjs', 'cjs', 'ts', 'tsx',
            'txt', 'lua', 'cfg', 'ini', 'properties',
            'css', 'scss', 'less', 'html', 'htm', 'svg',
            'xml',
        ];

        $updatedFiles = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($decodedDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $path = $item->getPathname();

            // Пропускаем только XML внутри res/ (их правит updateFontReferencesInXml),
            // но НЕ пропускаем res/raw/*.json и прочие текстовые ресурсы:
            // именно там часто лежат ссылки на шрифты с дефисами.
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (strpos($path, '/res/') !== false && $ext === 'xml') {
                continue;
            }

            // public.xml обрабатывается отдельно.
            if (str_ends_with($path, '/res/values/public.xml')) {
                continue;
            }
            if ($ext === '' || ! in_array($ext, $allowedExtensions, true)) {
                continue;
            }

            $contents = file_get_contents($path);
            if ($contents === false || strpos($contents, "\0") !== false) {
                continue;
            }

            $updated = $contents;
            foreach ($renameMap as $rename) {
                $oldBase = $rename['old_base'];
                $newBase = $rename['new_base'];
                $oldFile = $rename['old_file'];
                $newFile = $rename['new_file'];

                $updated = str_replace('font/'.$oldBase, 'font/'.$newBase, $updated);
                $updated = str_replace('@font/'.$oldBase, '@font/'.$newBase, $updated);
                $updated = str_replace('font/'.$oldFile, 'font/'.$newFile, $updated);
                $updated = str_replace('@font/'.$oldFile, '@font/'.$newFile, $updated);

                $updated = preg_replace(
                    '/(["\'])'.preg_quote($oldBase, '/').'\\1/',
                    '$1'.$newBase.'$1',
                    $updated
                );
                $updated = preg_replace(
                    '/(["\'])'.preg_quote($oldFile, '/').'\\1/',
                    '$1'.$newFile.'$1',
                    $updated
                );
            }

            if ($updated !== $contents) {
                file_put_contents($path, $updated);
                $updatedFiles[] = $path;
                \Log::info('WFF repackage: updated text references for renamed fonts', [
                    'watchface_file_id' => $file->id,
                    'file_path' => $path,
                ]);
            }
        }

        return $updatedFiles;
    }

    /**
     * Переименовывает resource-файлы в res/* с недопустимыми символами для aapt/apktool
     * и обновляет ссылки в public.xml, res/*.xml и текстовых файлах.
     */
    private function renameInvalidResourceFilesForAapt1(string $decodedDir, WatchfaceFile $file): void
    {
        $resDir = $decodedDir.'/res';
        if (! is_dir($resDir)) {
            return;
        }

        $renameMap = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            $oldName = $item->getFilename();
            $oldPath = $item->getPathname();
            // Шрифты обрабатываем отдельно в renameFontFilesForAapt1, чтобы не ломать ссылки.
            if (strpos($oldPath, '/res/font/') !== false) {
                continue;
            }
            $newName = $this->sanitizeAaptResourceFilename($oldName);
            if ($newName === $oldName) {
                continue;
            }

            $dir = $item->getPath();
            $candidate = $newName;
            $candidatePath = $dir.'/'.$candidate;
            $counter = 1;
            while (file_exists($candidatePath) && realpath($candidatePath) !== realpath($oldPath)) {
                $base = pathinfo($newName, PATHINFO_FILENAME);
                $ext = pathinfo($newName, PATHINFO_EXTENSION);
                $candidate = $base.'_'.$counter.($ext !== '' ? '.'.$ext : '');
                $candidatePath = $dir.'/'.$candidate;
                $counter++;
            }

            if (! @rename($oldPath, $candidatePath)) {
                \Log::warning('WFF repackage: failed to rename invalid resource filename', [
                    'watchface_file_id' => $file->id,
                    'old_name' => $oldName,
                    'new_name' => $candidate,
                ]);

                continue;
            }

            $resFolder = basename($dir);
            $resType = strtolower((string) preg_replace('/-.*/', '', $resFolder));
            $renameMap[] = [
                'old_base' => pathinfo($oldName, PATHINFO_FILENAME),
                'new_base' => pathinfo($candidate, PATHINFO_FILENAME),
                'old_file' => $oldName,
                'new_file' => $candidate,
                'res_type' => $resType,
            ];

            \Log::info('WFF repackage: renamed invalid resource filename', [
                'watchface_file_id' => $file->id,
                'res_type' => $resType,
                'old_name' => $oldName,
                'new_name' => $candidate,
            ]);
        }

        if ($renameMap === []) {
            return;
        }

        $publicXmlPath = $decodedDir.'/res/values/public.xml';
        if (file_exists($publicXmlPath)) {
            $publicXml = file_get_contents($publicXmlPath);
            if ($publicXml !== false) {
                $originalPublicXml = $publicXml;
                foreach ($renameMap as $rename) {
                    $oldBase = $rename['old_base'];
                    $newBase = $rename['new_base'];
                    $resType = $rename['res_type'];
                    if ($resType !== '') {
                        $publicXml = preg_replace(
                            '/<public([^>]*type=["\'])'.preg_quote($resType, '/').'(["\'][^>]*name=["\'])'.preg_quote($oldBase, '/').'(["\'])/i',
                            '<public$1'.$resType.'$2'.$newBase.'$3',
                            $publicXml
                        );
                    }
                    $publicXml = preg_replace(
                        '/name=["\']'.preg_quote($oldBase, '/').'["\']/i',
                        'name="'.$newBase.'"',
                        $publicXml
                    );
                }
                if ($publicXml !== $originalPublicXml) {
                    file_put_contents($publicXmlPath, $publicXml);
                }
            }
        }

        $updatedResXml = [];
        $resIterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($resIterator as $item) {
            if (! $item->isFile()) {
                continue;
            }
            $path = $item->getPathname();
            if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xml') {
                continue;
            }

            $contents = file_get_contents($path);
            if ($contents === false) {
                continue;
            }
            $updated = $contents;
            foreach ($renameMap as $rename) {
                $oldBase = $rename['old_base'];
                $newBase = $rename['new_base'];
                $oldFile = $rename['old_file'];
                $newFile = $rename['new_file'];
                $resType = $rename['res_type'];

                if ($resType !== '') {
                    $updated = str_replace('@'.$resType.'/'.$oldBase, '@'.$resType.'/'.$newBase, $updated);
                    $updated = str_replace($resType.'/'.$oldBase, $resType.'/'.$newBase, $updated);
                }
                $updated = str_replace($oldFile, $newFile, $updated);
                $updated = preg_replace(
                    '/(["\'])'.preg_quote($oldBase, '/').'\\1/',
                    '$1'.$newBase.'$1',
                    $updated
                );
            }

            if ($updated !== $contents) {
                file_put_contents($path, $updated);
                $updatedResXml[] = $path;
            }
        }

        $updatedTextFiles = [];
        $allowedExtensions = [
            'json', 'js', 'mjs', 'cjs', 'ts', 'tsx',
            'txt', 'lua', 'cfg', 'ini', 'properties',
            'css', 'scss', 'less', 'html', 'htm', 'svg', 'xml',
        ];
        $allIterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($decodedDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($allIterator as $item) {
            if (! $item->isFile()) {
                continue;
            }
            $path = $item->getPathname();
            // res/*.xml уже обновили отдельно
            if (strpos($path, '/res/') !== false && strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xml') {
                continue;
            }
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (! in_array($ext, $allowedExtensions, true)) {
                continue;
            }

            $contents = file_get_contents($path);
            if ($contents === false) {
                continue;
            }
            $updated = $contents;
            foreach ($renameMap as $rename) {
                $oldBase = $rename['old_base'];
                $newBase = $rename['new_base'];
                $oldFile = $rename['old_file'];
                $newFile = $rename['new_file'];
                $resType = $rename['res_type'];

                if ($resType !== '') {
                    $updated = str_replace('@'.$resType.'/'.$oldBase, '@'.$resType.'/'.$newBase, $updated);
                    $updated = str_replace($resType.'/'.$oldBase, $resType.'/'.$newBase, $updated);
                }
                $updated = str_replace($oldFile, $newFile, $updated);
                $updated = preg_replace(
                    '/(["\'])'.preg_quote($oldBase, '/').'\\1/',
                    '$1'.$newBase.'$1',
                    $updated
                );
            }

            if ($updated !== $contents) {
                file_put_contents($path, $updated);
                $updatedTextFiles[] = $path;
            }
        }

        \Log::info('WFF repackage: invalid resource rename summary', [
            'watchface_file_id' => $file->id,
            'renamed_count' => count($renameMap),
            'updated_res_xml_count' => count($updatedResXml),
            'updated_text_files_count' => count($updatedTextFiles),
        ]);
    }

    private function sanitizeAaptResourceFilename(string $filename): string
    {
        $base = pathinfo($filename, PATHINFO_FILENAME);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);

        $safeBase = preg_replace('/[^a-zA-Z0-9$_.]+/', '_', $base) ?? $base;
        $safeBase = preg_replace('/_+/', '_', $safeBase) ?? $safeBase;
        $safeBase = trim($safeBase, '._');
        $safeBase = strtolower($safeBase);
        if ($safeBase === '') {
            $safeBase = 'res';
        }
        if (preg_match('/^[0-9]/', $safeBase)) {
            $safeBase = 'r_'.$safeBase;
        }

        return $ext !== '' ? ($safeBase.'.'.strtolower($ext)) : $safeBase;
    }

    /**
     * Добавляет "* " к android:label в манифесте:
     * - у application (фолбэк),
     * - у service с WATCH_FACE (основное имя в системном списке циферблатов Wear OS).
     * Также поддерживает ссылки @string/... с правкой strings.xml в res/values*.
     */
    private function prefixWatchfaceLabel(string $manifest, string $decodedDir, WatchfaceFile $file): string
    {
        $prefix = '* ';

        // Фолбэк: имя приложения.
        $manifest = $this->prefixApplicationLabel($manifest, $decodedDir, $prefix, $file);

        // Основное: имя сервиса циферблата в системном списке Wear OS.
        $manifest = $this->prefixWatchfaceServiceLabels($manifest, $decodedDir, $prefix, $file);

        return $manifest;
    }

    private function prefixApplicationLabel(
        string $manifest,
        string $decodedDir,
        string $prefix,
        WatchfaceFile $file
    ): string {
        if (! preg_match('/<application\b[^>]*android:label\s*=\s*["\']([^"\']+)["\']/i', $manifest, $matches)) {
            return $manifest;
        }

        $labelValue = $matches[1];
        if (! $this->prefixLabelValueIfNeeded($labelValue, $decodedDir, $prefix, $file, 'application')) {
            return $manifest;
        }

        $newLabel = $this->escapeXmlAttributeValue($prefix.$labelValue);
        $updated = preg_replace(
            '/(<application\b[^>]*android:label\s*=\s*["\'])[^"\']+(["\'])/i',
            '$1'.$newLabel.'$2',
            $manifest,
            1
        );

        return $updated ?? $manifest;
    }

    private function prefixWatchfaceServiceLabels(
        string $manifest,
        string $decodedDir,
        string $prefix,
        WatchfaceFile $file
    ): string {
        $serviceIndex = 0;
        $updated = preg_replace_callback('/<service\b[^>]*>.*?<\/service>/is', function (array $m) use (
            $decodedDir,
            $prefix,
            $file,
            &$serviceIndex
        ) {
            $serviceIndex++;
            $serviceBlock = $m[0];
            if (! preg_match('/WATCH_FACE/i', $serviceBlock)) {
                return $serviceBlock;
            }
            if (! preg_match('/<service\b[^>]*android:label\s*=\s*["\']([^"\']+)["\']/i', $serviceBlock, $labelMatches)) {
                return $serviceBlock;
            }

            $labelValue = $labelMatches[1];
            if (! $this->prefixLabelValueIfNeeded($labelValue, $decodedDir, $prefix, $file, 'service#'.$serviceIndex)) {
                return $serviceBlock;
            }

            $newLabel = $this->escapeXmlAttributeValue($prefix.$labelValue);
            $serviceUpdated = preg_replace(
                '/(<service\b[^>]*android:label\s*=\s*["\'])[^"\']+(["\'])/i',
                '$1'.$newLabel.'$2',
                $serviceBlock,
                1
            );

            return $serviceUpdated ?? $serviceBlock;
        }, $manifest);

        return $updated ?? $manifest;
    }

    private function prefixLabelValueIfNeeded(
        string $labelValue,
        string $decodedDir,
        string $prefix,
        WatchfaceFile $file,
        string $labelSource
    ): bool {
        if (str_starts_with($labelValue, '@string/')) {
            $resourceName = substr($labelValue, 8);
            $updated = $this->prefixStringResource($decodedDir, $resourceName, $prefix, $file);
            if ($updated) {
                \Log::info('WFF repackage: prefixed label string resource', [
                    'watchface_file_id' => $file->id,
                    'resource' => $resourceName,
                    'prefix' => $prefix,
                    'label_source' => $labelSource,
                ]);
            }

            return false;
        }

        if (str_starts_with($labelValue, $prefix)) {
            return false;
        }

        \Log::info('WFF repackage: prefixed manifest label', [
            'watchface_file_id' => $file->id,
            'old_label' => $labelValue,
            'new_label' => $prefix.$labelValue,
            'label_source' => $labelSource,
        ]);

        return true;
    }

    private function prefixStringResource(string $decodedDir, string $resourceName, string $prefix, WatchfaceFile $file): bool
    {
        $updatedAny = false;
        $paths = glob($decodedDir.'/res/values*/strings.xml') ?: [];
        foreach ($paths as $path) {
            $contents = @file_get_contents($path);
            if ($contents === false) {
                continue;
            }
            $pattern = '/(<string\b[^>]*name=["\']'.preg_quote($resourceName, '/').'["\'][^>]*>)([^<]*)(<\/string>)/i';
            if (! preg_match($pattern, $contents, $match)) {
                continue;
            }
            $currentValue = $match[2];
            if (str_starts_with($currentValue, $prefix)) {
                continue;
            }
            $newValue = $prefix.$currentValue;
            $newContents = preg_replace($pattern, '$1'.$this->escapeXmlAttributeValue($newValue).'$3', $contents, 1);
            if ($newContents !== null && $newContents !== $contents) {
                if (@file_put_contents($path, $newContents) !== false) {
                    $updatedAny = true;
                    \Log::info('WFF repackage: updated strings.xml label', [
                        'watchface_file_id' => $file->id,
                        'resource' => $resourceName,
                        'path' => $path,
                        'old_value' => $currentValue,
                        'new_value' => $newValue,
                    ]);
                }
            }
        }

        return $updatedAny;
    }

    private function escapeXmlAttributeValue(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function buildPackageName(string $clientPackage, string $identifier): string
    {
        if ((bool) config('wff.repackage.slot_mode', false)) {
            $slotSuffix = (string) config('wff.repackage.slot_suffix', 'slot');
            $safeSlot = strtolower(preg_replace('/[^a-z0-9_]+/i', '', $slotSuffix) ?? '');
            if ($safeSlot === '') {
                $safeSlot = 'slot';
            }

            return rtrim($clientPackage, '.').'.watchfacepush.'.$safeSlot;
        }

        $safeId = strtolower(preg_replace('/[^a-z0-9]+/i', '', $identifier) ?? '');
        if ($safeId === '') {
            $safeId = (string) $identifier;
        }
        if ($safeId === '' || preg_match('/^[0-9]/', $safeId)) {
            $safeId = 'w'.$safeId;
        }

        return rtrim($clientPackage, '.').'.watchfacepush.'.$safeId;
    }

    private function runProcess(array $command): array
    {
        $process = new Process($command);
        $process->setTimeout(300);
        $process->run();

        $output = trim($process->getOutput());
        $errorOutput = trim($process->getErrorOutput());
        $combined = trim($output.($errorOutput ? "\n".$errorOutput : ''));

        return [
            'success' => $process->isSuccessful(),
            'output' => $combined,
        ];
    }

    private function sanitizeManifest(string $manifest): string
    {
        // 1. Предварительная очистка от мусора
        $manifest = preg_replace('/\s*<uses-feature\b[^>]*android:name=\"\s*\"[^>]*\/>\s*/i', "\n", $manifest);
        $manifest = preg_replace("/\s*<uses-feature\b[^>]*android:name='\\s*'[^>]*\/>\s*/i", "\n", $manifest);
        $manifest = preg_replace('/\s*android:compileSdkVersion\s*=\s*([\'"]).*?\1/i', '', $manifest);
        $manifest = preg_replace('/\s*android:compileSdkVersionCodename\s*=\s*([\'"]).*?\1/i', '', $manifest);
        // Убираем platformBuildVersion* чтобы aapt1 не ругался на нестандартные атрибуты
        $manifest = preg_replace('/\s*platformBuildVersionCode\s*=\s*([\'"]).*?\1/i', '', $manifest);
        $manifest = preg_replace('/\s*platformBuildVersionName\s*=\s*([\'"]).*?\1/i', '', $manifest);

        // 2. Обработка тега <manifest>
        // Ищем тег <manifest ...> и его содержимое
        if (preg_match('/<manifest\b([^>]*)>/i', $manifest, $matches)) {
            $fullTag = $matches[0];
            $innerContent = $matches[1];

            // Извлекаем все атрибуты с правильной обработкой экранирования
            $attrs = [];
            // Используем более надежный regex для извлечения атрибутов
            if (preg_match_all('/([a-z0-9_:]+)\s*=\s*(["\'])((?:[^"\'\\\\]|\\\\.)*)\2/i', $innerContent, $attrMatches, PREG_SET_ORDER)) {
                foreach ($attrMatches as $am) {
                    $attrs[$am[1]] = $am[3];
                }
            }

            // Принудительно устанавливаем/обновляем критические атрибуты
            $attrs['xmlns:android'] = 'http://schemas.android.com/apk/res/android';
            if (! isset($attrs['android:versionCode']) || $attrs['android:versionCode'] === '') {
                $attrs['android:versionCode'] = '1';
            }
            if (! isset($attrs['android:versionName']) || $attrs['android:versionName'] === '') {
                $attrs['android:versionName'] = '1.0.0';
            }

            // КРИТИЧНО: Экранируем значения атрибутов для XML
            $escapeXml = function ($value) {
                return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            };

            // Собираем атрибуты обратно, ГАРАНТИРУЯ что xmlns:android идет ПЕРВЫМ
            $newInnerContent = ' xmlns:android="'.$escapeXml($attrs['xmlns:android']).'"';
            unset($attrs['xmlns:android']);

            // Порядок атрибутов важен для aapt2: сначала package, потом versionCode, versionName, остальные
            $orderedAttrs = [];
            if (isset($attrs['package'])) {
                $orderedAttrs['package'] = $attrs['package'];
                unset($attrs['package']);
            }
            if (isset($attrs['android:versionCode'])) {
                $orderedAttrs['android:versionCode'] = $attrs['android:versionCode'];
                unset($attrs['android:versionCode']);
            }
            if (isset($attrs['android:versionName'])) {
                $orderedAttrs['android:versionName'] = $attrs['android:versionName'];
                unset($attrs['android:versionName']);
            }
            // Добавляем остальные атрибуты
            foreach ($attrs as $name => $val) {
                $orderedAttrs[$name] = $val;
            }

            foreach ($orderedAttrs as $name => $val) {
                $newInnerContent .= ' '.$name.'="'.$escapeXml($val).'"';
            }

            $manifest = str_replace($fullTag, '<manifest'.$newInnerContent.'>', $manifest);
        }

        // 3. Проверяем uses-sdk
        if (! preg_match('/<uses-sdk/i', $manifest)) {
            // Вставляем после <manifest ...>
            $manifest = preg_replace(
                '/(<manifest\b[^>]*>)/i',
                "$1\n    <uses-sdk android:minSdkVersion=\"34\" android:targetSdkVersion=\"34\" />",
                $manifest,
                1
            );
        } else {
            // Если uses-sdk есть, убеждаемся что в нем есть атрибуты с префиксом android:
            if (! preg_match('/android:minSdkVersion\s*=/i', $manifest)) {
                $manifest = preg_replace('/<uses-sdk\b/i', '<uses-sdk android:minSdkVersion="34"', $manifest, 1);
            }
            if (! preg_match('/android:targetSdkVersion\s*=/i', $manifest)) {
                $manifest = preg_replace('/<uses-sdk\b/i', '<uses-sdk android:targetSdkVersion="34"', $manifest, 1);
            }
        }

        return $manifest;
    }

    private function cleanupDir(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($path);
    }
}
