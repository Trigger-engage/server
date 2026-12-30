<?php

namespace TriggerEngage\Server\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One click on one link in one message. Never updated, so it has no updated_at. */
class MessageClick extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'automatic' => 'boolean',
        'clicked_at' => 'datetime',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
