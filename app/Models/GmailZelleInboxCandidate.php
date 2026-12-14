<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class GmailZelleInboxCandidate extends Model
{
    public const STATUS_UNREVIEWED = 'unreviewed';
    public const STATUS_REVIEWING = 'reviewing';
    public const STATUS_MATCHED = 'matched';
    public const STATUS_DISMISSED = 'dismissed';

    protected $fillable = [
        'gmail_message_id',
        'gmail_thread_id',
        'message_date',
        'sender',
        'subject',
        'snippet',
        'review_status',
        'review_note',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['message_date' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
