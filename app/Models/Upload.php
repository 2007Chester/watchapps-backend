<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Upload extends Model
{
    use HasFactory;

    protected $fillable = [
        'filename',
        'thumbnail_filename',
        'small_thumbnail_filename',
        'optimized_filename',
        'original_name',
        'mime',
        'size',
        'user_id',
    ];
}

