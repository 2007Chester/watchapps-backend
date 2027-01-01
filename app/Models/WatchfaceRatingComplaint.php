<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WatchfaceRatingComplaint extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'rating_id',
        'watchface_id',
        'developer_id',
        'reason',
        'review_rating',
        'review_comment',
        'review_user_name',
        'status',
        'admin_id',
        'admin_comment',
        'resolved_at',
    ];

    protected $casts = [
        'review_rating' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function rating()
    {
        return $this->belongsTo(WatchfaceRating::class, 'rating_id');
    }

    public function watchface()
    {
        return $this->belongsTo(Watchface::class);
    }

    public function developer()
    {
        return $this->belongsTo(User::class, 'developer_id');
    }

    public function admin()
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
