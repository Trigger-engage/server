<?php

namespace TriggerEngage\Server\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a broadcast under an A/B test. Version A is the broadcast's
 * own content; B–D hold only what they change.
 */
class BroadcastVariant extends Model
{
    public const KEYS = ['A', 'B', 'C', 'D'];

    protected $guarded = [];

    protected $casts = ['weight' => 'integer'];

    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(Broadcast::class);
    }
}
