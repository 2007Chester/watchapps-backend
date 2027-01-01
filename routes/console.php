<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use App\Models\Upload;
use App\Models\WatchfaceFile;
use App\Models\Watchface;
use App\Models\WatchfaceFileNormalization;
use App\Jobs\ValidateWffPackage;
use App\Services\WffValidatorService;
use App\Services\WffRepackagerService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('thumbnails:cleanup-small', function () {
    $uploads = Upload::whereNotNull('small_thumbnail_filename')->get();

    $deletedFiles = 0;
    $updatedUploads = 0;

    foreach ($uploads as $upload) {
        if ($upload->small_thumbnail_filename) {
            $path = 'uploads/' . $upload->small_thumbnail_filename;
            if (Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
                $deletedFiles++;
            }
        }

        $upload->small_thumbnail_filename = null;
        $upload->save();
        $updatedUploads++;
    }

    $this->info("Updated uploads: {$updatedUploads}");
    $this->info("Deleted files: {$deletedFiles}");
})->purpose('Remove legacy 64x64 small thumbnails for watch app icons');

Artisan::command('wff:relabel-apk {--dry-run}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $files = WatchfaceFile::with('upload')->where('type', 'apk')->get();

    $updated = 0;
    $skipped = 0;
    $missing = 0;

    foreach ($files as $file) {
        if (!$file->upload) {
            $missing++;
            continue;
        }

        $filePath = Storage::disk('public')->path('uploads/' . $file->upload->filename);
        if (!file_exists($filePath)) {
            $filePath = Storage::disk('public')->path($file->upload->filename);
        }
        if (!file_exists($filePath)) {
            $missing++;
            continue;
        }

        $isWff = (function (string $apkPath): bool {
            try {
                $zip = new \ZipArchive();
                if ($zip->open($apkPath) !== true) {
                    return false;
                }

                $hasDex = false;
                $hasManifest = false;
                $candidates = ['metadata.json', 'manifest.json', 'watchface.json'];

                foreach ($candidates as $candidate) {
                    $content = $zip->getFromName($candidate);
                    if ($content) {
                        $json = json_decode($content, true);
                        if (is_array($json)) {
                            $hasManifest = !empty($json['id'])
                                || !empty($json['package'])
                                || !empty($json['watchface_format'])
                                || !empty($json['watchFaceFormat']);
                            if ($hasManifest) {
                                break;
                            }
                        }
                    }
                }

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (!$stat || !isset($stat['name'])) {
                        continue;
                    }
                    $name = strtolower($stat['name']);
                    if (str_ends_with($name, 'classes.dex')) {
                        $hasDex = true;
                        break;
                    }
                }
                $zip->close();

                if ($hasDex) {
                    return false;
                }

                if (!$hasManifest) {
                    $pythonScript = base_path('parse_apk.py');
                    if (file_exists($pythonScript)) {
                        $command = "python3 \"$pythonScript\" \"$apkPath\" 2>&1";
                        $output = @shell_exec($command);
                        if ($output) {
                            $parsed = json_decode(trim($output), true);
                            if (is_array($parsed) && !empty($parsed['package_name'])) {
                                $hasManifest = true;
                            }
                        }
                    }
                }

                return $hasManifest;
            } catch (\Throwable $e) {
                return false;
            }
        })($filePath);

        if (!$isWff) {
            $skipped++;
            continue;
        }

        if ($dryRun) {
            $updated++;
            continue;
        }

        $file->update([
            'type' => 'wff',
            'validation_status' => 'pending',
            'validation_token' => null,
            'validation_errors' => null,
            'validation_warnings' => null,
            'validation_report' => null,
            'validated_at' => null,
            'validator_version' => null,
        ]);
        ValidateWffPackage::dispatch($file->id)->afterCommit();
        $updated++;
    }

    $this->info("Checked: {$files->count()} | Updated: {$updated} | Skipped: {$skipped} | Missing: {$missing}");
})->purpose('Relabel code-less APK files as WFF and enqueue validation');

