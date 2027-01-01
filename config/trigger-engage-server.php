<?php

$mode = env('TRIGGER_ENGAGE_MODE', defined('TRIGGER_ENGAGE_STANDALONE') ? 'self-hosted' : 'embedded');
$embedded = $mode === 'embedded';

return [
    'mode' => $mode,

    'workspace_id' => env('TRIGGER_ENGAGE_EMBEDDED_WORKSPACE_ID'),

    // Define this Gate in your host application's AppServiceProvider to use
    // role- or team-based access. Authenticated users are allowed by default.
    'authorization_gate' => env('TRIGGER_ENGAGE_AUTHORIZATION_GATE', 'viewTriggerEngage'),

    'routes' => [
        'management_prefix' => trim((string) env('TRIGGER_ENGAGE_UI_PREFIX', $embedded ? 'trigger-engage' : 'app'), '/'),
        'api_prefix' => trim((string) env('TRIGGER_ENGAGE_API_PREFIX', $embedded ? 'trigger-engage/api/v1' : 'api/v1'), '/'),
        'unsubscribe_prefix' => trim((string) env('TRIGGER_ENGAGE_PUBLIC_PREFIX', $embedded ? 'trigger-engage' : ''), '/'),
        'management_middleware' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'TRIGGER_ENGAGE_UI_MIDDLEWARE',
            $embedded ? 'web,trigger-engage.authorize' : 'web',
        ))))),
    ],

    // Email opens and clicks, recorded by Trigger Engage itself: links point
    // at a signed redirect and a 1x1 image is added to each email sent. Apple
    // Mail loads images for privacy before anyone reads them, so opens run
    // high; clicks are the firmer signal.
    'tracking' => [
        'opens' => (bool) env('TRIGGER_ENGAGE_TRACK_OPENS', true),
        'clicks' => (bool) env('TRIGGER_ENGAGE_TRACK_CLICKS', true),
    ],

    // Links in an email (click redirect, open image, unsubscribe) are built
    // from the address Laravel knows this site by. A worker or the scheduler
    // takes that from APP_URL, and one that is not a full address makes every
    // link start with http://localhost. Email is held while that is the case,
    // and the dashboard says so. On a developer's machine a localhost link is
    // the right one, so the local and testing environments are let through;
    // set this to true or false to decide it for any other environment.
    'links' => [
        'allow_local' => env('TRIGGER_ENGAGE_ALLOW_LOCAL_LINKS'),
    ],

    // Signs ZeptoMail's delivery webhooks for an email channel that has no
    // webhook token of its own, such as one that sends through the host
    // app's mailer.
    'email_webhook_key' => env('TRIGGER_ENGAGE_EMAIL_WEBHOOK_KEY'),

    // The MCP server lets AI agents read this workspace (people, segments,
    // journeys, runs, messages) and diagnose deliveries. It only reads.
    // Standalone installs serve it at /mcp behind a server API key. Embedded
    // hosts opt in, and may swap the middleware for their own auth followed by
    // `trigger-engage.workspace`.
    'mcp' => [
        'enabled' => (bool) env('TRIGGER_ENGAGE_MCP_ENABLED', defined('TRIGGER_ENGAGE_STANDALONE')),
        'path' => trim((string) env('TRIGGER_ENGAGE_MCP_PATH', defined('TRIGGER_ENGAGE_STANDALONE') ? 'mcp' : 'trigger-engage/mcp'), '/'),
        'middleware' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'TRIGGER_ENGAGE_MCP_MIDDLEWARE',
            'api,trigger-engage.mcp',
        ))))),
        'rate_limit' => (int) env('TRIGGER_ENGAGE_MCP_RATE_LIMIT', 120),
        // Off by default: emails and phone numbers come back masked.
        'reveal_contact_details' => (bool) env('TRIGGER_ENGAGE_MCP_REVEAL_CONTACT_DETAILS', false),
        'disabled_tools' => env('TRIGGER_ENGAGE_MCP_DISABLED_TOOLS', ''),
        // Drafting tools (templates, segments, broadcast and journey drafts,
        // test sends). Off by default. Drafts reach nobody: a person sends or
        // publishes them from the dashboard. Embedded hosts can grant writes
        // per caller instead, with the `trigger-engage.mcp.can-write` request
        // attribute.
        'writes' => (bool) env('TRIGGER_ENGAGE_MCP_WRITES', false),
        // Where send_test delivers for server-key callers. Unset = no test sends.
        'test_recipient' => env('TRIGGER_ENGAGE_MCP_TEST_RECIPIENT'),
        // Live tools: publish or pause a journey, send a broadcast or retry
        // its failures. Off by default. Each one previews first and needs a
        // second call with the confirmation the preview returned. Embedded
        // hosts grant it per caller with `trigger-engage.mcp.can-act`.
        'live' => (bool) env('TRIGGER_ENGAGE_MCP_LIVE', false),
    ],

    // A link at the top of the dashboard's sidebar back to the app that
    // embeds it, e.g. ['url' => '/admin', 'label' => 'admin panel'] shows
    // "Back to admin panel". No url, no link.
    'back_link' => [
        'url' => env('TRIGGER_ENGAGE_BACK_URL'),
        'label' => env('TRIGGER_ENGAGE_BACK_LABEL', 'your app'),
    ],

    'assets_build_directory' => env('TRIGGER_ENGAGE_ASSET_DIRECTORY', $embedded ? 'vendor/trigger-engage/build' : 'build'),

    // A run is `running` only while a worker walks it. One still `running`
    // long after that lost its advance job, and engage:tick picks it up again:
    // after `after_minutes` idle it is re-dispatched (up to `per_tick` a
    // minute), and once idle for `give_up_after_hours` it is failed instead,
    // because its next message would arrive too late to make sense.
    'stalled_runs' => [
        'after_minutes' => (int) env('TRIGGER_ENGAGE_STALLED_RUN_AFTER_MINUTES', 15),
        'give_up_after_hours' => (int) env('TRIGGER_ENGAGE_STALLED_RUN_GIVE_UP_HOURS', 72),
        'per_tick' => (int) env('TRIGGER_ENGAGE_STALLED_RUNS_PER_TICK', 500),
    ],

    // Broadcasts. On a sync queue each send runs inside the process that
    // dispatches it, and a web request is killed after a minute or so. A send
    // to up to `sync_inline_max` people still goes out at once (stopping after
    // `sync_inline_seconds` if the provider is slow); a bigger one stays
    // queued, and engage:tick sends it `per_tick` at a time, stopping each run
    // after `tick_seconds` so it ends before the next one starts. On a real
    // queue the tick only steps in once a broadcast's recipients have not
    // moved for `stalled_after_minutes`, which means their jobs were lost. A
    // send stalled for longer than `give_up_after_hours` is not resumed: its
    // remaining recipients fail with a reason, and a person can retry them.
    // A scheduled broadcast found more than `schedule_grace_minutes` after its
    // time (the scheduler was down) goes back to being a draft instead.
    'broadcasts' => [
        'sync_inline_max' => (int) env('TRIGGER_ENGAGE_BROADCAST_SYNC_INLINE_MAX', 20),
        'sync_inline_seconds' => (int) env('TRIGGER_ENGAGE_BROADCAST_SYNC_INLINE_SECONDS', 20),
        'per_tick' => (int) env('TRIGGER_ENGAGE_BROADCAST_SENDS_PER_TICK', 100),
        'tick_seconds' => (int) env('TRIGGER_ENGAGE_BROADCAST_TICK_SECONDS', 40),
        'stalled_after_minutes' => (int) env('TRIGGER_ENGAGE_BROADCAST_STALLED_AFTER_MINUTES', 10),
        'give_up_after_hours' => (int) env('TRIGGER_ENGAGE_BROADCAST_GIVE_UP_HOURS', 24),
        'schedule_grace_minutes' => (int) env('TRIGGER_ENGAGE_BROADCAST_SCHEDULE_GRACE_MINUTES', 60),
    ],

    // Broadcast reports. `groups` splits results by profile properties, as
    // they were when the message went out: `values` names a group per value,
    // `buckets` sorts a number into the first one whose `max` it doesn't pass.
    // For example:
    //   ['key' => 'plan', 'label' => 'Plan', 'attribute' => 'plan'],
    //   ['key' => 'orders', 'label' => 'Orders', 'attribute' => 'order_count', 'buckets' => [
    //       ['max' => 0, 'label' => 'None yet'], ['max' => 3, 'label' => '1 to 3'], ['label' => 'More than 3'],
    //   ]],
    // `event_words` says an event the way people do, in the past tense, for
    // reports and debriefs: ['order_placed' => 'placed an order'].
    // `support_event` is the event your app sends when someone contacts
    // support; reports count them after each send. `quiet_events` are left out
    // of "what people did after clicking". `brakes` stop a broadcast by itself:
    // the bounce and spam-complaint rates, in percent, and how many must have
    // gone out before either counts.
    'insights' => [
        'groups' => [],
        'event_words' => [],
        'support_event' => env('TRIGGER_ENGAGE_SUPPORT_EVENT', 'support_conversation_opened'),
        'quiet_events' => ['segment_entered', 'segment_left'],
        'brakes' => [
            'bounce_percent' => (float) env('TRIGGER_ENGAGE_BRAKE_BOUNCE_PERCENT', 2),
            'complaint_percent' => (float) env('TRIGGER_ENGAGE_BRAKE_COMPLAINT_PERCENT', 0.25),
            'min_sent' => (int) env('TRIGGER_ENGAGE_BRAKE_MIN_SENT', 100),
        ],
    ],

    // Browser push (a `webpush` channel, or an Expo channel with VAPID keys).
    // A browser subscription is a URL that came from outside, so only these
    // push services are ever contacted: an exact host, or `*.example.com`
    // for any subdomain. Empty means the built-in list in WebPushSender.
    'web_push' => [
        'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRIGGER_ENGAGE_WEB_PUSH_HOSTS', ''))))),
    ],
];
