<?php

namespace App\Http\Controllers;

use App\Models\Upload;
use App\Services\ConstructorHandNormalizer;
use App\Services\ConstructorIconNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Symfony\Component\Process\Process;

class UploadController extends Controller
{
    public function store(Request $request)
    {
        $request->validate(['type' => 'nullable|string']);
        if ($request->input('type') === 'push_notification') {
            $request->validate(['file' => 'required|image|mimes:jpeg,png,webp|max:5120|dimensions:max_width=4096,max_height=4096']);
        }

        // Логируем информацию о запросе для отладки
        \Log::info('Upload request', [
            'has_file' => $request->hasFile('file'),
            'content_length' => $request->header('Content-Length'),
            'content_type' => $request->header('Content-Type'),
        ]);

        // Получаем файл до валидации, чтобы проверить его наличие
        $file = $request->file('file');

        if (! $file) {
            \Log::warning('No file in upload request');

            return response()->json([
                'message' => 'Файл не был загружен',
                'errors' => ['file' => ['Файл не был загружен. Возможно, размер файла превышает лимит сервера.']],
            ], 422);
        }

        // Проверяем, что файл валиден ПЕРЕД попыткой получить его свойства
        if (! $file->isValid()) {
            $errorCode = $file->getError();
            $errorMessages = [
                UPLOAD_ERR_INI_SIZE => 'Размер файла превышает upload_max_filesize ('.ini_get('upload_max_filesize').')',
                UPLOAD_ERR_FORM_SIZE => 'Размер файла превышает MAX_FILE_SIZE',
                UPLOAD_ERR_PARTIAL => 'Файл был загружен частично',
                UPLOAD_ERR_NO_FILE => 'Файл не был загружен',
                UPLOAD_ERR_NO_TMP_DIR => 'Отсутствует временная папка',
                UPLOAD_ERR_CANT_WRITE => 'Не удалось записать файл на диск',
                UPLOAD_ERR_EXTENSION => 'Загрузка файла была остановлена расширением',
            ];

            $errorMessage = $errorMessages[$errorCode] ?? 'Неизвестная ошибка загрузки файла';

            \Log::warning('File is not valid', [
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'max_upload' => ini_get('upload_max_filesize'),
                'post_max' => ini_get('post_max_size'),
            ]);

            return response()->json([
                'message' => $errorMessage,
                'errors' => ['file' => [$errorMessage]],
            ], 422);
        }

        // Логируем информацию о файле (теперь файл точно валиден)
        \Log::info('File info', [
            'original_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'mime' => $file->getMimeType(),
            'max_upload' => ini_get('upload_max_filesize'),
            'post_max' => ini_get('post_max_size'),
        ]);

        // Проверка файла
        try {
            $request->validate([
                'file' => 'required|file|max:100000', // до 100 MB (в килобайтах)
                'purpose' => 'nullable|string|in:hand,hand_other,icon,showcase',
            ], [
                'file.required' => 'Файл обязателен для загрузки',
                'file.file' => 'Загруженный файл не является файлом',
                'file.max' => 'Размер файла не должен превышать 100 МБ. Текущий размер: '.round($file->getSize() / 1024 / 1024, 2).' МБ',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::warning('Validation failed', ['errors' => $e->errors()]);

            return response()->json([
                'message' => 'Ошибка валидации файла',
                'errors' => $e->errors(),
            ], 422);
        }

        $purpose = (string) $request->input('purpose', '');
        if (in_array($purpose, ['hand', 'hand_other'], true)) {
            return $this->storeNormalizedHand($request, $file, $purpose);
        }
        if ($purpose === 'icon') {
            return $this->storeNormalizedIcon($request, $file);
        }
        // Обзоры: только сохранить файл, без Intervention/WebP — иначе клиент «висит» на 99%
        if ($purpose === 'showcase') {
            return $this->storeShowcaseMedia($request, $file);
        }

        // Генерируем базовое имя файла
        $baseName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $extension = $file->getClientOriginalExtension();
        if ($request->input("type") === "push_notification") {
            $baseName = bin2hex(random_bytes(16));
            $extension = $file->guessExtension();
        }
        $timestamp = time();
        $filename = $timestamp.'_'.$baseName.'.'.$extension;
        if (in_array(strtolower($extension), ['apk', 'wff'], true)) {
            $filename = bin2hex(random_bytes(16)).'.'.strtolower($extension);
        }

        // Проверяем, является ли файл изображением
        $isImage = str_starts_with($file->getMimeType(), 'image/');
        $thumbnailFilename = null;
        $smallThumbnailFilename = null;
        $optimizedFilename = null;

        if ($isImage) {
            try {
                // Создаем менеджер изображений
                $manager = new ImageManager(new Driver);

                // Загружаем изображение
                $image = $manager->read($file->getRealPath());
                $originalWidth = $image->width();
                $originalHeight = $image->height();

                // Определяем тип файла для оптимизированной версии (WebP предпочтительнее)
                $optimizedExtension = 'webp';
                $optimizedMime = 'image/webp';

                // Если WebP не поддерживается, используем JPEG
                if (! function_exists('imagewebp')) {
                    $optimizedExtension = 'jpg';
                    $optimizedMime = 'image/jpeg';
                }

                // Создаем оптимизированную версию (максимальный размер для скриншотов: 1920x1080 или 1080x1920)
                // Для других изображений (icon, banner) используем другие размеры
                $maxWidth = 1920;
                $maxHeight = 1080;

                // Определяем ориентацию и масштабируем
                if ($originalWidth > $originalHeight) {
                    // Горизонтальное изображение
                    if ($originalWidth > $maxWidth) {
                        $ratio = $maxWidth / $originalWidth;
                        $newHeight = (int) ($originalHeight * $ratio);
                        $image->resize($maxWidth, $newHeight);
                    }
                } else {
                    // Вертикальное изображение
                    if ($originalHeight > $maxHeight) {
                        $ratio = $maxHeight / $originalHeight;
                        $newWidth = (int) ($originalWidth * $ratio);
                        $image->resize($newWidth, $maxHeight);
                    }
                }

                // Сохраняем оптимизированную версию
                $optimizedFilename = $timestamp.'_'.$baseName.'_optimized.'.$optimizedExtension;
                $optimizedPath = Storage::disk('public')->path('uploads/'.$optimizedFilename);

                if ($optimizedExtension === 'webp') {
                    $image->toWebp(85)->save($optimizedPath);
                } else {
                    $image->toJpeg(85)->save($optimizedPath);
                }

                // Создаем thumbnail (400x300 для горизонтальных, 300x400 для вертикальных)
                $thumbnailWidth = 400;
                $thumbnailHeight = 300;

                if ($originalWidth > $originalHeight) {
                    // Горизонтальное
                    $thumbnail = $manager->read($file->getRealPath());
                    $ratio = $thumbnailWidth / $originalWidth;
                    $thumbHeight = (int) ($originalHeight * $ratio);
                    $thumbnail->resize($thumbnailWidth, $thumbHeight);
                } else {
                    // Вертикальное
                    $thumbnail = $manager->read($file->getRealPath());
                    $ratio = $thumbnailHeight / $originalHeight;
                    $thumbWidth = (int) ($originalWidth * $ratio);
                    $thumbnail->resize($thumbWidth, $thumbnailHeight);
                }

                $thumbnailFilename = $timestamp.'_'.$baseName.'_thumb.'.$optimizedExtension;
                $thumbnailPath = Storage::disk('public')->path('uploads/'.$thumbnailFilename);

                if ($optimizedExtension === 'webp') {
                    $thumbnail->toWebp(80)->save($thumbnailPath);
                } else {
                    $thumbnail->toJpeg(80)->save($thumbnailPath);
                }

                // Маленький квадратный thumbnail для часов (64x64, WebP/JPEG)
                $smallThumbnail = $manager->read($file->getRealPath());
                $smallThumbnail->cover(64, 64);
                $smallThumbnailFilename = $timestamp.'_'.$baseName.'_thumb64.'.$optimizedExtension;
                $smallThumbnailPath = Storage::disk('public')->path('uploads/'.$smallThumbnailFilename);
                if ($optimizedExtension === 'webp') {
                    $smallThumbnail->toWebp(80)->save($smallThumbnailPath);
                } else {
                    $smallThumbnail->toJpeg(80)->save($smallThumbnailPath);
                }

                // Сохраняем оригинал (если это не WebP, конвертируем в оптимизированный формат)
                $originalPath = Storage::disk('public')->path('uploads/'.$filename);
                if ($optimizedExtension === 'webp' && $extension !== 'webp') {
                    // Сохраняем оригинал как есть, но используем оптимизированную версию как основную
                    $file->storeAs('uploads', $filename, 'public');
                } else {
                    // Если формат уже оптимальный, просто сохраняем
                    $file->storeAs('uploads', $filename, 'public');
                }

            } catch (\Exception $e) {
                \Log::error('Error processing image: '.$e->getMessage());
                // Если обработка изображения не удалась, сохраняем оригинал как есть
                $file->storeAs('uploads', $filename, 'public');
            }
        } else {
            // Для не-изображений просто сохраняем оригинал
            $file->storeAs('uploads', $filename, 'public');
        }

        // Запись в БД
        $upload = Upload::create([
            'filename' => $filename,
            'thumbnail_filename' => $thumbnailFilename,
            'small_thumbnail_filename' => $smallThumbnailFilename,
            'optimized_filename' => $optimizedFilename,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $isImage && $optimizedFilename ? ($optimizedExtension === 'webp' ? 'image/webp' : 'image/jpeg') : $file->getMimeType(),
            'size' => $file->getSize(),
            'user_id' => $request->user()->id ?? null,
        ]);

        // Определяем URL для возврата (используем оптимизированную версию для изображений, если она есть)
        $returnFilename = $optimizedFilename ?: $filename;
        $returnUrl = $this->getFileUrl($returnFilename);

        return response()->json([
            'id' => $upload->id,
            'filename' => $returnFilename,
            'url' => $returnUrl,
            'thumbnail_url' => $thumbnailFilename ? $this->getFileUrl($thumbnailFilename) : null,
        ]);
    }

    /**
     * Парсинг APK файла для получения версии и совместимости Wear OS
     */
    public function parseApk(Request $request)
    {
        $request->validate([
            'upload_id' => 'required|integer|exists:uploads,id',
        ]);

        $upload = Upload::findOrFail($request->upload_id);

        // Проверяем, что файл принадлежит текущему пользователю
        if ($upload->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        // Проверяем, что это APK файл
        if ($upload->mime !== 'application/vnd.android.package-archive' &&
            ! str_ends_with($upload->original_name, '.apk')) {
            return response()->json([
                'error' => 'File is not an APK',
                'message' => 'Файл не является APK',
            ], 400);
        }

        // Файл сохраняется в uploads/, поэтому нужно добавить эту папку к пути
        $filePath = Storage::disk('public')->path('uploads/'.$upload->filename);

        // Проверяем, существует ли файл
        if (! file_exists($filePath)) {
            // Пробуем без uploads/ (на случай, если путь уже содержит uploads)
            $filePath = Storage::disk('public')->path($upload->filename);
        }

        \Log::info('APK file path', [
            'filename' => $upload->filename,
            'file_path' => $filePath,
            'file_exists' => file_exists($filePath),
        ]);

        // Парсим APK используя Python скрипт (более надежный метод)
        $version = null;
        $wearOsVersion = null;
        $packageName = null;
        $minSdk = null;
        $maxSdk = null;
        $targetSdk = null;

        // Пытаемся использовать Python скрипт для парсинга (самый надежный метод)
        $pythonScript = base_path('parse_apk.py');
        if (file_exists($pythonScript)) {
            $output = $this->packageInfo($pythonScript, $filePath);

            if ($output) {
                $parsedData = json_decode(trim($output), true);
                \Log::info('APK parser parsed data', ['parsed_data' => $parsedData]);

                if ($parsedData && isset($parsedData['success']) && $parsedData['success']) {
                    $version = $parsedData['version'] ?? null;
                    $wearOsVersion = $parsedData['wear_os_version'] ?? null;
                    $packageName = $parsedData['package_name'] ?? null;
                    $minSdk = $parsedData['min_sdk'] ?? null;
                    $maxSdk = $parsedData['max_sdk'] ?? null;
                    $targetSdk = $parsedData['target_sdk'] ?? null;

                    \Log::info('APK parser extracted values', [
                        'version' => $version,
                        'min_sdk' => $minSdk,
                        'target_sdk' => $targetSdk,
                        'max_sdk' => $maxSdk,
                        'wear_os_version' => $wearOsVersion,
                        'package_name' => $packageName,
                    ]);
                } else {
                    \Log::warning('APK parser returned unsuccessful result', ['parsed_data' => $parsedData]);
                }
            } else {
                \Log::warning('APK parser returned no output');
            }
        } else {
            \Log::warning('APK parser script not found', ['script_path' => $pythonScript]);
        }

        // Устанавливаем значения по умолчанию только если парсинг не дал результатов
        // Если версия была успешно распарсена, но равна '1.0.0', это может быть реальная версия
        // Поэтому устанавливаем по умолчанию только если version === null
        if ($version === null) {
            $version = '1.0.0';
        }
        if ($wearOsVersion === null) {
            // Если min_sdk был распарсен, но wear_os_version нет, вычисляем его
            // Используем min_sdk для определения минимальной совместимой версии Wear OS
            $sdkLevel = $minSdk;
            if ($sdkLevel !== null) {
                if ($sdkLevel >= 36) {
                    // API 36+ (Android 16+) → Wear OS 6.0+
                    $wearOsVersion = 'Wear OS 6.0+';
                } elseif ($sdkLevel >= 35) {
                    // API 35 (Android 15) → Wear OS 5.1+
                    $wearOsVersion = 'Wear OS 5.1+';
                } elseif ($sdkLevel >= 34) {
                    // API 34 (Android 14) → Wear OS 5.0+
                    $wearOsVersion = 'Wear OS 5.0+';
                } elseif ($sdkLevel >= 33) {
                    // API 33 (Android 13) → Wear OS 4.0+
                    $wearOsVersion = 'Wear OS 4.0+';
                } elseif ($sdkLevel >= 30) {
                    // API 30-32 (Android 11-12L) → Wear OS 3.0+
                    $wearOsVersion = 'Wear OS 3.0+';
                } elseif ($sdkLevel >= 25) {
                    // API 25-29 (Android 7.1-10) → Wear OS 2.0+
                    $wearOsVersion = 'Wear OS 2.0+';
                } elseif ($sdkLevel >= 23) {
                    // API 23-24 (Android 6.0-7.0) → Wear OS 1.0+
                    $wearOsVersion = 'Wear OS 1.0+';
                } else {
                    $wearOsVersion = 'Not compatible';
                }
            } else {
                $wearOsVersion = 'Wear OS 5.0+';
            }
        }

        \Log::info('APK parsing result', [
            'version' => $version,
            'min_sdk' => $minSdk,
            'target_sdk' => $targetSdk,
            'max_sdk' => $maxSdk,
            'wear_os_version' => $wearOsVersion,
            'package_name' => $packageName,
        ]);

        return response()->json([
            'success' => true,
            'version' => $version,
            'wear_os_version' => $wearOsVersion,
            'package_name' => $packageName,
            'min_sdk' => $minSdk,
            'max_sdk' => $maxSdk,
            'target_sdk' => $targetSdk,
        ]);
    }

    /**
     * Минимальная проверка WFF файла (Watch Face Format) — без разбора APK
     */
    public function parseWff(Request $request)
    {
        $request->validate([
            'upload_id' => 'required|integer|exists:uploads,id',
        ]);

        $upload = Upload::findOrFail($request->upload_id);

        if ($upload->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $originalName = strtolower($upload->original_name ?? '');
        $isWff = str_ends_with($originalName, '.wff')
            || str_ends_with($originalName, '.apk') // APK-контейнер без кода
            || $upload->mime === 'application/octet-stream'
            || $upload->mime === 'application/vnd.android.package-archive';
        if (! $isWff) {
            return response()->json([
                'error' => 'File is not a WFF package',
                'message' => 'Файл не является WFF пакетом',
            ], 400);
        }

        $filePath = Storage::disk('public')->path('uploads/'.$upload->filename);
        if (! file_exists($filePath)) {
            $filePath = Storage::disk('public')->path($upload->filename);
        }

        $version = null;
        $packageName = null;
        $hasDexPayload = false;
        $hasManifest = false;
        $minSdk = 34; // Wear OS 5/6 = Android 14+

        // Пытаемся извлечь метаданные из архива WFF (zip-подобный формат)
        try {
            $zip = new \ZipArchive;
            if ($zip->open($filePath) === true) {
                $candidates = ['metadata.json', 'manifest.json', 'watchface.json'];
                foreach ($candidates as $candidate) {
                    $content = $zip->getFromName($candidate, 262144);
                    if ($content) {
                        $json = json_decode($content, true);
                        if (is_array($json)) {
                            $version = $json['version'] ?? $json['watchfaceVersion'] ?? $version;
                            $packageName = $json['id'] ?? $json['package'] ?? $packageName;
                            $hasManifest = true;
                            break;
                        }
                    }
                }

                // Проверяем, что в архиве нет dex (код отсутствует)
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if (! $stat || ! isset($stat['name'])) {
                        continue;
                    }
                    $name = strtolower($stat['name']);
                    if (str_ends_with($name, 'classes.dex')) {
                        $hasDexPayload = true;
                        break;
                    }
                }
                $zip->close();
            }
        } catch (\Throwable $e) {
            \Log::warning('parseWff: failed to read archive', [
                'upload_id' => $upload->id,
                'error' => $e->getMessage(),
            ]);
        }

        if (! $packageName) {
            $pythonScript = base_path('parse_apk.py');
            if (file_exists($pythonScript)) {
                $output = $this->packageInfo($pythonScript, $filePath);
                if ($output) {
                    $parsedData = json_decode(trim($output), true);
                    if ($parsedData && isset($parsedData['success']) && $parsedData['success']) {
                        $packageName = $parsedData['package_name'] ?? $packageName;
                        $version = $parsedData['version'] ?? $version;
                        if (! empty($parsedData['min_sdk'])) {
                            $minSdk = max($minSdk, (int) $parsedData['min_sdk']);
                        }
                        $hasManifest = $hasManifest || ! empty($packageName);
                    }
                }
            }
        }

        if ($hasDexPayload) {
            return response()->json([
                'error' => 'File contains executable code (DEX). WFF must be code-less.',
                'message' => 'Файл содержит исполняемый код (DEX). WFF должен быть без кода.',
            ], 400);
        }

        if (! $packageName) {
            return response()->json([
                'error' => 'manifest_missing',
                'message' => 'Манифест отсутствует',
                'message' => 'В манифесте WFF должен быть указан id/package циферблата',
            ], 400);
        }

        // Значения по умолчанию для WFF (ориентируемся на Wear OS 6+)
        $version ??= '1.0.0';
        $wearOsVersion = 'Wear OS 6.0+';
        $minSdk = max($minSdk, 34);

        return response()->json([
            'success' => true,
            'version' => $version,
            'package_name' => $packageName,
            'wear_os_version' => $wearOsVersion,
            'min_sdk' => $minSdk,
            'target_sdk' => null,
            'max_sdk' => null,
            'has_manifest' => $hasManifest,
        ]);
    }

    private function packageInfo(string $script, string $path): ?string
    {
        try {
            $process = new Process(['python3', $script, $path]);
            $process->setTimeout(15)->run();

            return $process->isSuccessful() ? $process->getOutput() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Получить URL для файла с правильным протоколом
     */
    private function getFileUrl(string $filename): string
    {
        $request = request();

        // Проверяем заголовки прокси для определения реального хоста
        $host = $request->header('X-Forwarded-Host')
            ?: $request->header('Host')
            ?: $request->getHost();

        // Проверяем Origin или Referer для определения домена фронтенда
        $origin = $request->header('Origin') ?: $request->header('Referer');
        if ($origin) {
            $parsed = parse_url($origin);
            if (isset($parsed['host'])) {
                $host = $parsed['host'];
            }
        }

        // Определяем протокол
        $protocol = 'https';
        if ($request->header('X-Forwarded-Proto') === 'https' ||
            $request->isSecure() ||
            str_contains($host, 'watchapps.ru')) {
            $protocol = 'https';
        } elseif ($request->header('X-Forwarded-Proto') === 'http') {
            $protocol = 'http';
        }

        // Для production доменов всегда используем правильный домен
        if (str_contains($host, 'dev.watchapps.ru')) {
            $baseUrl = 'https://dev.watchapps.ru';
        } elseif (str_contains($host, 'watchapps.ru')) {
            $baseUrl = 'https://watchapps.ru';
        } else {
            // Для локальной разработки используем текущий хост
            $port = $request->getPort();
            $baseUrl = $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '');
        }

        return $baseUrl.'/storage/uploads/'.$filename;
    }

    /**
     * Своя стрелка из конструктора: contain в квадрат PNG с прозрачностью
     * (час/мин/сек — 450×450, «Другая» — 150×150), без WebP-оптимизации.
     */
    /**
     * Быстрая загрузка медиа для обзоров: без ресайза/WebP в HTTP.
     * Нормализация делается в ProcessShowcaseMediaJob после создания обзора.
     */
    private function storeShowcaseMedia(Request $request, $file)
    {
        $mime = (string) $file->getMimeType();
        $allowed = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'video/mp4',
            'video/webm',
            'video/quicktime',
        ];
        if (! in_array($mime, $allowed, true)) {
            return response()->json([
                'message' => 'Допустимы фото (JPEG, PNG, WebP) или видео (MP4, WebM, MOV)',
            ], 422);
        }

        $isVideo = str_starts_with($mime, 'video/');
        if ($isVideo && $file->getSize() > 20 * 1024 * 1024) {
            return response()->json([
                'message' => 'Видео не должно превышать 20 МБ',
            ], 422);
        }

        $baseName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $extension = $file->getClientOriginalExtension() ?: ($isVideo ? 'mp4' : 'jpg');
        $timestamp = time();
        $filename = $timestamp.'_'.$baseName.'.'.$extension;
        $file->storeAs('uploads', $filename, 'public');

        $upload = Upload::create([
            'filename' => $filename,
            'thumbnail_filename' => null,
            'small_thumbnail_filename' => null,
            'optimized_filename' => null,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $mime,
            'size' => $file->getSize(),
            'user_id' => $request->user()->id ?? null,
        ]);

        return response()->json([
            'id' => $upload->id,
            'filename' => $filename,
            'url' => $this->getFileUrl($filename),
            'thumbnail_url' => null,
        ]);
    }

    private function storeNormalizedHand(Request $request, $file, string $purpose)
    {
        if (! str_starts_with((string) $file->getMimeType(), 'image/')) {
            return response()->json([
                'message' => 'Для стрелки нужен файл изображения (PNG/JPG/WebP)',
                'errors' => ['file' => ['Для стрелки нужен файл изображения (PNG/JPG/WebP)']],
            ], 422);
        }

        $binary = @file_get_contents($file->getRealPath());
        if ($binary === false || $binary === '') {
            return response()->json([
                'message' => 'Не удалось прочитать файл стрелки',
                'errors' => ['file' => ['Не удалось прочитать файл стрелки']],
            ], 422);
        }

        $size = $purpose === 'hand_other'
            ? ConstructorHandNormalizer::SIZE_OTHER
            : ConstructorHandNormalizer::SIZE;
        $normalizer = new ConstructorHandNormalizer;
        $png = $normalizer->toTransparentSquarePng($binary, $size);
        if ($png === null) {
            return response()->json([
                'message' => 'Не удалось обработать стрелку: нужен JPG/PNG/WebP',
                'errors' => ['file' => ['Не удалось обработать стрелку']],
            ], 422);
        }

        $filename = 'ctor_hand_'.time().'_'.substr(sha1($file->getClientOriginalName().microtime(true)), 0, 10).'.png';
        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return response()->json([
                'message' => 'Не удалось сохранить файл',
                'errors' => ['file' => ['Не удалось сохранить файл']],
            ], 500);
        }
        if (@file_put_contents($dir.'/'.$filename, $png) === false) {
            return response()->json([
                'message' => 'Не удалось сохранить файл',
                'errors' => ['file' => ['Не удалось сохранить файл']],
            ], 500);
        }

        $upload = Upload::create([
            'filename' => $filename,
            'thumbnail_filename' => null,
            'small_thumbnail_filename' => null,
            'optimized_filename' => null,
            'original_name' => $file->getClientOriginalName(),
            'mime' => 'image/png',
            'size' => strlen($png),
            'user_id' => $request->user()->id ?? null,
        ]);

        $returnUrl = $this->getFileUrl($filename);

        return response()->json([
            'id' => $upload->id,
            'filename' => $filename,
            'url' => $returnUrl,
            'thumbnail_url' => null,
        ]);
    }

    /**
     * Своя иконка из конструктора: contain в 50×50 PNG с прозрачностью
     * (как каталог / ConstructorIconNormalizer), без WebP-оптимизации.
     */
    private function storeNormalizedIcon(Request $request, $file)
    {
        if (! str_starts_with((string) $file->getMimeType(), 'image/')) {
            return response()->json([
                'message' => 'Для иконки нужен файл изображения (PNG/JPG/WebP)',
                'errors' => ['file' => ['Для иконки нужен файл изображения (PNG/JPG/WebP)']],
            ], 422);
        }

        $binary = @file_get_contents($file->getRealPath());
        if ($binary === false || $binary === '') {
            return response()->json([
                'message' => 'Не удалось прочитать файл иконки',
                'errors' => ['file' => ['Не удалось прочитать файл иконки']],
            ], 422);
        }

        $png = (new ConstructorIconNormalizer)->toTransparentPng($binary);
        if ($png === null) {
            return response()->json([
                'message' => 'Не удалось обработать иконку: нужен JPG/PNG/WebP',
                'errors' => ['file' => ['Не удалось обработать иконку']],
            ], 422);
        }

        $filename = 'ctor_icon_'.time().'_'.substr(sha1($file->getClientOriginalName().microtime(true)), 0, 10).'.png';
        $dir = storage_path('app/public/uploads');
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            return response()->json([
                'message' => 'Не удалось сохранить файл',
                'errors' => ['file' => ['Не удалось сохранить файл']],
            ], 500);
        }
        if (@file_put_contents($dir.'/'.$filename, $png) === false) {
            return response()->json([
                'message' => 'Не удалось сохранить файл',
                'errors' => ['file' => ['Не удалось сохранить файл']],
            ], 500);
        }

        $upload = Upload::create([
            'filename' => $filename,
            'thumbnail_filename' => null,
            'small_thumbnail_filename' => null,
            'optimized_filename' => null,
            'original_name' => $file->getClientOriginalName(),
            'mime' => 'image/png',
            'size' => strlen($png),
            'user_id' => $request->user()->id ?? null,
        ]);

        $returnUrl = $this->getFileUrl($filename);

        return response()->json([
            'id' => $upload->id,
            'filename' => $filename,
            'url' => $returnUrl,
            'thumbnail_url' => null,
        ]);
    }

    /**
     * Извлечь иконку (preview) и скриншот AOD из загруженного WFF/APK.
     */
    public function extractWatchfaceAssets(Request $request)
    {
        $request->validate([
            'upload_id' => 'required|integer|exists:uploads,id',
            'extract_icon' => 'sometimes|boolean',
            'extract_aod' => 'sometimes|boolean',
        ]);

        $upload = Upload::findOrFail($request->upload_id);

        if ($upload->user_id !== $request->user()->id) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $filePath = Storage::disk('public')->path('uploads/'.$upload->filename);
        if (! file_exists($filePath)) {
            $filePath = Storage::disk('public')->path($upload->filename);
        }

        if (! file_exists($filePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Файл пакета не найден',
            ], 404);
        }

        $wantIcon = $request->boolean('extract_icon', true);
        $wantAod = $request->boolean('extract_aod', true);

        $extractor = new \App\Services\WatchfacePackageAssetExtractor;
        $assets = $extractor->extractAndStore(
            $filePath,
            (int) $request->user()->id,
            fn (string $filename) => $this->getFileUrl($filename),
            $wantIcon,
            $wantAod
        );

        return response()->json([
            'success' => true,
            'icon' => $assets['icon'],
            'aod' => $assets['aod'],
        ]);
    }
}