Artisan::command('wff:repackage-prefix {--dry-run}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $files = WatchfaceFile::where('type', 'wff')->get();

    $updated = 0;
    $skipped = 0;
    $slotMode = (bool) config('wff.repackage.slot_mode', false);
    $slotSuffix = (string) config('wff.repackage.slot_suffix', 'slot');
    $safeSlot = strtolower(preg_replace('/[^a-z0-9_]+/i', '', $slotSuffix) ?? '');
    if ($safeSlot === '') {
        $safeSlot = 'slot';
    }
    $clientPackage = rtrim((string) config('wff.client_package', ''), '.');
    $slotPackage = $clientPackage !== '' ? $clientPackage . '.watchfacepush.' . $safeSlot : '';

    foreach ($files as $file) {
        $normalizedPackage = (string) ($file->normalized_package ?? '');
        $expectedPackage = null;
        if ($clientPackage !== '') {
            if ($slotMode) {
                $expectedPackage = $slotPackage;
            } else {
                $safeId = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $file->id) ?? '');
                if ($safeId === '') {
                    $safeId = (string) $file->id;
                }
                if ($safeId === '' || preg_match('/^[0-9]/', $safeId)) {
                    $safeId = 'w' . $safeId;
                }
                $expectedPackage = $clientPackage . '.watchfacepush.' . $safeId;
            }
        }

        $needsPrefix = $normalizedPackage === '' || $expectedPackage === null || $normalizedPackage !== $expectedPackage;

        if (!$needsPrefix) {
            $skipped++;
            continue;
        }

        if ($dryRun) {
            $updated++;
            continue;
        }

        $file->update([
            'normalized_upload_id' => null,
            'normalized_from_upload_id' => null,
            'normalized_package' => null,
            'validation_status' => 'pending',
            'validation_token' => null,
            'validation_errors' => null,
            'validation_warnings' => null,
            'validation_report' => null,
            'validated_at' => null,
            'validator_version' => null,
        ]);

        ValidateWffPackage::dispatch($file->id)->afterCommit();
        $updated++;
    }

    $this->info("Checked: {$files->count()} | Enqueued: {$updated} | Skipped: {$skipped}");
})->purpose('Repackage WFF files to apply watchfacepush prefix and revalidate');

Artisan::command('wff:normalize-existing {--client-package=*} {--force}', function () {
    $force = (bool) $this->option('force');
    $extraPackages = (array) $this->option('client-package');
    $primaryPackage = (string) config('wff.client_package', '');
    $configExtra = (array) config('wff.client_packages_extra', []);
    $clientPackages = array_values(array_unique(array_filter(array_merge(
        $configExtra,
        $extraPackages
    ))));

    $enqueuedPrimary = 0;
    $enqueuedExtra = 0;
    $skippedPrimary = 0;
    $skippedExtra = 0;

    WatchfaceFile::where('type', 'wff')
        ->orderBy('id')
        ->chunkById(200, function ($files) use (
            $force,
            $primaryPackage,
            $clientPackages,
            &$enqueuedPrimary,
            &$enqueuedExtra,
            &$skippedPrimary,
            &$skippedExtra
        ) {
            foreach ($files as $file) {
                if ($force) {
                    if ($primaryPackage !== '') {
                        ValidateWffPackage::dispatch($file->id, $primaryPackage ?: null, $primaryPackage ?: null);
                        $enqueuedPrimary++;
                    }
                } else {
                    $isFreshPrimary = $file->validation_status === 'valid'
                        && $file->normalized_from_upload_id === $file->upload_id
                        && !empty($file->validation_token);
                    if (!$isFreshPrimary && $primaryPackage !== '') {
                        ValidateWffPackage::dispatch($file->id, $primaryPackage ?: null, $primaryPackage ?: null);
                        $enqueuedPrimary++;
                    } else {
                        $skippedPrimary++;
                    }
                }

                foreach ($clientPackages as $clientPackage) {
                    if ($clientPackage === '' || $clientPackage === $primaryPackage) {
                        continue;
                    }

                    if ($force) {
                        ValidateWffPackage::dispatch($file->id, $clientPackage, $primaryPackage ?: null);
                        $enqueuedExtra++;
                        continue;
                    }

                    $normalization = WatchfaceFileNormalization::where('watchface_file_id', $file->id)
                        ->where('client_package', $clientPackage)
                        ->first();

                    $isFreshExtra = $normalization
                        && $normalization->validation_status === 'valid'
                        && $normalization->normalized_from_upload_id === $file->upload_id
                        && !empty($normalization->validation_token);

                    if (!$isFreshExtra) {
                        ValidateWffPackage::dispatch($file->id, $clientPackage, $primaryPackage ?: null);
                        $enqueuedExtra++;
                    } else {
                        $skippedExtra++;
                    }
                }
            }
        });

    $this->info("Primary enqueued: {$enqueuedPrimary} | Primary skipped: {$skippedPrimary}");
    $this->info("Extra enqueued: {$enqueuedExtra} | Extra skipped: {$skippedExtra}");
})->purpose('Enqueue validation/normalization for existing WFF files');

