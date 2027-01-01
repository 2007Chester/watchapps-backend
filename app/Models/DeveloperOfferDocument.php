<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeveloperOfferDocument extends Model
{
    protected $fillable = [
        'upload_id',
        'version',
        'is_active',
        'uploaded_by_admin_id',
        'published_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'published_at' => 'datetime',
    ];

    public function upload()
    {
        return $this->belongsTo(Upload::class, 'upload_id');
    }

    public function uploadedByAdmin()
    {
        return $this->belongsTo(User::class, 'uploaded_by_admin_id');
    }
}
