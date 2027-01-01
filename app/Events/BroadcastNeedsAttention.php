<?php

namespace TriggerEngage\Server\Events;

use Illuminate\Foundation\Events\Dispatchable;
use TriggerEngage\Server\Models\Broadcast;

/**
 * A broadcast stopped, or is waiting, until a person looks at it. Embedded
 * hosts can listen for it to tell their team.
 */
class BroadcastNeedsAttention
{
    use Dispatchable;

    /**
     * @param  string  $reason  bounces | complaints | no_clicks | worse_than_nothing (it paused itself), no_clear_winner (an A/B test nobody won), or not_sent (it was scheduled and couldn't go out; the broadcast's schedule_error says why)
     */
    public function __construct(public Broadcast $broadcast, public string $reason) {}
}
