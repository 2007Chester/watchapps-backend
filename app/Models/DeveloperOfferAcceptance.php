<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeveloperOfferAcceptance extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'developer_offer_document_id',
        'accepted_at',
        'accepted_ip',
        'accepted_user_agent',
    ];

    protected $casts = [
        'accepted_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function document()
    {
        return $this->belongsTo(DeveloperOfferDocument::class, 'developer_offer_document_id');
    }
}
