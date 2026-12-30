<?php

namespace TriggerEngage\Server\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BroadcastRecipient extends Model
{
    protected $guarded = [];

    /** Held back under an A/B test group until a winner is sent to them. */
    public const STATUS_HELD = 'held';

    /** Left out on purpose, to compare with the people who got it. Never sent to. */
    public const STATUS_HOLDOUT = 'holdout';

    protected $casts = ['sent_at' => 'datetime', 'send_after' => 'datetime', 'winner_send' => 'boolean', 'traits' => 'array'];

    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(Broadcast::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
