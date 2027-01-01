<?php

/**
 * Тестовый скрипт для проверки WFF repackaging и валидации
 * 
 * Использование: php artisan tinker
 * Затем: require base_path('tests/test_wff_validation.php');
 */

use App\Models\WatchfaceFile;
use App\Services\WffRepackagerService;
use App\Services\WffValidatorService;
use App\Jobs\ValidateWffPackage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

function testWffValidation($watchfaceFileId, $clientPackage = null) {
    echo "=== Тест WFF валидации ===\n";
    echo "Watchface File ID: $watchfaceFileId\n";
    echo "Client Package: " . ($clientPackage ?? 'не указан') . "\n\n";
    
    $file = WatchfaceFile::with(['upload', 'normalizedUpload'])->find($watchfaceFileId);
    if (!$file) {
        echo "ОШИБКА: Файл не найден\n";
        return;
    }
    
    if ($file->type !== 'wff') {
        echo "ОШИБКА: Файл не является WFF\n";
        return;
    }
    
    if (!$file->upload) {
        echo "ОШИБКА: Upload не найден\n";
        return;
    }
    
    $filePath = Storage::disk('public')->path('uploads/' . $file->upload->filename);
    if (!file_exists($filePath)) {
        $filePath = Storage::disk('public')->path($file->upload->filename);
    }
    
    if (!file_exists($filePath)) {
        echo "ОШИБКА: Файл не найден: {$file->upload->filename}\n";
        return;
    }
    
    echo "Файл найден: $filePath\n";
    echo "Размер: " . filesize($filePath) . " байт\n\n";
    
    // Проверяем настройки
    $repackageEnabled = config('wff.repackage.enabled', false);
    $validatorEnabled = config('wff.enabled', false);
    $clientPackageFromConfig = config('wff.client_package', '');
    
    echo "=== Настройки ===\n";
    echo "Repackaging включен: " . ($repackageEnabled ? 'ДА' : 'НЕТ') . "\n";
    echo "Валидатор включен: " . ($validatorEnabled ? 'ДА' : 'НЕТ') . "\n";
    echo "Client Package из конфига: " . ($clientPackageFromConfig ?: 'не указан') . "\n";
    
    if ($clientPackage) {
        config(['wff.client_package' => $clientPackage]);
        echo "Client Package установлен: $clientPackage\n";
    }
    
    echo "\n";
    
    // Проверяем инструменты repackaging
    if ($repackageEnabled) {
        echo "=== Проверка инструментов repackaging ===\n";
        $apktoolJar = config('wff.repackage.apktool_jar', '');
        $zipalignPath = config('wff.repackage.zipalign_path', '');
        $apksignerPath = config('wff.repackage.apksigner_path', '');
        $keystorePath = config('wff.repackage.keystore_path', '');
        
        echo "Apktool: " . ($apktoolJar && file_exists($apktoolJar) ? "✓ $apktoolJar" : "✗ не найден") . "\n";
        echo "Zipalign: " . ($zipalignPath && file_exists($zipalignPath) ? "✓ $zipalignPath" : "✗ не найден") . "\n";
        echo "Apksigner: " . ($apksignerPath && file_exists($apksignerPath) ? "✓ $apksignerPath" : "✗ не найден") . "\n";
        echo "Keystore: " . ($keystorePath && file_exists($keystorePath) ? "✓ $keystorePath" : "✗ не найден") . "\n";
        echo "\n";
    }
    
    // Проверяем инструменты валидации
    if ($validatorEnabled) {
        echo "=== Проверка инструментов валидации ===\n";
        $validatorJar = config('wff.validator_jar', '');
        echo "Validator JAR: " . ($validatorJar && file_exists($validatorJar) ? "✓ $validatorJar" : "✗ не найден") . "\n";
        echo "\n";
    }
    
    // Тестируем repackaging
    if ($repackageEnabled) {
        echo "=== Тест repackaging ===\n";
        try {
            $repackager = app(WffRepackagerService::class);
            $result = $repackager->repackage($file, $filePath);
            
            if ($result['success']) {
                echo "✓ Repackaging успешен\n";
                echo "Нормализованный package: " . $result['normalized']['package'] . "\n";
                echo "Нормализованный файл: " . $result['normalized']['path'] . "\n";
                echo "Размер: " . filesize($result['normalized']['path']) . " байт\n";
                
                // Проверяем package name в нормализованном файле
                $zip = new ZipArchive();
                if ($zip->open($result['normalized']['path']) === true) {
                    $manifest = $zip->getFromName('AndroidManifest.xml');
                    if ($manifest) {
                        if (preg_match('/package\s*=\s*["\']([^"\']+)["\']/i', $manifest, $matches)) {
                            $packageInFile = $matches[1];
                            echo "Package name в файле: $packageInFile\n";
                            if ($packageInFile === $result['normalized']['package']) {
                                echo "✓ Package name совпадает\n";
                            } else {
                                echo "✗ Package name НЕ совпадает!\n";
                            }
                        } else {
                            echo "✗ Package name не найден в манифесте\n";
                        }
                    }
                    $zip->close();
                }
            } else {
                echo "✗ Repackaging не удался\n";
                echo "Ошибки: " . implode(', ', $result['errors']) . "\n";
            }
        } catch (\Exception $e) {
            echo "✗ Ошибка repackaging: " . $e->getMessage() . "\n";
        }
        echo "\n";
    }
    
    // Тестируем валидацию
    if ($validatorEnabled) {
        echo "=== Тест валидации ===\n";
        try {
            $validator = app(WffValidatorService::class);
            $outputPath = storage_path('app/wff-validation/test-' . time() . '.json');
            $result = $validator->validatePackage($filePath, $outputPath);
            
            echo "Валидация прошла: " . ($result['valid'] ? 'ДА' : 'НЕТ') . "\n";
            echo "Токен: " . ($result['validationToken'] ? substr($result['validationToken'], 0, 20) . '...' : 'отсутствует') . "\n";
            if (!empty($result['errors'])) {
                echo "Ошибки: " . implode(', ', $result['errors']) . "\n";
            }
            if (!empty($result['warnings'])) {
                echo "Предупреждения: " . implode(', ', $result['warnings']) . "\n";
            }
        } catch (\Exception $e) {
            echo "✗ Ошибка валидации: " . $e->getMessage() . "\n";
        }
        echo "\n";
    }
    
    // Тестируем полный процесс через Job
    echo "=== Тест полного процесса (ValidateWffPackage Job) ===\n";
    try {
        $job = new ValidateWffPackage($file->id, $clientPackage, config('wff.client_package', ''));
        $job->handle(app(WffValidatorService::class), app(WffRepackagerService::class));
        
        // Обновляем данные
        $file = WatchfaceFile::with(['upload', 'normalizedUpload'])->find($file->id);
        
        echo "Статус валидации: " . ($file->validation_status ?? 'не установлен') . "\n";
        echo "Токен валидации: " . ($file->validation_token ? substr($file->validation_token, 0, 20) . '...' : 'отсутствует') . "\n";
        if (!empty($file->validation_errors)) {
            echo "Ошибки валидации: " . implode(', ', $file->validation_errors) . "\n";
        }
        if (!empty($file->validation_warnings)) {
            echo "Предупреждения: " . implode(', ', $file->validation_warnings) . "\n";
        }
        
        if ($clientPackage) {
            $normalization = \App\Models\WatchfaceFileNormalization::with('normalizedUpload')
                ->where('watchface_file_id', $file->id)
                ->where('client_package', $clientPackage)
                ->first();
            
            if ($normalization) {
                echo "\nНормализация для client_package '$clientPackage':\n";
                echo "  Статус: " . ($normalization->validation_status ?? 'не установлен') . "\n";
                echo "  Токен: " . ($normalization->validation_token ? substr($normalization->validation_token, 0, 20) . '...' : 'отсутствует') . "\n";
                echo "  Package: " . ($normalization->normalized_package ?? 'не установлен') . "\n";
                if ($normalization->normalizedUpload) {
                    echo "  Нормализованный файл: " . $normalization->normalizedUpload->filename . "\n";
                }
            }
        }
    } catch (\Exception $e) {
        echo "✗ Ошибка: " . $e->getMessage() . "\n";
        echo "Trace: " . $e->getTraceAsString() . "\n";
    }
    
    echo "\n=== Тест завершен ===\n";
}

// Пример использования:
// testWffValidation(2176, 'com.watchapps.app.debug');