Artisan::command('wff:legacy-apk-check {--fix}', function () {
    $fix = (bool) $this->option('fix');

    $watchfaces = Watchface::whereHas('files', function ($query) {
            $query->where('type', 'wff');
        })
        ->whereDoesntHave('files', function ($query) {
            $query->where('type', 'apk');
        })
        ->get(['id', 'slug']);

    $missing = 0;
    $created = 0;
    $skipped = 0;

    foreach ($watchfaces as $watchface) {
        $wffFile = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'wff')
            ->orderByDesc('id')
            ->first();

        if (!$wffFile || !$wffFile->upload_id) {
            $missing++;
            $this->warn("Missing WFF upload for watchface_id={$watchface->id} slug={$watchface->slug}");
            continue;
        }

        if (!$fix) {
            $skipped++;
            $this->line("No APK for watchface_id={$watchface->id} slug={$watchface->slug} (wff_file_id={$wffFile->id})");
            continue;
        }

        $apk = $wffFile->replicate();
        $apk->type = 'apk';
        $apk->normalized_upload_id = null;
        $apk->normalized_from_upload_id = null;
        $apk->normalized_package = null;
        $apk->validation_status = null;
        $apk->validation_token = null;
        $apk->validation_errors = null;
        $apk->validation_warnings = null;
        $apk->validation_report = null;
        $apk->validated_at = null;
        $apk->validator_version = null;
        $apk->save();

        $created++;
        $this->info("Created APK for watchface_id={$watchface->id} slug={$watchface->slug} (apk_file_id={$apk->id})");
    }

    $this->info("Missing WFF: {$missing} | Created APK: {$created} | Listed: {$skipped}");
})->purpose('List watchfaces with WFF but no APK (optionally create APK copies for legacy installer)');

