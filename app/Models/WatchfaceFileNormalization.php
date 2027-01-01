<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WatchfaceFileNormalization extends Model
{
    protected $fillable = [
        'watchface_file_id',
        'client_package',
        'normalized_upload_id',
        'normalized_from_upload_id',
        'normalized_package',
        'file_hash_sha256',
        'validation_status',
        'validation_token',
        'validation_errors',
        'validation_warnings',
        'validation_report',
        'validated_at',
        'validator_version',
    ];

    protected $casts = [
        'validation_errors' => 'array',
        'validation_warnings' => 'array',
        'validated_at' => 'datetime',
    ];

    public function watchfaceFile()
    {
        return $this->belongsTo(WatchfaceFile::class);
    }

    public function normalizedUpload()
    {
        return $this->belongsTo(Upload::class, 'normalized_upload_id');
    }

    public function normalizedFromUpload()
    {
        return $this->belongsTo(Upload::class, 'normalized_from_upload_id');
    }
}
