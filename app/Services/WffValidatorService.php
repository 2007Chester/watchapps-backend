<?php

namespace App\Services;

use Symfony\Component\Process\Process;

class WffValidatorService
{
    public function validatePackage(string $apkPath, string $outputPath): array
    {
        $validatorJar = config('wff.validator_jar');
        $timeout = (int) config('wff.timeout', 120);
        $enabled = (bool) config('wff.enabled', false);
        $clientPackage = (string) config('wff.client_package', '');

        if (! $enabled) {
            return [
                'valid' => false,
                'validationToken' => null,
                'warnings' => [],
                'errors' => ['validator_disabled'],
                'raw' => null,
            ];
        }

        if (! $validatorJar || ! file_exists($validatorJar)) {
            return [
                'valid' => false,
                'validationToken' => null,
                'warnings' => [],
                'errors' => ['validator_jar_not_found'],
                'raw' => null,
            ];
        }

        if ($clientPackage === '') {
            return [
                'valid' => false,
                'validationToken' => null,
                'warnings' => [],
                'errors' => ['validator_client_package_missing'],
                'raw' => null,
            ];
        }

        $process = new Process([
            'java',
            '-jar',
            $validatorJar,
            '-a',
            $apkPath,
            '-p',
            $clientPackage,
        ]);
        $process->setTimeout($timeout);
        $process->run();

        $rawOutput = trim($process->getOutput());
        $rawError = trim($process->getErrorOutput());

        // КРИТИЧНО: Логируем полный вывод валидатора для диагностики
        \Log::info('WFF validator raw output', [
            'apk_path' => $apkPath,
            'client_package' => $clientPackage,
            'exit_code' => $process->getExitCode(),
            'stdout_length' => strlen($rawOutput),
            'stderr_length' => strlen($rawError),
            'stdout_preview' => strlen($rawOutput) > 500 ? substr($rawOutput, 0, 500).'...' : $rawOutput,
            'stderr_preview' => strlen($rawError) > 500 ? substr($rawError, 0, 500).'...' : $rawError,
        ]);

        // КРИТИЧНО: Сохраняем полный вывод для диагностики
        $raw = null;
        if (file_exists($outputPath)) {
            $raw = file_get_contents($outputPath);
        } elseif ($rawOutput !== '') {
            $raw = $rawOutput;
        } elseif ($rawError !== '') {
            $raw = $rawError;
        }

        // Сохраняем полный вывод в файл для последующего анализа
        if ($raw && $outputPath) {
            @file_put_contents($outputPath, json_encode([
                'stdout' => $rawOutput,
                'stderr' => $rawError,
                'combined' => $raw,
                'exit_code' => $process->getExitCode(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        if (! $raw) {
            return [
                'valid' => false,
                'validationToken' => null,
                'warnings' => [],
                'errors' => [
                    'validator_no_output',
                    $rawError ?: $rawOutput,
                ],
                'raw' => null,
                'raw_output' => $rawOutput,
                'raw_error' => $rawError,
            ];
        }

        $data = null;
        $trimmed = ltrim($raw);
        if ($trimmed !== '' && (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '['))) {
            $data = json_decode($raw, true);
        } elseif ($rawError !== '' && $rawError !== $raw) {
            $errorTrimmed = ltrim($rawError);
            if ($errorTrimmed !== '' && (str_starts_with($errorTrimmed, '{') || str_starts_with($errorTrimmed, '['))) {
                $data = json_decode($rawError, true);
                $raw = $rawError;
            }
        }

        if (is_array($data)) {
            $token = $data['validationToken'] ?? null;
            $isValid = (bool) ($data['valid'] ?? false);

            // КРИТИЧНО: temp_ токены считаются невалидными - это признак неуспешной валидации
            if ($token && str_starts_with($token, 'temp_')) {
                $isValid = false;
                \Log::warning('WFF validator returned temp token, treating as invalid', [
                    'token' => $token,
                    'raw_data' => $data,
                ]);
            }

            return [
                'valid' => $isValid,
                'validationToken' => $isValid ? $token : null,
                'warnings' => $data['warnings'] ?? [],
                'errors' => $isValid ? ($data['errors'] ?? []) : array_merge($data['errors'] ?? [], ['temp_token_rejected']),
                'raw' => $data,
                'raw_output' => $rawOutput,
                'raw_error' => $rawError,
            ];
        }

        $lowerRaw = strtolower($raw);
        $isSuccess = str_contains($lowerRaw, 'validation is successful')
            || str_contains($lowerRaw, 'validation successful');
        $isFailure = str_contains($lowerRaw, 'validation is unsuccessful')
            || str_contains($lowerRaw, 'validation unsuccessful');
        $token = null;
        if (preg_match('/(?:validation token|generated token)\\s*[:=]\\s*(\\S+)/i', $raw, $match)) {
            $token = $match[1];
        }

        if ($isSuccess) {
            if ($token === null || str_starts_with($token, 'temp_')) {
                return [
                    'valid' => false,
                    'validationToken' => null,
                    'warnings' => [],
                    'errors' => $token === null ? ['validator_token_missing'] : ['temp_token_rejected'],
                    'raw' => $raw,
                    'raw_output' => $rawOutput,
                    'raw_error' => $rawError,
                ];
            }

            return [
                'valid' => true,
                'validationToken' => $token,
                'warnings' => [],
                'errors' => [],
                'raw' => $raw,
                'raw_output' => $rawOutput,
                'raw_error' => $rawError,
            ];
        }

        $failureMessage = null;
        if (preg_match('/Failed check: CheckFailure\\{[^}]*failureMessage=([^}]+)\\}/i', $raw, $match)) {
            $failureMessage = trim($match[1]);
        } elseif (preg_match('/failureMessage=([^}]+)\\}/i', $raw, $match)) {
            $failureMessage = trim($match[1]);
        }

        // Специальная обработка: если все критичные проверки прошли, но Memory footprint падает с NullPointerException
        // это известный баг валидатора Google, а не проблема с файлом
        $isMemoryFootprintNullPointer = false;
        if ($failureMessage && str_contains($failureMessage, 'NullPointerException')) {
            // Проверяем, что это именно Memory footprint проверка
            if (preg_match('/Failed check: CheckFailure\\{name=Memory footprint[^}]*failureMessage=([^}]+)\\}/i', $raw, $match)) {
                $isMemoryFootprintNullPointer = true;
            }
        }

        // Если это только Memory footprint с NullPointerException и все остальные проверки прошли,
        // считаем валидацию успешной (это баг валидатора Google, а не проблема файла)
        if ($isMemoryFootprintNullPointer) {
            // Подсчитываем количество успешных проверок
            preg_match_all('/Successful check: CheckSuccess\\{name=([^,]+)/i', $raw, $successMatches);
            $successCount = count($successMatches[1] ?? []);

            // Если прошло хотя бы 8 критичных проверок (из 9), считаем файл валидным
            // Критичные проверки: APK size, File contents, AndroidManifest, Watch face definition files,
            // Watch Face Format validator run, Watch Face Format version property, Minimum SDK version,
            // Package name, APK signature validation
            if ($successCount >= 8) {
                // Пытаемся извлечь токен из отчета (может быть в других местах)
                $token = null;
                if (preg_match('/(?:validation token|generated token)\\s*[:=]\\s*(\\S+)/i', $raw, $match)) {
                    $token = $match[1];
                }

                // КРИТИЧНО: Если токен не найден, валидация считается невалидной
                // temp_ токены нельзя использовать для установки - это признак неуспешной валидации
                // Даже если это баг валидатора (Memory footprint NullPointerException), без токена установка невозможна
                // Согласно документации Google: токен появляется только при успешной валидации
                // Поэтому если валидатор говорит "Validation is unsuccessful", валидация считается невалидной
                return [
                    'valid' => false,
                    'validationToken' => null,
                    'warnings' => ['memory_footprint_validator_bug', 'no_valid_token_generated'],
                    'errors' => ['validator_token_missing', 'validation_unsuccessful'],
                    'raw' => $raw,
                    'raw_output' => $rawOutput,
                    'raw_error' => $rawError,
                ];
            }
        }

        return [
            'valid' => false,
            'validationToken' => null,
            'warnings' => [],
            'errors' => array_values(array_filter([
                $isFailure ? 'validator_failed' : 'validator_invalid_output',
                $failureMessage,
            ])),
            'raw' => $raw,
        ];
    }
}
