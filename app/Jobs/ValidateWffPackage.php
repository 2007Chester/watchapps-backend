<?php

namespace App\Jobs;

use App\Models\WatchfaceFile;
use App\Models\WatchfaceFileNormalization;
use App\Services\WffRepackagerService;
use App\Services\WffValidatorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ValidateWffPackage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        private int $watchfaceFileId,
        private ?string $clientPackage = null,
        private ?string $primaryClientPackage = null
    ) {}

    public function handle(WffValidatorService $validator, WffRepackagerService $repackager): void
    {
        $file = WatchfaceFile::with(['upload', 'normalizedUpload'])->find($this->watchfaceFileId);
        if (! $file || $file->type !== 'wff' || ! $file->upload) {
            return;
        }

        $filePath = Storage::disk('public')->path('uploads/'.$file->upload->filename);
        if (! file_exists($filePath)) {
            $filePath = Storage::disk('public')->path($file->upload->filename);
        }
        if (! file_exists($filePath)) {
            $file->forceFill([
                'validation_status' => 'error',
                'validation_errors' => ['package_not_found'],
                'validated_at' => now(),
                'validator_version' => config('wff.validator_version'),
            ])->save();

            return;
        }

        $primaryPackage = $this->primaryClientPackage ?? (string) config('wff.client_package', '');
        $clientPackage = $this->clientPackage ?? $primaryPackage;
        $clientPackage = $clientPackage ?: '';

        // КРИТИЧНО: Устанавливаем client package в конфиг для валидатора И repackager
        // Это гарантирует, что repackager использует правильный client_package
        if ($clientPackage !== '') {
            config(['wff.client_package' => $clientPackage]);
            Log::info('WFF validation: using client package', [
                'watchface_file_id' => $file->id,
                'client_package' => $clientPackage,
                'primary_package' => $primaryPackage,
                'client_package_from_config' => config('wff.client_package', ''),
            ]);
        } else {
            Log::warning('WFF validation: client package is empty', [
                'watchface_file_id' => $file->id,
                'primary_package' => $primaryPackage,
                'client_package_from_config' => config('wff.client_package', ''),
            ]);
        }

        $normalization = null;
        if ($clientPackage !== '') {
            $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                ->where('watchface_file_id', $file->id)
                ->where('client_package', $clientPackage)
                ->first();
        }

        // КРИТИЧНО: НЕ используем нормализованный файл сразу - сначала нужно проверить, нужен ли repackaging
        // Repackaging должен выполняться ПЕРЕД использованием нормализованного файла
        // Это гарантирует, что если repackaging включен, он всегда выполнится перед валидацией
        Log::info('WFF validation: checking for existing normalization', [
            'watchface_file_id' => $file->id,
            'client_package' => $clientPackage,
            'has_normalization' => $normalization !== null,
            'has_normalized_upload' => $normalization?->normalizedUpload !== null,
            'normalized_from_upload_id' => $normalization?->normalized_from_upload_id,
            'current_upload_id' => $file->upload_id,
        ]);

        // Repackaging нужен только если включен и требуется нормализация package name
        $repackageEnabled = (bool) config('wff.repackage.enabled', false);

        // Проверяем, нужен ли repackaging:
        // 1. Если есть нормализация для этого client package и она актуальна - используем её
        // 2. Если нормализации нет или она устарела - нужен repackaging
        // 3. КРИТИЧНО: Если repackaging включен, но нормализованного файла нет - ВСЕГДА выполняем repackaging
        // КРИТИЧНО: Для каждого client_package должен быть создан ОТДЕЛЬНЫЙ нормализованный файл с правильным package name
        $needsRepackage = false;
        if ($repackageEnabled) {
            if ($normalization && $normalization->normalized_upload_id && $normalization->normalized_from_upload_id === $file->upload_id) {
                // Нормализация существует и актуальна - проверяем, что файл существует
                $normalizedPath = Storage::disk('public')->path('uploads/'.$normalization->normalizedUpload->filename);
                if (! file_exists($normalizedPath)) {
                    $normalizedPath = Storage::disk('public')->path($normalization->normalizedUpload->filename);
                }
                if (file_exists($normalizedPath)) {
                    // Файл существует - проверяем, соответствует ли package name ожидаемому для данного client_package
                    // КРИТИЧНО: Используем ту же логику, что и в WffRepackagerService::buildPackageName
                    $identifier = (string) $file->id;
                    $safeId = strtolower(preg_replace('/[^a-z0-9]+/i', '', $identifier) ?? '');
                    if ($safeId === '') {
                        $safeId = (string) $identifier;
                    }
                    if ($safeId === '' || preg_match('/^[0-9]/', $safeId)) {
                        $safeId = 'w'.$safeId;
                    }
                    $expectedPackage = $clientPackage ? rtrim($clientPackage, '.').'.watchfacepush.'.$safeId : null;
                    $actualPackage = $normalization->normalized_package;

                    // КРИТИЧНО: Проверяем также package name в самом файле через aapt
                    // Это самый надежный способ проверить, что файл действительно имеет правильный package name
                    $packageInFile = null;
                    $aaptPath = config('wff.repackage.aapt_path', '');
                    if ($aaptPath && file_exists($aaptPath)) {
                        $aaptOutput = shell_exec("$aaptPath dump badging '$normalizedPath' 2>/dev/null | grep 'package: name='");
                        if ($aaptOutput && preg_match("/package: name='([^']+)'/", $aaptOutput, $aaptMatches)) {
                            $packageInFile = $aaptMatches[1];
                        }
                    }

                    // КРИТИЧНО: Если package name не соответствует ожидаемому - ВСЕГДА выполняем repackaging
                    // Это гарантирует, что для каждого client_package будет создан отдельный файл с правильным package name
                    if ($expectedPackage && $actualPackage && $actualPackage !== $expectedPackage) {
                        Log::warning('WFF validation: normalized package name mismatch, forcing repackaging', [
                            'watchface_file_id' => $file->id,
                            'client_package' => $clientPackage,
                            'expected_package' => $expectedPackage,
                            'actual_package' => $actualPackage,
                            'package_in_file' => $packageInFile,
                        ]);
                        $needsRepackage = true;
                    } elseif ($expectedPackage && $packageInFile && $packageInFile !== $expectedPackage) {
                        // Package name в файле не соответствует ожидаемому - нужен repackaging
                        // Это критично, так как валидатор Google проверяет package name в файле
                        Log::warning('WFF validation: package name in file does not match expected, forcing repackaging', [
                            'watchface_file_id' => $file->id,
                            'client_package' => $clientPackage,
                            'expected_package' => $expectedPackage,
                            'package_in_file' => $packageInFile,
                            'normalized_package' => $actualPackage,
                        ]);
                        $needsRepackage = true;
                    } elseif ($expectedPackage && ! $packageInFile) {
                        // Не удалось проверить package name в файле - лучше выполнить repackaging для надежности
                        Log::warning('WFF validation: cannot verify package name in file, forcing repackaging', [
                            'watchface_file_id' => $file->id,
                            'client_package' => $clientPackage,
                            'expected_package' => $expectedPackage,
                            'normalized_package' => $actualPackage,
                        ]);
                        $needsRepackage = true;
                    } else {
                        // Нормализация существует и актуальна, package name соответствует - используем её
                        $needsRepackage = false;
                    }
                } else {
                    // Нормализация существует, но файл отсутствует - нужен repackaging
                    Log::warning('WFF validation: normalization exists but file missing, repackaging needed', [
                        'watchface_file_id' => $file->id,
                        'normalized_upload_id' => $normalization->normalized_upload_id,
                        'normalized_path' => $normalizedPath,
                    ]);
                    $needsRepackage = true;
                }
            } else {
                // Нормализации нет или она устарела - нужен repackaging
                Log::info('WFF validation: repackaging needed', [
                    'watchface_file_id' => $file->id,
                    'client_package' => $clientPackage,
                    'has_normalization' => $normalization !== null,
                    'normalization_current' => $normalization && $normalization->normalized_from_upload_id === $file->upload_id,
                ]);
                $needsRepackage = true;
            }
        }

        $repackageResult = null;
        if ($needsRepackage) {
            Log::info('WFF repackaging needed', [
                'watchface_file_id' => $file->id,
                'client_package' => $clientPackage,
                'has_normalization' => $normalization !== null,
                'normalization_current' => $normalization && $normalization->normalized_from_upload_id === $file->upload_id,
            ]);

            $repackageResult = $repackager->repackage($file, $filePath);
            if (! $repackageResult['success']) {
                $repackageErrors = $repackageResult['errors'] ?? [];
                $isRepackageCritical = ! in_array('repackage_disabled', $repackageErrors, true);

                // КРИТИЧНО: Если repackaging включен и нужен, но не удался — НЕ запускаем валидацию.
                // Валидация на оригинальном файле всегда даст "package name must start with".
                // Сохраняем ошибки repackaging и выходим — пользователь увидит конкретную причину.
                if ($isRepackageCritical && $repackageEnabled) {
                    Log::error('WFF repackage failed, skipping validation (would fail with package name error)', [
                        'watchface_file_id' => $file->id,
                        'errors' => $repackageErrors,
                        'client_package' => $clientPackage,
                    ]);
                    $humanErrors = array_merge($repackageErrors, [
                        'repackage_required_hint' => 'Для установки через Push API требуется repackaging. Проверьте WFF_REPACKAGE_* в .env или обратитесь к администратору.',
                    ]);
                    if ($clientPackage !== '') {
                        WatchfaceFileNormalization::updateOrCreate(
                            ['watchface_file_id' => $file->id, 'client_package' => $clientPackage],
                            [
                                'normalized_upload_id' => null,
                                'normalized_from_upload_id' => $file->upload_id,
                                'normalized_package' => null,
                                'file_hash_sha256' => null,
                                'validation_status' => 'error',
                                'validation_token' => null,
                                'validation_errors' => $humanErrors,
                                'validation_warnings' => [],
                                'validation_report' => null,
                                'validated_at' => now(),
                                'validator_version' => config('wff.validator_version'),
                            ]
                        );
                    }
                    if ($clientPackage === '' || ($primaryPackage !== '' && $clientPackage === $primaryPackage)) {
                        $file->forceFill([
                            'validation_status' => 'error',
                            'validation_token' => null,
                            'validation_errors' => $humanErrors,
                            'validation_warnings' => [],
                            'validation_report' => null,
                            'validated_at' => now(),
                            'validator_version' => config('wff.validator_version'),
                        ])->save();
                    }

                    return;
                }
                // Repackaging отключен — продолжаем валидацию с оригиналом (legacy)
                Log::info('WFF repackage failed (disabled), continuing validation with original file', [
                    'watchface_file_id' => $file->id,
                    'errors' => $repackageErrors,
                ]);
                $repackageResult = null;
            } else {
                // Repackaging успешен - используем нормализованный файл
                $normalized = $repackageResult['normalized'];
                if ($clientPackage !== '') {
                    $normalization = WatchfaceFileNormalization::updateOrCreate(
                        [
                            'watchface_file_id' => $file->id,
                            'client_package' => $clientPackage,
                        ],
                        [
                            'normalized_upload_id' => $normalized['upload']->id,
                            'normalized_from_upload_id' => $file->upload_id,
                            'normalized_package' => $normalized['package'],
                        ]
                    );
                    // КРИТИЧНО: Обновляем связь normalizedUpload для использования в дальнейшем
                    $normalization->load('normalizedUpload');
                }
                if ($clientPackage === '' || ($primaryPackage !== '' && $clientPackage === $primaryPackage)) {
                    $file->forceFill([
                        'normalized_upload_id' => $normalized['upload']->id,
                        'normalized_from_upload_id' => $file->upload_id,
                        'normalized_package' => $normalized['package'],
                    ])->save();
                }
                $filePath = $normalized['path'];
                Log::info('WFF validation: repackaging successful, using normalized file', [
                    'watchface_file_id' => $file->id,
                    'client_package' => $clientPackage,
                    'normalized_package' => $normalized['package'],
                    'normalized_path' => $normalized['path'],
                    'normalized_file_exists' => file_exists($normalized['path']),
                ]);
            }
        } else {
            // Repackaging не нужен - проверяем, есть ли нормализованный файл для использования
            // КРИТИЧНО: Если есть нормализованный файл, ВСЕГДА используем его для валидации
            if ($normalization && $normalization->normalized_upload_id && $normalization->normalized_from_upload_id === $file->upload_id && $normalization->normalizedUpload) {
                $normalizedPath = Storage::disk('public')->path('uploads/'.$normalization->normalizedUpload->filename);
                if (! file_exists($normalizedPath)) {
                    $normalizedPath = Storage::disk('public')->path($normalization->normalizedUpload->filename);
                }
                if (file_exists($normalizedPath)) {
                    $filePath = $normalizedPath;
                    Log::info('WFF validation: using existing normalized file', [
                        'watchface_file_id' => $file->id,
                        'client_package' => $clientPackage,
                        'normalized_upload_id' => $normalization->normalized_upload_id,
                        'normalized_path' => $normalizedPath,
                        'normalized_package' => $normalization->normalized_package,
                    ]);
                } else {
                    Log::warning('WFF validation: normalized file not found, will use original (validation may fail)', [
                        'watchface_file_id' => $file->id,
                        'normalized_upload_id' => $normalization->normalized_upload_id,
                        'normalized_path' => $normalizedPath,
                        'normalized_filename' => $normalization->normalizedUpload->filename,
                    ]);
                }
            } else {
                Log::info('WFF validation: no normalized file available, using original', [
                    'watchface_file_id' => $file->id,
                    'client_package' => $clientPackage,
                    'has_normalization' => $normalization !== null,
                    'has_normalized_upload' => $normalization?->normalizedUpload !== null,
                    'normalized_from_upload_id' => $normalization?->normalized_from_upload_id,
                    'current_upload_id' => $file->upload_id,
                ]);
            }
        }

        $outputDir = storage_path('app/wff-validation');
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }
        $outputPath = $outputDir.'/watchface-'.$file->id.'-'.time().'.json';

        // Логируем, какой файл валидируется
        $fileHash = file_exists($filePath) ? hash_file('sha256', $filePath) : null;
        $isNormalizedFile = $normalization && $normalization->normalized_upload_id && file_exists($filePath) && str_contains($filePath, $normalization->normalizedUpload->filename ?? '');
        $expectedPackage = $clientPackage ? rtrim($clientPackage, '.').'.watchfacepush.'.(strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $file->id) ?: 'w'.$file->id)) : null;

        Log::info('WFF validation: validating file', [
            'watchface_file_id' => $file->id,
            'client_package' => $clientPackage,
            'file_path' => $filePath,
            'file_exists' => file_exists($filePath),
            'file_hash_sha256' => $fileHash ? substr($fileHash, 0, 16).'...' : null,
            'is_normalized' => $isNormalizedFile,
            'repackage_enabled' => $repackageEnabled,
            'repackage_success' => $repackageResult && $repackageResult['success'],
            'expected_package_format' => $expectedPackage,
            'normalized_package' => $normalization?->normalized_package ?? $file->normalized_package,
        ]);

        // КРИТИЧНО: Валидатору нужно передавать только client_package, а не нормализованный package name
        // Валидатор сам проверяет, что package name в манифесте соответствует формату:
        // <client_package>.watchfacepush.<identifier>
        // Если был выполнен repackaging, package name в файле уже изменен на нормализованный,
        // но валидатору передаем только client_package для проверки соответствия
        $packageNameForValidation = $clientPackage;

        // КРИТИЧНО: Проверяем, что если repackaging включен, но не выполнен, валидация не пройдет
        // В этом случае нужно либо выполнить repackaging, либо разрешить установку без валидации
        $hasNormalizedPackage = ($repackageResult && $repackageResult['success'] && isset($repackageResult['normalized']['package']))
            || ($normalization && $normalization->normalized_package);
        $normalizedPackage = $repackageResult && $repackageResult['success'] && isset($repackageResult['normalized']['package'])
            ? $repackageResult['normalized']['package']
            : ($normalization?->normalized_package ?? null);

        Log::info('WFF validation: using client package for validation', [
            'watchface_file_id' => $file->id,
            'client_package' => $clientPackage,
            'repackage_enabled' => $repackageEnabled,
            'repackage_success' => $repackageResult && $repackageResult['success'],
            'has_normalized_package' => $hasNormalizedPackage,
            'normalized_package' => $normalizedPackage,
            'file_path' => $filePath,
            'is_normalized_file' => $isNormalizedFile,
        ]);

        // КРИТИЧНО: Если repackaging включен, но не выполнен, и валидация будет на оригинальном файле,
        // валидация скорее всего не пройдет из-за неправильного package name
        if ($repackageEnabled && ! $hasNormalizedPackage && ! $isNormalizedFile) {
            Log::warning('WFF validation: repackaging enabled but normalized package not available, validation may fail', [
                'watchface_file_id' => $file->id,
                'client_package' => $clientPackage,
                'file_path' => $filePath,
            ]);
        }

        // КРИТИЧНО: Временно устанавливаем client package в конфиг для валидатора
        // Валидатор проверяет, что package name в манифесте соответствует формату:
        // <client_package>.watchfacepush.<identifier>
        $originalClientPackage = config('wff.client_package', '');
        if ($packageNameForValidation !== $originalClientPackage && $packageNameForValidation !== '') {
            config(['wff.client_package' => $packageNameForValidation]);
        }

        // КРИТИЧНО: Логируем, какой файл и client_package используются для валидации
        Log::info('WFF validation: calling validator', [
            'watchface_file_id' => $file->id,
            'client_package' => $packageNameForValidation,
            'file_path' => $filePath,
            'file_exists' => file_exists($filePath),
            'is_normalized_file' => $isNormalizedFile,
            'normalized_package' => $normalizedPackage,
        ]);

        $result = $validator->validatePackage($filePath, $outputPath);

        // Восстанавливаем оригинальный client package
        if ($packageNameForValidation !== $originalClientPackage && $packageNameForValidation !== '') {
            config(['wff.client_package' => $originalClientPackage]);
        }

        // КРИТИЧНО: Логируем результат валидации с детальной информацией
        $token = $result['validationToken'] ?? null;
        $isTempToken = $token && str_starts_with($token, 'temp_');

        Log::info('WFF validation: validator result', [
            'watchface_file_id' => $file->id,
            'client_package' => $packageNameForValidation,
            'valid' => $result['valid'],
            'has_token' => ! empty($token),
            'is_temp_token' => $isTempToken,
            'token_preview' => $token ? (strlen($token) > 20 ? substr($token, 0, 20).'...' : $token) : null,
            'errors' => $result['errors'] ?? [],
            'warnings' => $result['warnings'] ?? [],
            'file_path' => $filePath,
            'file_hash_sha256' => file_exists($filePath) ? substr(hash_file('sha256', $filePath), 0, 16).'...' : null,
            'file_size' => file_exists($filePath) ? filesize($filePath) : null,
            'raw_output' => $result['raw_output'] ?? null,
            'raw_error' => $result['raw_error'] ?? null,
        ]);

        // КРИТИЧНО: Если токен временный, считаем валидацию невалидной
        if ($isTempToken) {
            Log::error('WFF validation: temp token detected, marking as invalid', [
                'watchface_file_id' => $file->id,
                'client_package' => $packageNameForValidation,
                'token' => $token,
            ]);
            $result['valid'] = false;
            $result['validationToken'] = null;
            if (! in_array('temp_token_rejected', $result['errors'] ?? [], true)) {
                $result['errors'] = array_merge($result['errors'] ?? [], ['temp_token_rejected']);
            }
        }

        // КРИТИЧНО: temp_ токены считаются невалидными
        $token = $result['validationToken'] ?? null;
        $isTempToken = $token && str_starts_with($token, 'temp_');
        if ($isTempToken) {
            $result['valid'] = false;
            $result['validationToken'] = null;
            if (! in_array('temp_token_rejected', $result['errors'] ?? [], true)) {
                $result['errors'] = array_merge($result['errors'] ?? [], ['temp_token_rejected']);
            }
        }

        $status = $result['valid'] ? 'valid' : 'invalid';
        if (in_array('validator_disabled', $result['errors'] ?? [], true)) {
            $status = 'skipped';
        } elseif (in_array('validator_jar_not_found', $result['errors'] ?? [], true)) {
            $status = 'error';
        } elseif ($isTempToken || in_array('temp_token_rejected', $result['errors'] ?? [], true)) {
            $status = 'invalid';
        }

        if ($clientPackage !== '') {
            // КРИТИЧНО: Определяем normalized_upload_id для сохранения
            // Если был выполнен repackaging, используем новый файл из результата
            $finalNormalizedUploadId = null;
            $finalNormalizedPackage = null;

            // Проверяем, был ли выполнен repackaging и создан новый файл
            $finalNormalizedUpload = null;
            if ($repackageResult && $repackageResult['success'] && isset($repackageResult['normalized']['upload'])) {
                $finalNormalizedUploadId = $repackageResult['normalized']['upload']->id;
                $finalNormalizedPackage = $repackageResult['normalized']['package'];
                $finalNormalizedUpload = \App\Models\Upload::find($finalNormalizedUploadId);
            } elseif ($normalization && $normalization->normalizedUpload) {
                // Используем существующий нормализованный файл
                $finalNormalizedUploadId = $normalization->normalized_upload_id;
                $finalNormalizedPackage = $normalization->normalized_package;
                $finalNormalizedUpload = $normalization->normalizedUpload;
            }

            // Вычисляем хеш файла для сохранения
            $fileHash = null;
            if ($finalNormalizedUpload) {
                $filePath = \Illuminate\Support\Facades\Storage::disk('public')->path('uploads/'.$finalNormalizedUpload->filename);
                if (! file_exists($filePath)) {
                    $filePath = \Illuminate\Support\Facades\Storage::disk('public')->path($finalNormalizedUpload->filename);
                }
                if (file_exists($filePath)) {
                    $fileHash = hash_file('sha256', $filePath);
                }
            }

            WatchfaceFileNormalization::updateOrCreate(
                [
                    'watchface_file_id' => $file->id,
                    'client_package' => $clientPackage,
                ],
                [
                    'normalized_upload_id' => $finalNormalizedUploadId,
                    'normalized_from_upload_id' => $file->upload_id,
                    'normalized_package' => $finalNormalizedPackage,
                    'file_hash_sha256' => $fileHash,
                    'validation_status' => $status,
                    'validation_token' => $result['validationToken'],
                    'validation_errors' => $result['errors'],
                    'validation_warnings' => $result['warnings'],
                    'validation_report' => $result['raw'],
                    'validated_at' => now(),
                    'validator_version' => config('wff.validator_version'),
                ]
            );
        }
        if ($clientPackage === '' || ($primaryPackage !== '' && $clientPackage === $primaryPackage)) {
            $file->forceFill([
                'validation_status' => $status,
                'validation_token' => $result['validationToken'],
                'validation_errors' => $result['errors'],
                'validation_warnings' => $result['warnings'],
                'validation_report' => $result['raw'],
                'validated_at' => now(),
                'validator_version' => config('wff.validator_version'),
            ])->save();
        }

        if (! $result['valid']) {
            Log::warning('WFF validation failed', [
                'watchface_file_id' => $file->id,
                'errors' => $result['errors'],
                'warnings' => $result['warnings'],
            ]);
        }
    }
}
