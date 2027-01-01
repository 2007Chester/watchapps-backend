<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConstructorWork extends Model
{
    protected $fillable = [
        'user_id',
        'name',
        'design',
        'preview_url',
        'compiled_upload_id',
        'watchface_id',
    ];

    protected $casts = [
        'design' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function compiledUpload(): BelongsTo
    {
        return $this->belongsTo(Upload::class, 'compiled_upload_id');
    }

    public function watchface(): BelongsTo
    {
        return $this->belongsTo(Watchface::class);
    }
}
