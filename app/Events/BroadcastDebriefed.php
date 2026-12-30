<?php

namespace TriggerEngage\Server\Events;

use Illuminate\Foundation\Events\Dispatchable;
use TriggerEngage\Server\Models\Broadcast;

/**
 * Two days after a broadcast finished: what it did, in a few sentences.
 * Embedded hosts can listen for it to post the debrief where their team reads.
 */
class BroadcastDebriefed
{
    use Dispatchable;

    /** @param  array{headline: string, lines: array<int, string>, next: array<int, string>}  $debrief */
    public function __construct(public Broadcast $broadcast, public array $debrief) {}
}
