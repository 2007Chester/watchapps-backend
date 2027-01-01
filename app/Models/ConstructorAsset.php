<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConstructorAsset extends Model
{
    public const TYPE_BACKGROUND = 'background';

    public const TYPE_INDICES = 'indices';

    public const TYPE_ICON = 'icon';

    public const TYPE_HAND = 'hand';

    public const TYPE_FONT = 'font';

    public const TYPES = [
        self::TYPE_BACKGROUND,
        self::TYPE_INDICES,
        self::TYPE_ICON,
        self::TYPE_HAND,
        self::TYPE_FONT,
    ];

    public const HAND_SUBTYPES = ['hour', 'minute', 'second', 'set', 'other'];

    /** Ключи meta для набора стрелок (часовая / минутная / секундная). */
    public const HAND_SET_META_HOUR = 'hour_url';

    public const HAND_SET_META_MINUTE = 'minute_url';

    public const HAND_SET_META_SECOND = 'second_url';

    protected $fillable = [
        'type',
        'subtype',
        'name',
        'slug',
        'file_url',
        'preview_url',
        'upload_id',
        'meta',
        'sort_order',
        'is_active',
        'requires_vip',
    ];

    protected $casts = [
        'meta' => 'array',
        'is_active' => 'boolean',
        'requires_vip' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function upload(): BelongsTo
    {
        return $this->belongsTo(Upload::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toCatalogArray(): array
    {
        $meta = $this->meta ?? [];
        if (is_array($meta) && isset($meta['weights']) && is_array($meta['weights'])) {
            $weights = [];
            foreach ($meta['weights'] as $key => $weightUrl) {
                $weights[$key] = is_string($weightUrl) ? self::absolutePublicUrl($weightUrl) : $weightUrl;
            }
            $meta['weights'] = $weights;
        }
        if (is_array($meta)) {
            foreach ([
                self::HAND_SET_META_HOUR,
                self::HAND_SET_META_MINUTE,
                self::HAND_SET_META_SECOND,
            ] as $handKey) {
                if (isset($meta[$handKey]) && is_string($meta[$handKey]) && $meta[$handKey] !== '') {
                    $meta[$handKey] = self::absolutePublicUrl($meta[$handKey]);
                }
            }
        }

        return [
            'id' => $this->id,
            'type' => $this->type,
            'subtype' => $this->subtype,
            'name' => $this->name,
            'slug' => $this->slug,
            'file_url' => self::absolutePublicUrl((string) $this->file_url),
            'preview_url' => $this->preview_url !== null && $this->preview_url !== ''
                ? self::absolutePublicUrl((string) $this->preview_url)
                : null,
            'meta' => $meta === [] ? new \stdClass : $meta,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
            'requires_vip' => (bool) $this->requires_vip,
        ];
    }

    /**
     * Относительный /storage/... → абсолютный URL (для Android Coil / компилятора).
     */
    public static function absolutePublicUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return $url;
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }
        if (str_starts_with($url, '/')) {
            return rtrim((string) config('app.url'), '/').$url;
        }
        if (str_starts_with($url, 'storage/')) {
            return rtrim((string) config('app.url'), '/').'/'.$url;
        }

        return $url;
    }
}
