<?php

namespace App\Services;

use App\Models\Upload;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceFileNormalization;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfacePriceBaseline;
use App\Models\WatchfaceSale;
use App\Support\WatchfaceLocale;
use App\Support\WatchfacePricing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WatchfaceService
{
    /**
     * Создание нового watchface
     */
    public function create(array $data, int $developerId): Watchface
    {
        $watchface = Watchface::create([
            'developer_id' => $developerId,
            'title' => $data['title'],
            'slug' => Str::slug($data['title']).'-'.uniqid(),
            'description' => $data['description'] ?? null,
            'price' => $data['price'],
            'price_currency' => $data['price_currency'] ?? WatchfacePricing::DEFAULT_CURRENCY,
            'price_input' => $data['price_input'] ?? $data['price'],
            'price_usd' => $data['price_usd'] ?? null,
            'price_eur' => $data['price_eur'] ?? null,
            'discount_price' => $data['discount_price'] ?? null,
            'discount_percent' => $data['discount_percent'] ?? null,
            'discount_start_at' => $data['discount_start_at'] ?? null,
            'discount_end_at' => $data['discount_end_at'] ?? null,
            'discount_notified_at' => null,
            'is_free' => $data['is_free'] ?? false,
            'type' => $data['type'],
            'animated_icon' => $data['animated_icon'] ?? null,
            'status' => 'draft',
            'first_published_at' => null,
        ]);

        $this->syncTranslations($watchface, $data['translations'] ?? [
            WatchfaceLocale::DEFAULT => [
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
            ],
        ]);
        $this->syncCountries(
            $watchface,
            array_key_exists('countries', $data) ? $data['countries'] : WatchfaceLocale::defaultCountryCodes()
        );
        $watchface->prices()->delete();
        WatchfacePriceBaseline::capture($watchface);

        return $watchface;
    }

    /**
     * Обновление watchface
     */
    public function update(Watchface $watchface, array $data): Watchface
    {
        // Изменили название → обновляем slug
        if (isset($data['title']) && $data['title'] !== $watchface->title) {
            $data['slug'] = Str::slug($data['title']).'-'.uniqid();
        }

        $translations = $data['translations'] ?? null;
        $countries = array_key_exists('countries', $data) ? $data['countries'] : null;
        unset($data['translations'], $data['countries'], $data['prices']);

        if (array_key_exists('price', $data) && (int) $data['price'] !== (int) $watchface->price) {
            WatchfacePriceBaseline::recordPriceChange($watchface);
        }

        $watchface->update($data);

        if (is_array($translations)) {
            $this->syncTranslations($watchface, $translations);
        }
        if (is_array($countries)) {
            $this->syncCountries($watchface, $countries);
        }
        $watchface->prices()->delete();

        return $watchface;
    }

    public function syncTranslations(Watchface $watchface, array $translations): void
    {
        $keep = [];
        foreach ($translations as $locale => $row) {
            $locale = WatchfaceLocale::normalizeLocale(is_string($locale) ? $locale : ($row['locale'] ?? null));
            if (! $locale || ! is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $description = array_key_exists('description', $row) ? $row['description'] : null;
            $description = is_string($description) ? trim($description) : null;
            if ($title === '' && ($description === null || $description === '')) {
                $watchface->translations()->where('locale', $locale)->delete();

                continue;
            }
            $watchface->translations()->updateOrCreate(
                ['locale' => $locale],
                [
                    'title' => $title !== '' ? $title : $watchface->title,
                    'description' => $description !== '' ? $description : null,
                ]
            );
            $keep[] = $locale;
        }

        $query = $watchface->translations();
        if ($keep !== []) {
            $query->whereNotIn('locale', $keep)->delete();
        } else {
            $query->delete();
        }
    }

    public function syncCountries(Watchface $watchface, array $countries): void
    {
        $codes = WatchfaceLocale::expandMarketCodes($countries);

        $watchface->countries()->delete();
        foreach ($codes as $code) {
            $watchface->countries()->create(['country_code' => $code]);
        }
    }

    /**
     * Добавление файлов
     */
    public function attachFiles(Watchface $watchface, array $files): void
    {
        // Будем хранить соответствие: какой upload_id породил какой watchface_file_id,
        // чтобы 100% понимать, что нормализуем именно нужный файл.
        $filesToNormalize = [];
        $keepUploadsByType = [];

        foreach ($files as $file) {
            if (! isset($file['type'], $file['upload_id'])) {
                continue;
            }
            $keepUploadsByType[$file['type']][] = (int) $file['upload_id'];
        }

        DB::transaction(function () use ($watchface, $files, &$filesToNormalize, $keepUploadsByType) {
            $singleFileTypes = ['icon', 'banner', 'preview_video', 'push_notification', 'wff'];
            $removedTypes = [];

            foreach ($files as $file) {
                $effectiveType = $file['type'];
                $apkData = null;
                $wffData = null;

                if ($effectiveType === 'apk') {
                    $apkPath = $this->resolveUploadPath((int) $file['upload_id']);
                    if ($apkPath && $this->isWffPackage($apkPath)) {
                        $effectiveType = 'wff';
                    }
                }

                // Для одиночных типов (иконка/баннер/видео) удаляем предыдущие файлы
                if (
                    in_array($effectiveType, $singleFileTypes, true) &&
                    ! in_array($effectiveType, $removedTypes, true)
                ) {
                    $this->removeExistingFilesOfType(
                        $watchface,
                        $effectiveType,
                        $keepUploadsByType[$effectiveType] ?? [],
                        $effectiveType === 'push_notification'
                            ? WatchfaceLocale::normalizeLocale($file['locale'] ?? null)
                            : null
                    );
                    if ($effectiveType !== 'push_notification') {
                        $removedTypes[] = $effectiveType;
                    }
                }

                $fileData = [
                    'watchface_id' => $watchface->id,
                    'upload_id' => $file['upload_id'],
                    'type' => $effectiveType,
                    'sort_order' => $file['sort_order'] ?? 0,
                    'locale' => WatchfaceLocale::normalizeLocale($file['locale'] ?? null),
                ];

                $existingFileQuery = WatchfaceFile::where('watchface_id', $watchface->id)
                    ->where('upload_id', $file['upload_id'])
                    ->where('type', $effectiveType);
                $fileLocale = $fileData['locale'];
                if ($fileLocale) {
                    $existingFileQuery->where('locale', $fileLocale);
                } else {
                    $existingFileQuery->whereNull('locale');
                }
                $existingFile = $existingFileQuery->first();

                if ($existingFile) {
                    $existingFile->update([
                        'sort_order' => $fileData['sort_order'],
                        'locale' => $fileData['locale'],
                    ]);

                    WatchfaceFile::where('watchface_id', $watchface->id)
                        ->where('upload_id', $file['upload_id'])
                        ->where('type', $effectiveType)
                        ->where('id', '!=', $existingFile->id)
                        ->when(
                            $fileLocale,
                            fn ($query) => $query->where('locale', $fileLocale),
                            fn ($query) => $query->whereNull('locale')
                        )
                        ->delete();

                    continue;
                }

                // Если это APK файл, парсим его и сохраняем данные о версии и SDK
                if ($effectiveType === 'apk') {
                    $apkData = $this->parseAndSaveApkData($watchface, $file['upload_id']);

                    // Сохраняем версию и SDK в watchface_files
                    if ($apkData) {
                        $fileData['version'] = $apkData['version'] ?? null;
                        $fileData['version_code'] = $apkData['version_code'] ?? null;
                        $fileData['min_sdk'] = $apkData['min_sdk'] ?? null;
                        $fileData['target_sdk'] = $apkData['target_sdk'] ?? null;
                        $fileData['max_sdk'] = $apkData['max_sdk'] ?? null;

                        // Вычисляем и сохраняем wear_os_version на основе min_sdk (минимальная совместимая версия)
                        // API 36+ (Android 16+) → Wear OS 6.0+
                        // API 35 (Android 15) → Wear OS 5.1+
                        // API 34 (Android 14) → Wear OS 5.0+
                        // API 33 (Android 13) → Wear OS 4.0+
                        // API 30-32 (Android 11-12L) → Wear OS 3.0+
                        // API 25-29 (Android 7.1-10) → Wear OS 2.0+
                        // API 23-24 (Android 6.0-7.0) → Wear OS 1.0+
                        $sdkLevel = $apkData['min_sdk'] ?? null;
                        if ($sdkLevel !== null) {
                            if ($sdkLevel >= 36) {
                                $fileData['wear_os_version'] = 'Wear OS 6.0+';
                            } elseif ($sdkLevel >= 35) {
                                $fileData['wear_os_version'] = 'Wear OS 5.1+';
                            } elseif ($sdkLevel >= 34) {
                                $fileData['wear_os_version'] = 'Wear OS 5.0+';
                            } elseif ($sdkLevel >= 33) {
                                $fileData['wear_os_version'] = 'Wear OS 4.0+';
                            } elseif ($sdkLevel >= 30) {
                                $fileData['wear_os_version'] = 'Wear OS 3.0+';
                            } elseif ($sdkLevel >= 25) {
                                $fileData['wear_os_version'] = 'Wear OS 2.0+';
                            } elseif ($sdkLevel >= 23) {
                                $fileData['wear_os_version'] = 'Wear OS 1.0+';
                            } else {
                                $fileData['wear_os_version'] = 'Not compatible';
                            }
                        }
                    }
                }

                // Если это WFF файл (Watch Face Format), фиксируем метаданные и совместимость
                if ($effectiveType === 'wff') {
                    $wffData = $this->parseAndSaveWffData($watchface, $file['upload_id']);
                    if ($wffData) {
                        $fileData['version'] = $wffData['version'] ?? null;
                        $fileData['version_code'] = $wffData['version_code'] ?? null;
                        $fileData['min_sdk'] = $wffData['min_sdk'] ?? null;
                        $fileData['target_sdk'] = $wffData['target_sdk'] ?? null;
                        $fileData['max_sdk'] = $wffData['max_sdk'] ?? null;
                        $fileData['wear_os_version'] = $wffData['wear_os_version'] ?? 'Wear OS 6.0+';
                    }
                    $fileData['validation_status'] = 'pending';
                    $fileData['validation_token'] = null;
                    $fileData['validation_errors'] = null;
                    $fileData['validation_warnings'] = null;
                    $fileData['validation_report'] = null;
                    $fileData['validated_at'] = null;
                    $fileData['validator_version'] = null;
                }

                // При загрузке apk/wff версия должна быть выше предыдущей
                if (in_array($effectiveType, ['apk', 'wff'], true)) {
                    $newVersionCode = isset($fileData['version_code']) ? (int) $fileData['version_code'] : null;
                    if ($newVersionCode !== null) {
                        $maxExisting = WatchfaceFile::where('watchface_id', $watchface->id)
                            ->whereIn('type', ['apk', 'wff'])
                            ->whereNotNull('version_code')
                            ->max('version_code');
                        if ($maxExisting !== null && $newVersionCode <= (int) $maxExisting) {
                            throw ValidationException::withMessages([
                                'files' => ['Версия загружаемого файла должна быть выше предыдущей (текущая макс. versionCode: '.$maxExisting.', загружено: '.$newVersionCode.').'],
                            ]);
                        }
                    }
                }

                // Создаем файл
                $createdFile = WatchfaceFile::create($fileData);

                // Загружено обновление (новая версия WFF/APK) — показываем кнопку «Уведомить о новой версии»
                if (in_array($effectiveType, ['apk', 'wff'], true)) {
                    $watchface->pending_update_uploaded_at = now();
                    $watchface->save();
                }

                if ($effectiveType === 'wff') {
                    // Убеждаемся, что файл помечен как pending для валидации
                    if ($createdFile->validation_status !== 'pending') {
                        $createdFile->forceFill([
                            'validation_status' => 'pending',
                            'validation_token' => null,
                            'validation_errors' => null,
                            'validation_warnings' => null,
                        ])->save();
                    }

                    // Сохраняем ID файла для нормализации ПОСЛЕ транзакции
                    $filesToNormalize[] = [
                        'watchface_file_id' => $createdFile->id,
                        'upload_id' => (int) $file['upload_id'],
                        'type' => 'wff',
                        'watchface_id' => $watchface->id,
                    ];

                    $this->attachPreviewScreenshotFromWff($watchface, (int) $file['upload_id']);

                    $this->ensureLegacyApkFromWff($watchface, $createdFile, $wffData);
                }

                // Если это APK файл, проверяем и удаляем старые APK файлы с тем же SDK
                // Делаем это ПОСЛЕ создания, чтобы знать ID нового файла
                if ($effectiveType === 'apk' && isset($apkData)) {
                    $this->removeOldApkFilesWithSameSdk($watchface, $apkData['min_sdk'] ?? null, $createdFile->id);

                    // Для всех новых загруженных APK файлов создаем также WFF файл для Push API установки
                    // Это позволяет пользователям со старыми версиями использовать APK, а с новыми - WFF
                    $wffFile = $this->ensureWffFromApk($watchface, $createdFile, $apkData);

                    // Сохраняем ID WFF файла для нормализации ПОСЛЕ транзакции
                    if ($wffFile) {
                        $filesToNormalize[] = [
                            'watchface_file_id' => $wffFile->id,
                            'upload_id' => (int) $wffFile->upload_id,
                            'type' => 'wff_from_apk',
                            'watchface_id' => $watchface->id,
                            'source_apk_file_id' => $createdFile->id,
                            'source_apk_upload_id' => (int) $createdFile->upload_id,
                        ];
                    }
                }
            }
        });

        // КРИТИЧНО: Выполняем нормализацию ПОСЛЕ завершения транзакции БД
        // Это гарантирует, что файлы закоммичены и доступны для обработки
        // Выполнение внутри транзакции может вызывать блокировки БД и проблемы с конфигурацией
        if ($filesToNormalize !== []) {
            // An importer may hold an outer transaction and a row lock.
            DB::afterCommit(fn () => $this->normalizeAttachedFiles($filesToNormalize));
        }
    }

    private function normalizeAttachedFiles(array $filesToNormalize): void
    {
        foreach ($filesToNormalize as $item) {
            $fileId = (int) ($item['watchface_file_id'] ?? 0);
            \Log::info('WFF file attached, starting normalization via wff:normalize command (after transaction)', $item);

            try {
                // Запускаем команду нормализации для этого файла с флагом --force
                \Artisan::call('wff:normalize', [
                    '--file-id' => $fileId,
                    '--force' => true,
                ]);

                $output = \Artisan::output();
                \Log::info('WFF file normalization completed via wff:normalize command', [
                    'watchface_file_id' => $fileId,
                    'command_output' => $output,
                ]);
            } catch (\Throwable $e) {
                \Log::error('WFF file normalization failed via wff:normalize command', [
                    'watchface_file_id' => $fileId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }
    }

    private function resolveUploadPath(int $uploadId): ?string
    {
        $upload = Upload::find($uploadId);
        if (! $upload) {
            return null;
        }

        $path = Storage::disk('public')->path('uploads/'.$upload->filename);
        if (file_exists($path)) {
            return $path;
        }

        $fallback = Storage::disk('public')->path($upload->filename);

        return file_exists($fallback) ? $fallback : null;
    }

    private function isWffPackage(string $apkPath): bool
    {
        try {
            $zip = new \ZipArchive;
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
                        $hasManifest = ! empty($json['id'])
                            || ! empty($json['package'])
                            || ! empty($json['watchface_format'])
                            || ! empty($json['watchFaceFormat']);
                        if ($hasManifest) {
                            break;
                        }
                    }
                }
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! $stat || ! isset($stat['name'])) {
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

            if (! $hasManifest) {
                $pythonScript = base_path('parse_apk.py');
                if (file_exists($pythonScript)) {
                    $command = "python3 \"$pythonScript\" \"$apkPath\" 2>&1";
                    $output = @shell_exec($command);
                    if ($output) {
                        $parsed = json_decode(trim($output), true);
                        if (is_array($parsed) && ! empty($parsed['package_name'])) {
                            $hasManifest = true;
                        }
                    }
                }
            }

            return $hasManifest;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Удаляем старые файлы указанного типа вместе с загрузками
     */
    private function removeExistingFilesOfType(Watchface $watchface, string $type, array $keepUploadIds = [], ?string $locale = null): void
    {
        $query = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', $type)
            ->with('upload');

        if ($type === 'push_notification') {
            if ($locale) {
                $query->where('locale', $locale);
            } else {
                $query->whereNull('locale');
            }
        }

        $existingFiles = $query->get();

        foreach ($existingFiles as $existingFile) {
            if (! empty($keepUploadIds) && in_array((int) $existingFile->upload_id, $keepUploadIds, true)) {
                continue;
            }
            if ($existingFile->upload) {
                $this->deleteUploadFiles($existingFile->upload);
            }
            $existingFile->delete();
        }
    }

    /**
     * Удаляет физические файлы и запись Upload
     */
    private function deleteUploadFiles($upload): void
    {
        if (! $upload) {
            return;
        }

        $paths = [];
        foreach (['filename', 'optimized_filename', 'thumbnail_filename'] as $field) {
            $value = $upload->{$field} ?? null;
            if ($value) {
                $paths[] = 'uploads/'.$value;
            }
        }

        if (! empty($paths)) {
            Storage::disk('public')->delete($paths);
        }

        $upload->delete();
    }

    /**
     * Удаляет старые APK файлы с тем же SDK, если загружена новая версия
     * Удаляет только если SDK одинаковый, если SDK разный - оставляет оба файла
     *
     * @param  int|null  $newMinSdk  Минимальный SDK нового APK файла
     * @param  int  $newFileId  ID только что созданного APK файла
     */
    private function removeOldApkFilesWithSameSdk(Watchface $watchface, ?int $newMinSdk, int $newFileId): void
    {
        if ($newMinSdk === null) {
            return;
        }

        // Находим все старые APK файлы с тем же min_sdk (кроме только что созданного)
        $oldApkFiles = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'apk')
            ->where('min_sdk', $newMinSdk)
            ->where('id', '<', $newFileId) // Исключаем только что созданный файл
            ->get();

        // Удаляем старые файлы
        foreach ($oldApkFiles as $oldFile) {
            // Удаляем upload запись и физический файл
            if ($oldFile->upload) {
                $upload = $oldFile->upload;
                $filePath = \Illuminate\Support\Facades\Storage::disk('public')->path('uploads/'.$upload->filename);
                if (file_exists($filePath)) {
                    @unlink($filePath);
                }
                $upload->delete();
            }
            $oldFile->delete();
        }
    }

    /**
     * Парсинг APK и сохранение данных о версии и SDK
     * Возвращает массив с данными APK
     */
    private function parseAndSaveApkData(Watchface $watchface, int $uploadId): ?array
    {
        $upload = \App\Models\Upload::find($uploadId);
        if (! $upload) {
            return null;
        }

        $filePath = \Illuminate\Support\Facades\Storage::disk('public')->path('uploads/'.$upload->filename);

        if (! file_exists($filePath)) {
            return null;
        }

        // Используем Python скрипт для парсинга APK
        $pythonScript = base_path('parse_apk.py');
        if (file_exists($pythonScript)) {
            $output = @shell_exec("python3 \"$pythonScript\" \"$filePath\" 2>&1");
            if ($output) {
                $parsedData = json_decode(trim($output), true);
                if ($parsedData && isset($parsedData['success']) && $parsedData['success']) {
                    $updateData = [];
                    $returnData = [];

                    // Сохраняем package_name только при первой загрузке (если еще не установлен)
                    if (isset($parsedData['package_name']) && ! $watchface->package_name) {
                        $updateData['package_name'] = $parsedData['package_name'];
                    }

                    // Проверяем, что package_name совпадает (если уже установлен)
                    if ($watchface->package_name && isset($parsedData['package_name'])) {
                        if ($watchface->package_name !== $parsedData['package_name']) {
                            throw new \Exception('Package name mismatch. This APK belongs to a different application.');
                        }
                    }

                    // Обновляем версию и SDK в watchface (берем самую новую версию)
                    if (isset($parsedData['version'])) {
                        // Обновляем версию только если новая версия выше текущей
                        if (! $watchface->version || version_compare($parsedData['version'], $watchface->version, '>')) {
                            $updateData['version'] = $parsedData['version'];
                        }
                        $returnData['version'] = $parsedData['version'];
                    }

                    if (isset($parsedData['version_code']) && is_numeric($parsedData['version_code'])) {
                        $returnData['version_code'] = (int) $parsedData['version_code'];
                    }

                    if (isset($parsedData['min_sdk'])) {
                        // Обновляем min_sdk только если он меньше текущего (более совместимый)
                        if (! $watchface->min_sdk || $parsedData['min_sdk'] < $watchface->min_sdk) {
                            $updateData['min_sdk'] = $parsedData['min_sdk'];
                        }
                        $returnData['min_sdk'] = $parsedData['min_sdk'];
                    }

                    if (isset($parsedData['target_sdk'])) {
                        // Обновляем target_sdk только если он больше текущего (более новый)
                        if (! $watchface->target_sdk || $parsedData['target_sdk'] > $watchface->target_sdk) {
                            $updateData['target_sdk'] = $parsedData['target_sdk'];
                        }
                        $returnData['target_sdk'] = $parsedData['target_sdk'];
                    }

                    if (isset($parsedData['max_sdk'])) {
                        $returnData['max_sdk'] = $parsedData['max_sdk'];
                    }

                    if (isset($parsedData['wear_os_version'])) {
                        // Обновляем wear_os_version на основе min_sdk (минимальная совместимая версия)
                        // API 36+ (Android 16+) → Wear OS 6.0+
                        // API 35 (Android 15) → Wear OS 5.1+
                        // API 34 (Android 14) → Wear OS 5.0+
                        // API 33 (Android 13) → Wear OS 4.0+
                        // API 30-32 (Android 11-12L) → Wear OS 3.0+
                        // API 25-29 (Android 7.1-10) → Wear OS 2.0+
                        // API 23-24 (Android 6.0-7.0) → Wear OS 1.0+
                        $sdkLevel = $parsedData['min_sdk'] ?? null;
                        if ($sdkLevel !== null) {
                            if ($sdkLevel >= 36) {
                                $updateData['wear_os_version'] = 'Wear OS 6.0+';
                            } elseif ($sdkLevel >= 35) {
                                $updateData['wear_os_version'] = 'Wear OS 5.1+';
                            } elseif ($sdkLevel >= 34) {
                                $updateData['wear_os_version'] = 'Wear OS 5.0+';
                            } elseif ($sdkLevel >= 33) {
                                $updateData['wear_os_version'] = 'Wear OS 4.0+';
                            } elseif ($sdkLevel >= 30) {
                                $updateData['wear_os_version'] = 'Wear OS 3.0+';
                            } elseif ($sdkLevel >= 25) {
                                $updateData['wear_os_version'] = 'Wear OS 2.0+';
                            } elseif ($sdkLevel >= 23) {
                                $updateData['wear_os_version'] = 'Wear OS 1.0+';
                            } else {
                                $updateData['wear_os_version'] = 'Not compatible';
                            }
                        }
                    }

                    if (! empty($updateData)) {
                        $watchface->update($updateData);
                    }

                    return $returnData;
                }
            }
        }

        return null;
    }

    /**
     * Парсинг WFF (Watch Face Format) и сохранение базовых метаданных
     */
    private function parseAndSaveWffData(Watchface $watchface, int $uploadId): ?array
    {
        $upload = \App\Models\Upload::find($uploadId);
        if (! $upload) {
            return null;
        }

        $filePath = \Illuminate\Support\Facades\Storage::disk('public')->path('uploads/'.$upload->filename);
        if (! file_exists($filePath)) {
            return null;
        }

        $version = null;
        $packageName = null;
        $minSdk = 34; // Wear OS 6 требует Android 14 / API 34
        $wearOsVersion = 'Wear OS 6.0+';
        $hasDex = false;

        try {
            $zip = new \ZipArchive;
            if ($zip->open($filePath) === true) {
                $candidates = ['metadata.json', 'manifest.json', 'watchface.json'];
                foreach ($candidates as $candidate) {
                    $content = $zip->getFromName($candidate);
                    if ($content) {
                        $json = json_decode($content, true);
                        if (is_array($json)) {
                            $version = $json['version'] ?? $json['watchfaceVersion'] ?? $version;
                            $packageName = $json['id'] ?? $json['package'] ?? $packageName;
                            break;
                        }
                    }
                }

                // Проверяем отсутствие classes.dex (WFF должен быть без кода)
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (! $stat || ! isset($stat['name'])) {
                        continue;
                    }
                    $name = strtolower($stat['name']);
                    if (str_ends_with($name, 'classes.dex')) {
                        $hasDex = true;
                        break;
                    }
                }
                $zip->close();
            }
        } catch (\Throwable $e) {
            \Log::warning('WFF parse error', [
                'upload_id' => $uploadId,
                'error' => $e->getMessage(),
            ]);
        }

        if (! $packageName) {
            $pythonScript = base_path('parse_apk.py');
            if (file_exists($pythonScript)) {
                $command = "python3 \"$pythonScript\" \"$filePath\" 2>&1";
                $output = @shell_exec($command);
                if ($output) {
                    $parsedData = json_decode(trim($output), true);
                    if ($parsedData && isset($parsedData['success']) && $parsedData['success']) {
                        $packageName = $parsedData['package_name'] ?? $packageName;
                        $version = $parsedData['version'] ?? $version;
                        if (! empty($parsedData['min_sdk'])) {
                            $minSdk = max($minSdk, (int) $parsedData['min_sdk']);
                        }
                    }
                }
            }
        }

        if ($hasDex) {
            throw new \Exception('File contains executable code (DEX). WFF must be code-less.');
        }

        $version ??= '1.0.0';

        // Сохраняем минимальные данные в watchface, чтобы каталог знал о требовании Wear OS 6+
        $updateData = [
            'wear_os_version' => $wearOsVersion,
        ];
        // Обновляем package_name только если его еще нет
        if (! $watchface->package_name && $packageName) {
            $updateData['package_name'] = $packageName;
        }
        if (! $watchface->min_sdk || $watchface->min_sdk < $minSdk) {
            $updateData['min_sdk'] = $minSdk;
        }
        if (! $watchface->version || version_compare($version, $watchface->version, '>')) {
            $updateData['version'] = $version;
        }
        if (! empty($updateData)) {
            $watchface->update($updateData);
        }

        return [
            'version' => $version,
            'version_code' => null,
            'min_sdk' => $minSdk,
            'target_sdk' => null,
            'max_sdk' => null,
            'wear_os_version' => $wearOsVersion,
            'package_name' => $packageName,
        ];
    }

    private function attachPreviewScreenshotFromWff(Watchface $watchface, int $uploadId): void
    {
        $filePath = $this->resolveUploadPath($uploadId);
        if (! $filePath) {
            return;
        }

        $existingPreview = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'screenshot')
            ->whereHas('upload', function ($query) {
                $query->where('original_name', 'screenshot.png')
                    ->orWhere('filename', 'like', '%_wff_screenshot_%');
            })
            ->exists();

        if ($existingPreview) {
            return;
        }

        $zip = new \ZipArchive;
        if ($zip->open($filePath) !== true) {
            return;
        }

        $screenshotIndex = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (! $stat || ! isset($stat['name'])) {
                continue;
            }
            $name = strtolower($stat['name']);
            if ($name === 'screenshot.png') {
                $screenshotIndex = $i;
                break;
            }
        }

        if ($screenshotIndex === null) {
            $zip->close();

            return;
        }

        $content = $zip->getFromIndex($screenshotIndex);
        $zip->close();

        if ($content === false || $content === '') {
            return;
        }

        $filename = time().'_wff_screenshot_'.$watchface->id.'.png';
        $storagePath = 'uploads/'.$filename;
        Storage::disk('public')->put($storagePath, $content);

        $upload = Upload::create([
            'filename' => $filename,
            'original_name' => 'screenshot.png',
            'mime' => 'image/png',
            'size' => strlen($content),
            'user_id' => $watchface->developer_id,
        ]);

        WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'type' => 'screenshot',
            'sort_order' => -1,
        ]);
    }

    private function ensureLegacyApkFromWff(Watchface $watchface, WatchfaceFile $wffFile, ?array $wffData): void
    {
        $hasApk = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'apk')
            ->exists();

        if ($hasApk) {
            return;
        }

        $version = $wffData['version'] ?? null;
        $versionCode = $wffData['version_code'] ?? $this->normalizeVersionCode($version);
        $minSdk = $wffData['min_sdk'] ?? null;

        $apkFile = WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $wffFile->upload_id,
            'type' => 'apk',
            'sort_order' => 0,
            'version' => $version,
            'version_code' => $versionCode,
            'min_sdk' => $minSdk,
            'target_sdk' => $wffData['target_sdk'] ?? null,
            'max_sdk' => $wffData['max_sdk'] ?? null,
            'wear_os_version' => $wffData['wear_os_version'] ?? null,
        ]);

        if ($minSdk !== null) {
            $this->removeOldApkFilesWithSameSdk($watchface, $minSdk, $apkFile->id);
        }
    }

    /**
     * Создает WFF файл из APK для поддержки Push API установки
     * Для новых загрузок при необходимости создаются оба варианта файла в БД:
     * - запись типа apk — для legacy/совместимости данных;
     * - WFF — для клиентов Google Play (Watch Face Push API).
     */
    public function ensureWffFromApk(Watchface $watchface, WatchfaceFile $apkFile, ?array $apkData): WatchfaceFile
    {
        // Проверяем, есть ли уже WFF файл для этого циферблата
        $hasWff = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'wff')
            ->exists();

        if ($hasWff) {
            $wffFile = WatchfaceFile::where('watchface_id', $watchface->id)
                ->where('type', 'wff')
                ->first();
            \Log::info('WFF file already exists for watchface, skipping creation', [
                'watchface_id' => $watchface->id,
                'apk_file_id' => $apkFile->id,
                'wff_file_id' => $wffFile->id,
            ]);

            return $wffFile;
        }

        // Создаем WFF файл из того же upload (APK файл может быть использован как WFF)
        // Если APK содержит код, то при валидации будет создан нормализованный WFF файл
        $wffFile = WatchfaceFile::create([
            'watchface_id' => $watchface->id,
            'upload_id' => $apkFile->upload_id,
            'type' => 'wff',
            'sort_order' => 0,
            'version' => $apkData['version'] ?? null,
            'version_code' => $apkData['version_code'] ?? null,
            'min_sdk' => $apkData['min_sdk'] ?? null,
            'target_sdk' => $apkData['target_sdk'] ?? null,
            'max_sdk' => $apkData['max_sdk'] ?? null,
            'wear_os_version' => $apkData['wear_os_version'] ?? null,
            'validation_status' => 'pending',
            'validation_token' => null,
            'validation_errors' => null,
            'validation_warnings' => null,
            'validation_report' => null,
            'validated_at' => null,
            'validator_version' => null,
        ]);

        \Log::info('WFF file created from APK for Push API installation', [
            'watchface_id' => $watchface->id,
            'apk_file_id' => $apkFile->id,
            'wff_file_id' => $wffFile->id,
            'upload_id' => $apkFile->upload_id,
        ]);

        // Валидация будет выполнена через команду wff:normalize в методе attachFiles
        // Это обеспечивает единообразие процесса нормализации

        return $wffFile;
    }

    /**
     * Повторная валидация/нормализация файла после замены upload_id (replaceFile).
     * Гарантирует автоподготовку WFF сразу при загрузке нового файла.
     */
    public function revalidateReplacedFile(Watchface $watchface, WatchfaceFile $file): void
    {
        \Log::info('revalidateReplacedFile: starting', [
            'watchface_id' => $watchface->id,
            'watchface_file_id' => $file->id,
            'file_type' => $file->type,
            'upload_id' => $file->upload_id,
        ]);

        $uploadId = $file->upload_id;
        $filePath = $this->resolveUploadPath($uploadId);
        if (! $filePath || ! file_exists($filePath)) {
            \Log::warning('revalidateReplacedFile: upload file not found', [
                'watchface_file_id' => $file->id,
                'upload_id' => $uploadId,
                'file_path' => $filePath,
            ]);

            return;
        }

        // Если apk на самом деле WFF — меняем тип
        $effectiveType = $file->type;
        if ($effectiveType === 'apk' && $this->isWffPackage($filePath)) {
            $effectiveType = 'wff';
            $file->type = 'wff';
            \Log::info('revalidateReplacedFile: APK detected as WFF, changing type', [
                'watchface_file_id' => $file->id,
            ]);
        }

        if ($effectiveType !== 'wff') {
            \Log::info('revalidateReplacedFile: skipping validation (not WFF)', [
                'watchface_file_id' => $file->id,
                'effective_type' => $effectiveType,
            ]);
            $file->save();

            return;
        }

        // Обновляем метаданные WFF
        $wffData = $this->parseAndSaveWffData($watchface, $uploadId);
        if ($wffData) {
            $file->version = $wffData['version'] ?? null;
            $file->version_code = $wffData['version_code'] ?? null;
            $file->min_sdk = $wffData['min_sdk'] ?? null;
            $file->target_sdk = $wffData['target_sdk'] ?? null;
            $file->max_sdk = $wffData['max_sdk'] ?? null;
            $file->wear_os_version = $wffData['wear_os_version'] ?? 'Wear OS 6.0+';
        }

        // Сброс статусов валидации перед новым прогоном
        $file->validation_status = 'pending';
        $file->validation_token = null;
        $file->validation_errors = null;
        $file->validation_warnings = null;
        $file->validation_report = null;
        $file->validated_at = null;
        $file->validator_version = null;
        $file->save();

        // Удаляем старые нормализации (они уже не соответствуют новому файлу)
        WatchfaceFileNormalization::where('watchface_file_id', $file->id)->delete();

        // КРИТИЧНО: Выполняем нормализацию через команду Artisan
        // Это обеспечивает единообразие с ручным запуском команды wff:normalize
        \Log::info('revalidateReplacedFile: starting normalization via wff:normalize command', [
            'watchface_id' => $watchface->id,
            'watchface_file_id' => $file->id,
            'upload_id' => $uploadId,
        ]);

        try {
            // Запускаем команду нормализации для этого файла с флагом --force
            \Artisan::call('wff:normalize', [
                '--file-id' => $file->id,
                '--force' => true,
            ]);

            $output = \Artisan::output();
            \Log::info('revalidateReplacedFile: normalization completed via wff:normalize command', [
                'watchface_id' => $watchface->id,
                'watchface_file_id' => $file->id,
                'command_output' => $output,
            ]);
        } catch (\Throwable $e) {
            \Log::error('revalidateReplacedFile: normalization failed via wff:normalize command', [
                'watchface_id' => $watchface->id,
                'watchface_file_id' => $file->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    private function normalizeVersionCode(?string $version): ?int
    {
        if ($version === null) {
            return null;
        }

        if (is_numeric($version)) {
            return (int) $version;
        }

        $digits = preg_replace('/\D/', '', $version);

        return $digits !== '' ? (int) $digits : null;
    }

    /**
     * Публикация
     */
    public function publish(Watchface $watchface): Watchface
    {
        $attrs = ['status' => 'published'];
        if ($watchface->restored_at) {
            $attrs['restored_at'] = null;
        }

        $watchface->update($attrs);

        return $watchface;
    }

    /**
     * Снятие публикации
     */
    public function unpublish(Watchface $watchface): Watchface
    {
        $watchface->update(['status' => 'draft']);

        return $watchface;
    }

    /**
     * Удаление товара
     */
    public function delete(Watchface $watchface): void
    {
        $watchface->delete();
    }

    /**
     * Проверяет, были ли у циферблата покупки, загрузки или установки
     */
    public function hasUserInteractions(Watchface $watchface): bool
    {
        return WatchfaceSale::where('watchface_id', $watchface->id)->exists()
            || WatchfaceDownload::where('watchface_id', $watchface->id)->exists()
            || WatchfaceInstallation::where('watchface_id', $watchface->id)->exists();
    }
}
