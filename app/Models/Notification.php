<?php

namespace App\Models;

use App\Traits\BelongsToAgency;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Notification extends Model
{
    use HasFactory, BelongsToAgency;

    protected $fillable = [
        'agency_id',
        'user_id',
        'type',
        'title',
        'body',
        'url',
        'data',
        'read_at',
        'important_at',
        'archived_at',
    ];

    protected $casts = [
        'data'    => 'array',
        'read_at' => 'datetime',
        'important_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeUnread($q)
    {
        return $q->whereNull('read_at');
    }

    /** Boîte de réception : tout ce qui n'est pas archivé. */
    public function scopeReception($q)
    {
        return $q->whereNull('archived_at');
    }

    public function scopeForUser($q, $userId)
    {
        return $q->where('user_id', $userId);
    }
}
