<?php

namespace TriggerEngage\Server\Engine\Channels;

use TriggerEngage\Server\Contracts\WebPushLinks;
use TriggerEngage\Server\Models\Person;

/**
 * The default WebPushLinks: a web link goes to the browser as written, an
 * app link (custom scheme) does not.
 */
class WebLinksOnly implements WebPushLinks
{
    public function forBrowser(Person $person, ?string $link, array $data): ?string
    {
        if (! is_string($link) || ($link = trim($link)) === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $link) === 1) {
            return $link;
        }

        // A path on the site the browser subscribed from; `//host` would be
        // another site, so it is not a path.
        return str_starts_with($link, '/') && ! str_starts_with($link, '//') ? $link : null;
    }
}
