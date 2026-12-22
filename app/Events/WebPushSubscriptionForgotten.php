<?php

namespace TriggerEngage\Server\Events;

use Illuminate\Foundation\Events\Dispatchable;
use TriggerEngage\Server\Models\Person;

/**
 * A browser's push service answered 404 or 410 for one of a person's Web
 * Push subscriptions (notifications were turned off, the browser's data was
 * cleared, or the subscription expired), and the subscription was dropped
 * from the person's profile.
 *
 * Embedded hosts that keep their own subscription list should listen for it
 * and delete the subscription there too. Otherwise the host's next profile
 * sync writes the dead subscription back and every later push to it fails
 * again.
 */
class WebPushSubscriptionForgotten
{
    use Dispatchable;

    public function __construct(
        public Person $person,
        public string $endpoint,
    ) {}
}