Artisan::command('wff:normalize-all {--force}', function () {
    $force = (bool) $this->option('force');
    
    $primaryClientPackage = (string) config('wff.client_package', '');
    $debugPackage = $primaryClientPackage . '.debug';
    
    // Определяем список client packages для валидации (release и debug)
    $clientPackagesToValidate = [];
    if (!empty($primaryClientPackage)) {
        $clientPackagesToValidate[] = $primaryClientPackage;
    }
    if ($debugPackage !== $primaryClientPackage && !in_array($debugPackage, $clientPackagesToValidate, true)) {
        $clientPackagesToValidate[] = $debugPackage;
    }
    
    if (empty($clientPackagesToValidate)) {
        $this->error('Не настроен client_package в конфигурации WFF');
        return 1;
    }
    
    $this->info("Начинаем нормализацию всех WFF файлов для client packages: " . implode(', ', $clientPackagesToValidate));
    
    $validatorService = app(WffValidatorService::class);
    $repackagerService = app(WffRepackagerService::class);
    
    $totalFiles = 0;
    $processedFiles = 0;
    $skippedFiles = 0;
    $errorFiles = 0;
    $totalValidations = 0;
    $successValidations = 0;
    $failedValidations = 0;
    
    // Находим все WFF файлы
    WatchfaceFile::where('type', 'wff')
        ->with('upload')
        ->orderBy('id')
        ->chunkById(50, function ($files) use (
            $force,
            $primaryClientPackage,
            $clientPackagesToValidate,
            $validatorService,
            $repackagerService,
            &$totalFiles,
            &$processedFiles,
            &$skippedFiles,
            &$errorFiles,
            &$totalValidations,
            &$successValidations,
            &$failedValidations
        ) {
            foreach ($files as $file) {
                $totalFiles++;
                
                if (!$file->upload) {
                    $this->warn("Пропущен файл #{$file->id}: отсутствует upload");
                    $skippedFiles++;
                    continue;
                }
                
                $this->line("Обработка файла #{$file->id} (watchface_id={$file->watchface_id})...");
                
                foreach ($clientPackagesToValidate as $clientPackage) {
                    $totalValidations++;
                    
                    // Проверяем, нужна ли валидация
                    if (!$force) {
                        $normalization = WatchfaceFileNormalization::where('watchface_file_id', $file->id)
                            ->where('client_package', $clientPackage)
                            ->first();
                        
                        // Если нормализация существует, актуальна и валидна - пропускаем
                        if ($normalization 
                            && $normalization->normalized_from_upload_id === $file->upload_id
                            && $normalization->validation_status === 'valid'
                            && !empty($normalization->validation_token)
                        ) {
                            $this->line("  ✓ Пропущена валидация для {$clientPackage} (уже валидна)");
                            continue;
                        }
                    }
                    
                    try {
                        $this->line("  → Валидация для {$clientPackage}...");
                        
                        // Устанавливаем client package в конфиг для repackaging
                        $originalClientPackage = config('wff.client_package', '');
                        if ($clientPackage !== $originalClientPackage) {
                            config(['wff.client_package' => $clientPackage]);
                        }
                        
                        // Синхронно выполняем валидацию
                        $job = new ValidateWffPackage($file->id, $clientPackage, $primaryClientPackage ?: null);
                        $job->handle($validatorService, $repackagerService);
                        
                        // Восстанавливаем оригинальный client package
                        if ($clientPackage !== $originalClientPackage) {
                            config(['wff.client_package' => $originalClientPackage]);
                        }
                        
                        // Проверяем результат
                        $normalization = WatchfaceFileNormalization::where('watchface_file_id', $file->id)
                            ->where('client_package', $clientPackage)
                            ->first();
                        
                        if ($normalization && $normalization->validation_status === 'valid' && !empty($normalization->validation_token)) {
                            $this->info("  ✓ Успешно валидирован для {$clientPackage}");
                            $successValidations++;
                        } else {
                            $status = $normalization?->validation_status ?? 'unknown';
                            $errors = $normalization?->validation_errors ?? [];
                            $this->warn("  ✗ Валидация не прошла для {$clientPackage} (status: {$status})");
                            if (!empty($errors)) {
                                $this->warn("    Ошибки: " . implode(', ', array_slice((array)$errors, 0, 3)));
                            }
                            $failedValidations++;
                        }
                    } catch (\Throwable $e) {
                        $this->error("  ✗ Ошибка валидации для {$clientPackage}: " . $e->getMessage());
                        $failedValidations++;
                        \Log::error('wff:normalize-all validation error', [
                            'watchface_file_id' => $file->id,
                            'client_package' => $clientPackage,
                            'error' => $e->getMessage(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                    }
                }
                
                $processedFiles++;
            }
        });
    
    $this->newLine();
    $this->info("=== Результаты ===");
    $this->info("Всего файлов: {$totalFiles}");
    $this->info("Обработано: {$processedFiles}");
    $this->info("Пропущено: {$skippedFiles}");
    $this->info("Ошибок: {$errorFiles}");
    $this->newLine();
    $this->info("Всего валидаций: {$totalValidations}");
    $this->info("Успешно: {$successValidations}");
    $this->info("Неудачно: {$failedValidations}");
    
    return 0;
})->purpose('Нормализует все загруженные WFF файлы для release и debug версий приложения');

Artisan::command('wff:normalize {--file-id=} {--watchface-id=} {--force}', function () {
    $fileId = $this->option('file-id');
    $watchfaceId = $this->option('watchface-id');
    $force = (bool) $this->option('force');
    
    if (!$fileId && !$watchfaceId) {
        $this->error('Необходимо указать --file-id или --watchface-id');
        return 1;
    }
    
    $primaryClientPackage = (string) config('wff.client_package', '');
    $debugPackage = $primaryClientPackage . '.debug';
    
    // Определяем список client packages для валидации (release и debug)
    $clientPackagesToValidate = [];
    if (!empty($primaryClientPackage)) {
        $clientPackagesToValidate[] = $primaryClientPackage;
    }
    if ($debugPackage !== $primaryClientPackage && !in_array($debugPackage, $clientPackagesToValidate, true)) {
        $clientPackagesToValidate[] = $debugPackage;
    }
    
    if (empty($clientPackagesToValidate)) {
        $this->error('Не настроен client_package в конфигурации WFF');
        return 1;
    }
    
    $validatorService = app(WffValidatorService::class);
    $repackagerService = app(WffRepackagerService::class);
    
    // Находим файл(ы) для нормализации
    $files = null;
    if ($fileId) {
        $file = WatchfaceFile::where('id', $fileId)
            ->where('type', 'wff')
            ->with('upload')
            ->first();
        
        if (!$file) {
            $this->error("Файл с ID {$fileId} не найден или не является WFF файлом");
            return 1;
        }
        
        $files = collect([$file]);
    } elseif ($watchfaceId) {
        $files = WatchfaceFile::where('watchface_id', $watchfaceId)
            ->where('type', 'wff')
            ->with('upload')
            ->get();
        
        if ($files->isEmpty()) {
            $this->error("WFF файлы для циферблата с ID {$watchfaceId} не найдены");
            return 1;
        }
    }
    
    $this->info("Начинаем нормализацию WFF файлов для client packages: " . implode(', ', $clientPackagesToValidate));
    
    $totalValidations = 0;
    $successValidations = 0;
    $failedValidations = 0;
    
    foreach ($files as $file) {
        if (!$file->upload) {
            $this->warn("Пропущен файл #{$file->id}: отсутствует upload");
            continue;
        }
        
        $this->line("Обработка файла #{$file->id} (watchface_id={$file->watchface_id})...");
        
        foreach ($clientPackagesToValidate as $clientPackage) {
            $totalValidations++;
            
            // Проверяем, нужна ли валидация
            if (!$force) {
                $normalization = WatchfaceFileNormalization::where('watchface_file_id', $file->id)
                    ->where('client_package', $clientPackage)
                    ->first();
                
                // Если нормализация существует, актуальна и валидна - пропускаем
                if ($normalization 
                    && $normalization->normalized_from_upload_id === $file->upload_id
                    && $normalization->validation_status === 'valid'
                    && !empty($normalization->validation_token)
                ) {
                    $this->line("  ✓ Пропущена валидация для {$clientPackage} (уже валидна)");
                    continue;
                }
            }
            
            try {
                $this->line("  → Валидация для {$clientPackage}...");
                
                // Устанавливаем client package в конфиг для repackaging
                $originalClientPackage = config('wff.client_package', '');
                if ($clientPackage !== $originalClientPackage) {
                    config(['wff.client_package' => $clientPackage]);
                }
                
                // Синхронно выполняем валидацию
                $job = new ValidateWffPackage($file->id, $clientPackage, $primaryClientPackage ?: null);
                $job->handle($validatorService, $repackagerService);
                
                // Восстанавливаем оригинальный client package
                if ($clientPackage !== $originalClientPackage) {
                    config(['wff.client_package' => $originalClientPackage]);
                }
                
                // Проверяем результат
                $normalization = WatchfaceFileNormalization::where('watchface_file_id', $file->id)
                    ->where('client_package', $clientPackage)
                    ->first();
                
                if ($normalization && $normalization->validation_status === 'valid' && !empty($normalization->validation_token)) {
                    $this->info("  ✓ Успешно валидирован для {$clientPackage}");
                    $successValidations++;
                } else {
                    $status = $normalization?->validation_status ?? 'unknown';
                    $errors = $normalization?->validation_errors ?? [];
                    $this->warn("  ✗ Валидация не прошла для {$clientPackage} (status: {$status})");
                    if (!empty($errors)) {
                        $this->warn("    Ошибки: " . implode(', ', array_slice((array)$errors, 0, 3)));
                    }
                    $failedValidations++;
                }
            } catch (\Throwable $e) {
                $this->error("  ✗ Ошибка валидации для {$clientPackage}: " . $e->getMessage());
                $failedValidations++;
                \Log::error('wff:normalize validation error', [
                    'watchface_file_id' => $file->id,
                    'client_package' => $clientPackage,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }
    }
    
    $this->newLine();
    $this->info("=== Результаты ===");
    $this->info("Всего валидаций: {$totalValidations}");
    $this->info("Успешно: {$successValidations}");
    $this->info("Неудачно: {$failedValidations}");
    
    return 0;
})->purpose('Нормализует WFF файл по ID файла или циферблата для release и debug версий приложения');

Artisan::command('wff:check-release-tokens', function () {
    $primaryClientPackage = (string) config('wff.client_package', '');
    
    if (empty($primaryClientPackage)) {
        $this->error('Не настроен client_package в конфигурации WFF');
        return 1;
    }
    
    $this->info("Проверка токенов валидации для релиз версии: {$primaryClientPackage}");
    $this->newLine();
    
    $totalWffFiles = 0;
    $filesWithTokens = 0;
    $filesWithoutTokens = 0;
    $filesWithInvalidTokens = 0;
    $filesMissingNormalization = 0;
    
    $watchfacesWithoutTokens = [];
    $watchfacesWithInvalidTokens = [];
    $watchfacesMissingNormalization = [];
    
    // Загружаем все циферблаты для быстрого доступа
    $watchfaces = Watchface::all()->keyBy('id');
    
    // Находим все WFF файлы
    WatchfaceFile::where('type', 'wff')
        ->with(['upload', 'normalizations'])
        ->orderBy('watchface_id')
        ->orderBy('id')
        ->chunkById(100, function ($files) use (
            $primaryClientPackage,
            $watchfaces,
            &$totalWffFiles,
            &$filesWithTokens,
            &$filesWithoutTokens,
            &$filesWithInvalidTokens,
            &$filesMissingNormalization,
            &$watchfacesWithoutTokens,
            &$watchfacesWithInvalidTokens,
            &$watchfacesMissingNormalization
        ) {
            foreach ($files as $file) {
                $totalWffFiles++;
                
                if (!$file->upload) {
                    continue;
                }
                
                $watchface = $watchfaces->get($file->watchface_id);
                
                // Проверяем нормализацию для релиз версии
                $normalization = WatchfaceFileNormalization::where('watchface_file_id', $file->id)
                    ->where('client_package', $primaryClientPackage)
                    ->first();
                
                if (!$normalization) {
                    $filesMissingNormalization++;
                    $watchfaceId = $file->watchface_id;
                    $watchfaceSlug = $watchface?->slug ?? 'unknown';
                    $watchfaceTitle = $watchface?->title ?? 'unknown';
                    
                    if (!isset($watchfacesMissingNormalization[$watchfaceId])) {
                        $watchfacesMissingNormalization[$watchfaceId] = [
                            'slug' => $watchfaceSlug,
                            'title' => $watchfaceTitle,
                            'file_id' => $file->id,
                        ];
                    }
                    continue;
                }
                
                // Проверяем статус и токен
                $hasValidToken = $normalization->validation_status === 'valid' 
                    && !empty($normalization->validation_token);
                
                if (!$hasValidToken) {
                    $filesWithInvalidTokens++;
                    $watchfaceId = $file->watchface_id;
                    $watchfaceSlug = $watchface?->slug ?? 'unknown';
                    $watchfaceTitle = $watchface?->title ?? 'unknown';
                    $status = $normalization->validation_status ?? 'null';
                    
                    if (!isset($watchfacesWithInvalidTokens[$watchfaceId])) {
                        $watchfacesWithInvalidTokens[$watchfaceId] = [
                            'slug' => $watchfaceSlug,
                            'title' => $watchfaceTitle,
                            'file_id' => $file->id,
                            'status' => $status,
                            'has_token' => !empty($normalization->validation_token),
                        ];
                    }
                    continue;
                }
                
                // Проверяем, что нормализация актуальна (для текущего upload_id)
                if ($normalization->normalized_from_upload_id !== $file->upload_id) {
                    $filesWithInvalidTokens++;
                    $watchfaceId = $file->watchface_id;
                    $watchfaceSlug = $watchface?->slug ?? 'unknown';
                    $watchfaceTitle = $watchface?->title ?? 'unknown';
                    
                    if (!isset($watchfacesWithInvalidTokens[$watchfaceId])) {
                        $watchfacesWithInvalidTokens[$watchfaceId] = [
                            'slug' => $watchfaceSlug,
                            'title' => $watchfaceTitle,
                            'file_id' => $file->id,
                            'status' => 'outdated',
                            'has_token' => true,
                        ];
                    }
                    continue;
                }
                
                $filesWithTokens++;
            }
        });
    
    // Выводим статистику
    $this->info("=== Статистика ===");
    $this->info("Всего WFF файлов: {$totalWffFiles}");
    $this->info("Файлов с валидными токенами: {$filesWithTokens}");
    $this->info("Файлов без нормализации: {$filesMissingNormalization}");
    $this->info("Файлов с невалидными/отсутствующими токенами: {$filesWithInvalidTokens}");
    $this->newLine();
    
    // Выводим список циферблатов без нормализации
    if (!empty($watchfacesMissingNormalization)) {
        $this->warn("=== Циферблаты без нормализации для релиз версии ({$primaryClientPackage}) ===");
        foreach ($watchfacesMissingNormalization as $watchfaceId => $data) {
            $this->line("  ID: {$watchfaceId} | Slug: {$data['slug']} | Title: {$data['title']} | File ID: {$data['file_id']}");
        }
        $this->newLine();
    }
    
    // Выводим список циферблатов с невалидными токенами
    if (!empty($watchfacesWithInvalidTokens)) {
        $this->warn("=== Циферблаты с невалидными/отсутствующими токенами ===");
        foreach ($watchfacesWithInvalidTokens as $watchfaceId => $data) {
            $tokenInfo = $data['has_token'] ? 'токен есть' : 'токен отсутствует';
            $this->line("  ID: {$watchfaceId} | Slug: {$data['slug']} | Title: {$data['title']} | File ID: {$data['file_id']} | Status: {$data['status']} | {$tokenInfo}");
        }
        $this->newLine();
    }
    
    // Итоговый результат
    $totalProblems = $filesMissingNormalization + $filesWithInvalidTokens;
    if ($totalProblems === 0) {
        $this->info("✓ Все циферблаты имеют валидные токены для релиз версии!");
        return 0;
    } else {
        $this->error("✗ Найдено проблем: {$totalProblems}");
        $this->info("Запустите команду 'php artisan wff:normalize-all' для исправления");
        return 1;
    }
})->purpose('Проверяет наличие валидных токенов валидации для релиз версии на всех циферблатах');
