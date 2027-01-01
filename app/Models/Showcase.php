<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Showcase extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'user_id',
        'watchface_id',
        'upload_id',
        'caption',
        'status',
        'rejection_reason',
        'moderated_by',
        'moderated_at',
        'likes_count',
        'comments_count',
        'views_count',
    ];

    protected $casts = [
        'moderated_at' => 'datetime',
        'likes_count' => 'integer',
        'comments_count' => 'integer',
        'views_count' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function watchface(): BelongsTo
    {
        return $this->belongsTo(Watchface::class);
    }

    public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }

    public function likes(): HasMany
    {
        return $this->hasMany(ShowcaseLike::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(ShowcaseComment::class);
    }

    public function scopeApproved($query)
    {
        return $query->where('status', self::STATUS_APPROVED);
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function isApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isVideo(): bool
    {
        $mime = (string) ($this->upload?->mime ?? '');

        return str_starts_with($mime, 'video/');
    }

    public function isImage(): bool
    {
        $mime = (string) ($this->upload?->mime ?? '');

        return str_starts_with($mime, 'image/');
    }

    public function mediaUrl(): ?string
    {
        $upload = $this->upload;
        if (! $upload) {
            return null;
        }

        $filename = $upload->optimized_filename ?: $upload->filename;
        if (! $filename) {
            return null;
        }

        return $this->publicUploadUrl($filename);
    }

    public function thumbnailUrl(): ?string
    {
        $upload = $this->upload;
        if (! $upload) {
            return null;
        }

        if ($upload->thumbnail_filename) {
            return $this->publicUploadUrl($upload->thumbnail_filename);
        }

        if ($this->isImage()) {
            return $this->mediaUrl();
        }

        return null;
    }

    /**
     * Публичный URL JPEG/PNG для Open Graph (Telegram не показывает WebP).
     */
    public function ogImageUrl(): ?string
    {
        $path = $this->ogImageLocalPath();
        if (! $path) {
            return null;
        }

        $filename = basename($path);

        return $this->publicUploadUrl($filename);
    }

    /**
     * URL картинки для Open Graph, доступный Telegram media-fetchers.
     * Прямые URL watchapps.ru/storage/… Telegram часто не скачивает (failed to get HTTP URL content).
     * Важно: в URL не должно быть сырых «&» — htmlspecialchars превратит их в &amp;,
     * а парсер Telegram иногда не декодирует сущности и превью ломается.
     */
    public function ogImageUrlForTelegram(): ?string
    {
        $direct = $this->ogImageUrl();
        if (! $direct) {
            return null;
        }

        $proxy = rtrim((string) (config('services.telegram.og_image_proxy') ?: 'https://wsrv.nl'), '/');

        // Только ?url=… без дополнительных &w=&h= — иначе в HTML появляется &amp;
        return $proxy.'/?url='.rawurlencode($direct);
    }

    /**
     * Локальный путь к JPEG/PNG для OG / соцпревью.
     */
    public function ogImageLocalPath(): ?string
    {
        $upload = $this->upload;
        if (! $upload) {
            return null;
        }

        $optimizer = app(\App\Services\ShowcaseMediaOptimizeService::class);
        $candidates = array_values(array_filter([
            $upload->thumbnail_filename,
            $this->isImage() ? ($upload->optimized_filename ?: $upload->filename) : null,
        ]));

        foreach ($candidates as $filename) {
            $path = $optimizer->ensureOgJpegPath($filename);
            if ($path) {
                return $path;
            }
        }

        return null;
    }

    public function localMediaPath(): ?string
    {
        $upload = $this->upload;
        if (! $upload || ! $upload->filename) {
            return null;
        }

        $path = Storage::disk('public')->path('uploads/'.$upload->filename);

        return is_file($path) ? $path : null;
    }

    private function publicUploadUrl(string $filename): string
    {
        $base = rtrim((string) (config('app.frontend_url') ?? config('app.url') ?? 'https://watchapps.ru'), '/');

        return $base.'/storage/uploads/'.$filename;
    }
}
