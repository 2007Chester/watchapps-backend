<?php

namespace App\Services;

use App\Models\AppSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VkService
{
    private string $accessToken;

    private int $groupId;

    private string $apiVersion = '5.199'; // Актуальная версия API

    private string $apiUrl = 'https://api.vk.ru/method'; // Используем api.vk.ru согласно документации

    public function __construct()
    {
        $this->accessToken = config('services.vk.access_token', '');
        $this->groupId = (int) config('services.vk.group_id', 0);
    }

    // Wall photos lose motion. Upload the GIF as a document before the single wall.post.
    public function uploadAnimation(string $gif): ?string
    {
        if (! $this->accessToken || ! $this->groupId || ! is_file($gif)) {
            return null;
        }
        try {
            $auth = ['access_token' => $this->accessToken, 'v' => $this->apiVersion];
            $url = Http::asForm()->timeout(12)->post($this->apiUrl.'/docs.getWallUploadServer',
                $auth + ['group_id' => $this->groupId])->json('response.upload_url');
            if (! is_string($url) || ! str_starts_with($url, 'https://')) {
                return null;
            }
            $file = Http::timeout(30)->attach('file', file_get_contents($gif), 'watchface.gif')
                ->post($url)->json('file');
            if (! is_string($file) || $file === '') {
                return null;
            }
            $doc = Http::asForm()->timeout(15)->post($this->apiUrl.'/docs.save',
                $auth + ['file' => $file, 'title' => 'Watch Apps'])->json('response.doc');
            if (isset($doc['owner_id'], $doc['id'])) {
                return 'doc'.(int) $doc['owner_id'].'_'.(int) $doc['id'];
            }
        } catch (\Throwable $e) {
            Log::warning('VK animation upload failed', ['exception' => $e::class]);
        }

        return null;
    }

    /**
     * Публикация поста на стену сообщества
     *
     * @param  string  $message  Текст поста
     * @param  array  $attachments  Массив вложений (фото, ссылки и т.д.)
     * @param  bool  $fromGroup  Публиковать от имени группы (true) или от имени администратора (false)
     */
    public function postToWall(string $message, array $attachments = [], bool $fromGroup = true): ?array
    {
        if (empty($this->accessToken) || $this->groupId === 0) {
            Log::error('VK: Access token or group ID not configured');

            return null;
        }

        try {
            $response = Http::asForm()->post("{$this->apiUrl}/wall.post", [
                'owner_id' => -$this->groupId, // Отрицательное значение для группы
                'message' => $message,
                'attachments' => implode(',', $attachments),
                'from_group' => $fromGroup ? 1 : 0,
                'access_token' => $this->accessToken,
                'v' => $this->apiVersion,
            ]);

            $data = $response->json();

            if (isset($data['error'])) {
                Log::error('VK API Error', [
                    'error_code' => $data['error']['error_code'] ?? null,
                    'error_msg' => $data['error']['error_msg'] ?? null,
                ]);

                return null;
            }

            if (isset($data['response']['post_id'])) {
                Log::info('VK: Post published successfully', [
                    'post_id' => $data['response']['post_id'],
                ]);

                return $data['response'];
            }

            return null;
        } catch (\Exception $e) {
            Log::error('VK: Exception while posting', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Загрузка фото для поста
     *
     * @param  string  $imagePath  Путь к изображению
     * @return string|null Возвращает attachment строку (photo{owner_id}_{photo_id})
     */
    public function uploadPhoto(string $imagePath): ?string
    {
        if (empty($this->accessToken) || $this->groupId === 0) {
            Log::error('VK: Access token or group ID not configured');

            return null;
        }

        try {
            // Для групп используем photos.getWallUploadServer
            // ВАЖНО: Метод требует токен пользователя (не группы) с правом photos
            // Если токен группы не работает, пробуем альтернативный метод
            $uploadServerResponse = Http::asForm()->post("{$this->apiUrl}/photos.getWallUploadServer", [
                'group_id' => $this->groupId, // ID сообщества без знака минус
                'access_token' => $this->accessToken,
                'v' => $this->apiVersion,
            ]);

            $uploadServerData = $uploadServerResponse->json();

            if (isset($uploadServerData['error'])) {
                // Если метод недоступен для группы, пробуем альтернативный способ
                if ($uploadServerData['error']['error_code'] == 27) {
                    Log::warning('VK: photos.getWallUploadServer unavailable, trying alternative method');

                    return $this->uploadPhotoAlternative($imagePath);
                }

                Log::error('VK: Error getting upload server', [
                    'error' => $uploadServerData['error'],
                ]);

                return null;
            }

            $uploadUrl = $uploadServerData['response']['upload_url'] ?? null;
            if (! $uploadUrl) {
                return null;
            }

            // 2. Загружаем фото через cURL с CURLFile (правильный способ для multipart/form-data)
            if (! file_exists($imagePath)) {
                Log::error('VK: Image file not found', ['path' => $imagePath]);

                return null;
            }

            $ch = curl_init($uploadUrl);
            $cfile = new \CURLFile($imagePath, mime_content_type($imagePath) ?: 'image/jpeg', basename($imagePath));
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POSTFIELDS => ['photo' => $cfile],
                CURLOPT_TIMEOUT => 60,
            ]);

            $uploadResponse = curl_exec($ch);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                Log::error('VK: CURL error during upload', ['error' => $curlError]);

                return null;
            }

            $uploadData = json_decode($uploadResponse, true);
            if (! $uploadData) {
                Log::error('VK: Bad JSON response from upload server', ['response' => $uploadResponse]);

                return null;
            }

            if (! isset($uploadData['server']) || ! isset($uploadData['photo']) || ! isset($uploadData['hash'])) {
                Log::error('VK: Error uploading photo', ['response' => $uploadData]);

                return null;
            }

            // 3. Сохраняем фото через photos.saveWallPhoto
            // Метод возвращает массив объектов фотографий в response
            $saveResponse = Http::asForm()->post("{$this->apiUrl}/photos.saveWallPhoto", [
                'group_id' => $this->groupId, // ID сообщества без знака минус
                'photo' => $uploadData['photo'], // Обязательный: строка из ответа upload сервера
                'server' => $uploadData['server'], // Обязательный: ID сервера из ответа upload сервера
                'hash' => $uploadData['hash'], // Обязательный: хеш из ответа upload сервера
                'access_token' => $this->accessToken,
                'v' => $this->apiVersion,
            ]);

            $saveData = $saveResponse->json();

            if (isset($saveData['error'])) {
                Log::error('VK: Error saving photo', [
                    'error' => $saveData['error'],
                    'error_code' => $saveData['error']['error_code'] ?? null,
                ]);

                // Коды ошибок из документации:
                // 22 - Upload error
                // 114 - Invalid album id
                // 118 - Invalid server
                // 121 - Invalid hash
                return null;
            }

            // photos.saveWallPhoto возвращает массив объектов фотографий в response
            // Берем первую фотографию из массива
            if (isset($saveData['response']) && is_array($saveData['response']) && count($saveData['response']) > 0) {
                $photo = $saveData['response'][0];

                // Проверяем наличие обязательных полей
                if (! isset($photo['owner_id']) || ! isset($photo['id'])) {
                    Log::error('VK: Invalid photo response structure', ['photo' => $photo]);

                    return null;
                }

                // attachment формат: photo{owner_id}_{id}
                $attachment = "photo{$photo['owner_id']}_{$photo['id']}";

                Log::info('VK: Photo uploaded successfully', [
                    'attachment' => $attachment,
                    'owner_id' => $photo['owner_id'],
                    'photo_id' => $photo['id'],
                    'album_id' => $photo['album_id'] ?? null,
                ]);

                return $attachment;
            }

            Log::error('VK: Empty response from saveWallPhoto', ['response' => $saveData]);

            return null;
        } catch (\Exception $e) {
            Log::error('VK: Exception while uploading photo', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Альтернативный способ загрузки фото через публичный URL
     * Для групп ВК нужно использовать photos.saveWallPhoto с URL изображения
     */
    private function uploadPhotoAlternative(string $imagePath): ?string
    {
        try {
            // Получаем публичный URL изображения
            $publicUrl = $this->getPublicImageUrl($imagePath);
            if (! $publicUrl) {
                Log::error('VK: Cannot get public URL for image', ['path' => $imagePath]);

                return null;
            }

            // Для групп используем photos.saveWallPhoto с URL
            // Сначала нужно загрузить фото через photos.getUploadServer
            $uploadServerResponse = Http::asForm()->post("{$this->apiUrl}/photos.getUploadServer", [
                'album_id' => 0,
                'group_id' => $this->groupId,
                'access_token' => $this->accessToken,
                'v' => $this->apiVersion,
            ]);

            $uploadServerData = $uploadServerResponse->json();

            if (isset($uploadServerData['error'])) {
                // Если и это не работает, пробуем загрузить через URL напрямую
                Log::warning('VK: photos.getUploadServer failed, trying direct URL upload', [
                    'error' => $uploadServerData['error'],
                ]);

                return $this->uploadPhotoByUrl($publicUrl);
            }

            $uploadUrl = $uploadServerData['response']['upload_url'] ?? null;
            if (! $uploadUrl) {
                return $this->uploadPhotoByUrl($publicUrl);
            }

            // Загружаем фото
            $uploadResponse = Http::attach('photo', file_get_contents($imagePath), basename($imagePath))
                ->post($uploadUrl);

            $uploadData = $uploadResponse->json();

            if (! isset($uploadData['server']) || ! isset($uploadData['photo']) || ! isset($uploadData['hash'])) {
                Log::error('VK: Error uploading photo (alternative)', ['response' => $uploadData]);

                return $this->uploadPhotoByUrl($publicUrl);
            }

            // Сохраняем фото на стене группы
            $saveResponse = Http::asForm()->post("{$this->apiUrl}/photos.saveWallPhoto", [
                'group_id' => $this->groupId,
                'photo' => $uploadData['photo'],
                'server' => $uploadData['server'],
                'hash' => $uploadData['hash'],
                'access_token' => $this->accessToken,
                'v' => $this->apiVersion,
            ]);

            $saveData = $saveResponse->json();

            if (isset($saveData['error'])) {
                Log::error('VK: Error saving photo (alternative)', ['error' => $saveData['error']]);

                return $this->uploadPhotoByUrl($publicUrl);
            }

            if (isset($saveData['response'][0])) {
                $photo = $saveData['response'][0];

                return "photo{$photo['owner_id']}_{$photo['id']}";
            }

            return null;
        } catch (\Exception $e) {
            Log::error('VK: Exception in alternative upload', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Загрузка фото по публичному URL
     */
    private function uploadPhotoByUrl(string $imageUrl): ?string
    {
        try {
            // Пробуем использовать photos.saveWallPhoto с URL напрямую
            // Но для этого нужно сначала загрузить фото через photos.getUploadServer
            // Или использовать метод photos.save с URL

            // ВК API не поддерживает прямую загрузку по URL для групп
            // Нужно скачать файл и загрузить его
            $imageContent = file_get_contents($imageUrl);
            if (! $imageContent) {
                Log::error('VK: Cannot download image from URL', ['url' => $imageUrl]);

                return null;
            }

            // Сохраняем во временный файл
            $tempFile = tempnam(sys_get_temp_dir(), 'vk_upload_');
            file_put_contents($tempFile, $imageContent);

            // Пробуем загрузить через photos.getUploadServer
            $uploadServerResponse = Http::asForm()->post("{$this->apiUrl}/photos.getUploadServer", [
                'album_id' => 0,
                'group_id' => $this->groupId,
                'access_token' => $this->accessToken,
                'v' => $this->apiVersion,
            ]);

            $uploadServerData = $uploadServerResponse->json();

            if (isset($uploadServerData['error'])) {
                unlink($tempFile);
                Log::error('VK: Cannot get upload server for URL upload', [
                    'error' => $uploadServerData['error'],
                ]);

                return null;
            }

            $uploadUrl = $uploadServerData['response']['upload_url'] ?? null;
            if (! $uploadUrl) {
                unlink($tempFile);

                return null;
            }

            // Загружаем фото
            $uploadResponse = Http::attach('photo', $imageContent, basename($imageUrl))
                ->post($uploadUrl);

            unlink($tempFile);

            $uploadData = $uploadResponse->json();

            if (! isset($uploadData['server']) || ! isset($uploadData['photo']) || ! isset($uploadData['hash'])) {
                Log::error('VK: Error uploading photo by URL', ['response' => $uploadData]);

                return null;
            }

            // Сохраняем фото
            $saveResponse = Http::asForm()->post("{$this->apiUrl}/photos.saveWallPhoto", [
                'group_id' => $this->groupId,
                'photo' => $uploadData['photo'],
                'server' => $uploadData['server'],
                'hash' => $uploadData['hash'],
                'access_token' => $this->accessToken,
                'v' => $this->apiVersion,
            ]);

            $saveData = $saveResponse->json();

            if (isset($saveData['error'])) {
                Log::error('VK: Error saving photo by URL', ['error' => $saveData['error']]);

                return null;
            }

            if (isset($saveData['response'][0])) {
                $photo = $saveData['response'][0];

                return "photo{$photo['owner_id']}_{$photo['id']}";
            }

            return null;
        } catch (\Exception $e) {
            Log::error('VK: Exception in URL upload', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Получение публичного URL для изображения
     */
    private function getPublicImageUrl(string $imagePath): ?string
    {
        // Получаем базовый URL из конфигурации
        $baseUrl = config('app.url') ?? 'https://watchapps.ru';
        $baseUrl = rtrim($baseUrl, '/');

        // Нормализуем путь (убираем двойные слеши и т.д.)
        $imagePath = str_replace('\\', '/', $imagePath);

        // Если путь абсолютный и содержит storage/app/public
        if (str_contains($imagePath, storage_path('app/public'))) {
            $relativePath = str_replace(storage_path('app/public'), '', $imagePath);
            $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');

            // Если путь начинается с uploads/, используем его
            if (str_starts_with($relativePath, 'uploads/')) {
                return $baseUrl.'/storage/'.$relativePath;
            }

            // Если путь содержит только имя файла, добавляем uploads/
            if (! str_contains($relativePath, '/')) {
                return $baseUrl.'/storage/uploads/'.$relativePath;
            }

            return $baseUrl.'/storage/'.$relativePath;
        }

        // Если путь относительный и содержит storage/app/public/uploads
        if (str_contains($imagePath, 'storage/app/public/uploads')) {
            // Извлекаем только имя файла
            $filename = basename($imagePath);

            return $baseUrl.'/storage/uploads/'.$filename;
        }

        // Если путь относительный и содержит storage/app/public
        if (str_contains($imagePath, 'storage/app/public')) {
            $relativePath = str_replace('storage/app/public/', '', $imagePath);
            $relativePath = ltrim($relativePath, '/');

            // Если путь начинается с uploads/, используем его
            if (str_starts_with($relativePath, 'uploads/')) {
                return $baseUrl.'/storage/'.$relativePath;
            }

            return $baseUrl.'/storage/uploads/'.basename($relativePath);
        }

        // Если путь уже содержит storage/public, используем его напрямую
        if (str_contains($imagePath, 'storage/public')) {
            $relativePath = str_replace(public_path('storage'), '', $imagePath);
            $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');

            return $baseUrl.'/storage/'.$relativePath;
        }

        // Если путь содержит только имя файла
        return $baseUrl.'/storage/uploads/'.basename($imagePath);
    }

    /**
     * Публикация поста с фото
     *
     * @param  string  $message  Текст поста
     * @param  string|null  $imagePath  Путь к изображению
     * @param  bool  $fromGroup  Публиковать от имени группы
     */
    public function postWithPhoto(string $message, ?string $imagePath = null, bool $fromGroup = true): ?array
    {
        $attachments = [];

        if ($imagePath && file_exists($imagePath)) {
            $photoAttachment = $this->uploadPhoto($imagePath);
            if ($photoAttachment) {
                $attachments[] = $photoAttachment;
            }
        }

        return $this->postToWall($message, $attachments, $fromGroup);
    }

    /**
     * Проверка доступности API (настроены токен и группа и бот включён в админке).
     */
    public function isAvailable(): bool
    {
        $enabled = AppSetting::getValue('vk_bot_enabled', 'true');
        if ($enabled === 'false' || $enabled === '0') {
            return false;
        }

        return ! empty($this->accessToken) && $this->groupId !== 0;
    }

    /**
     * Проверка, что VK API настроен (токен и группа), без учёта включения бота.
     */
    public function isConfigured(): bool
    {
        return ! empty($this->accessToken) && $this->groupId !== 0;
    }
}
