<?php

namespace TriggerEngage\Server\Contracts;

use TriggerEngage\Server\Models\Person;

/**
 * The page a click on a browser push opens.
 *
 * A push template's link is usually written for the phone app
 * (`myapp://book/42`), which means nothing to a browser. The default
 * implementation keeps web links (https://… or a /path on the site that
 * subscribed) and drops anything else, so the browser opens its own default
 * page. A host with a web app beside its phone app binds its own
 * implementation to map app links to the matching web page.
 */
interface WebPushLinks
{
    /**
     * @param  string|null  $link  the template's rendered link, as the phone gets it
     * @param  array<string, mixed>  $data  the template's rendered push data
     * @return string|null an https:// URL or a /path; null lets the browser open its default page
     */
    public function forBrowser(Person $person, ?string $link, array $data): ?string;
}
