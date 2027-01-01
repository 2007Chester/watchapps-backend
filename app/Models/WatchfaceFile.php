<?php

namespace App\Models;

use App\Helpers\WffValidationErrorTranslator;
use Illuminate\Database\Eloquent\Model;

class WatchfaceFile extends Model
{
    protected $fillable = [
        'watchface_id',
        'upload_id',
        'normalized_upload_id',
        'normalized_from_upload_id',
        'normalized_package',
        'type',
        'locale',
        'sort_order',
        'version',
        'version_code',
        'min_sdk',
        'target_sdk',
        'max_sdk',
        'wear_os_version',
        'validation_status',
        'validation_token',
        'validation_errors',
        'validation_warnings',
        'validation_report',
        'validated_at',
        'validator_version',
    ];

    protected $appends = ['url', 'thumbnail_url', 'normalized_url', 'validation_errors_display'];

    protected $casts = [
        'validation_errors' => 'array',
        'validation_warnings' => 'array',
        'validation_report' => 'array',
        'validated_at' => 'datetime',
    ];

    public function upload()
    {
        return $this->belongsTo(Upload::class);
    }

    public function watchface()
    {
        return $this->belongsTo(Watchface::class);
    }

    public function normalizedUpload()
    {
        return $this->belongsTo(Upload::class, 'normalized_upload_id');
    }

    public function normalizations()
    {
        return $this->hasMany(WatchfaceFileNormalization::class);
    }

    public function normalizationFor(?string $clientPackage)
    {
        if (! $clientPackage) {
            return null;
        }

        return $this->normalizations()
            ->where('client_package', $clientPackage)
            ->first();
    }

    /**
     * Получить базовый URL для файлов
     */
    private function getBaseUrl()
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
            return 'https://dev.watchapps.ru';
        } elseif (str_contains($host, 'watchapps.ru') && ! str_contains($host, 'dev.')) {
            return 'https://watchapps.ru';
        } else {
            // Для локальной разработки используем текущий хост
            $port = $request->getPort();

            return $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '');
        }
    }

    /**
     * Получить URL файла (использует оптимизированную версию для изображений)
     */
    public function getUrlAttribute()
    {
        if (! $this->upload) {
            return null;
        }

        return $this->buildUrlForUpload($this->upload, $this->type);
    }

    public function getNormalizedUrlAttribute()
    {
        if (! $this->normalizedUpload) {
            return null;
        }

        return $this->buildUrlForUpload($this->normalizedUpload, $this->type, false);
    }

    /**
     * Переведённые ошибки валидации для отображения пользователю
     */
    public function getValidationErrorsDisplayAttribute(): ?array
    {
        $errors = $this->validation_errors;
        if (! is_array($errors) || empty($errors)) {
            return null;
        }

        return WffValidationErrorTranslator::translate($errors);
    }

    public function buildUrlForUploadPublic(Upload $upload, ?string $type, bool $useOptimized = true): string
    {
        return $this->buildUrlForUpload($upload, $type, $useOptimized);
    }

    /**
     * Получить URL thumbnail (только для изображений)
     */
    public function getThumbnailUrlAttribute()
    {
        if (! $this->upload) {
            return null;
        }

        // Thumbnail только для изображений
        $isImage = in_array($this->type, ['icon', 'banner', 'screenshot', 'watch_screenshot', 'aod_screenshot', 'push_notification']);
        if (! $isImage) {
            return null;
        }

        $baseUrl = $this->getBaseUrl();

        // Для иконок отдаем маленький квадратный thumbnail, если есть
        if ($this->type === 'icon' && $this->upload->small_thumbnail_filename) {
            return $baseUrl.'/storage/uploads/'.$this->upload->small_thumbnail_filename;
        }

        if ($this->upload->thumbnail_filename) {
            return $baseUrl.'/storage/uploads/'.$this->upload->thumbnail_filename;
        }

        return null;
    }

    private function buildUrlForUpload(Upload $upload, ?string $type, bool $useOptimized = true): string
    {
        $baseUrl = $this->getBaseUrl();
        $isImage = in_array($type, ['icon', 'banner', 'screenshot', 'watch_screenshot', 'aod_screenshot', 'push_notification'], true);

        if ($useOptimized && $isImage && $upload->optimized_filename) {
            return $baseUrl.'/storage/uploads/'.$upload->optimized_filename;
        }

        return $baseUrl.'/storage/uploads/'.$upload->filename;
    }
}
