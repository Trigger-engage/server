<?php

namespace TriggerEngage\Server\Engine\Channels;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use TriggerEngage\Server\Contracts\WebPushLinks;
use TriggerEngage\Server\Engine\TemplateRenderer;
use TriggerEngage\Server\Events\ExpoPushTokenForgotten;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\RunStep;
use TriggerEngage\Server\Models\Template;

/**
 * Push delivery across providers that address recipients very differently:
 *
 * - OneSignal owns the device tokens and is addressed by a user *alias*
 *   (external_id); one API call reaches every device that user logged in on.
 * - Expo is addressed by the *device tokens* themselves, which we therefore
 *   have to hold on the person profile. One call fans out to every token.
 * - Web Push reaches browsers through the subscriptions on the profile, with
 *   the channel's VAPID keys (WebPushSender). A `webpush` channel reaches
 *   browsers only. An Expo channel with VAPID keys reaches phones and
 *   browsers: one push, one message, so a tap on either device is its open.
 */
class PushChannel
{
    public const EXPO_BASE_URL = 'https://exp.host';

    /** Drivers that address the devices on the profile themselves. */
    public const DEVICE_DRIVERS = ['expo', 'webpush'];

    public function __construct(
        protected TemplateRenderer $renderer,
        protected WebPushSender $webPush,
        protected WebPushLinks $webLinks,
    ) {}

    /** @return array{message: Message, warnings: array<int, string>}|null */
    public function send(Channel $channel, Template $template, Person $person, array $context, ?RunStep $step = null, ?Message $message = null): ?array
    {
        $driver = $channel->driver ?: 'onesignal';
        $devices = $this->devices($person, $channel);
        $address = in_array($driver, self::DEVICE_DRIVERS, true)
            ? $this->describeDevices($devices)
            : $this->onesignalAlias($person);

        if (blank($address)) {
            return null;
        }

        $this->renderer->reset();
        $subject = $this->renderer->render($template->subject ?? '', $context);
        $body = $this->renderer->render($template->body, $context);
        // Where the tap lands and what rides along with it, both Liquid so a
        // journey can point at the therapist or appointment in the trigger
        // payload: mytherapistng://book/{{ event.therapist_id }}.
        $settings = $template->settings ?? [];
        $url = $this->renderDeepLink($settings['url'] ?? null, $context);
        $data = $this->renderData($settings['data'] ?? null, $context);
        $credentials = $channel->credentials ?? [];
        $message ??= Message::query()->firstOrCreate(
            ['run_step_id' => $step?->id],
            [
                'workspace_id' => $person->workspace_id,
                'person_id' => $person->id,
                'template_id' => $template->id,
                'subscription_topic_id' => $template->subscription_topic_id,
                'channel' => 'push',
                'to_address' => $address,
                'subject' => $subject,
                'body' => $body,
                'status' => 'queued',
            ]
        );

        if ($message->status === 'sent') {
            return ['message' => $message, 'warnings' => $this->renderer->missingVariables()];
        }

        $message->update(['subject' => $subject, 'body' => $body, 'status' => 'sending', 'error' => null]);

        try {
            match ($driver) {
                'expo', 'webpush' => $this->deliverToDevices($credentials, $message, $person, $devices, $subject, $body, $url, $data),
                default => $this->deliverViaOnesignal($credentials, $message, $address, $subject, $body, $url, $data),
            };
        } catch (\Throwable $exception) {
            $message->update(['status' => 'failed', 'error' => $exception->getMessage()]);
        }

        return ['message' => $message->refresh(), 'warnings' => $this->renderer->missingVariables()];
    }

    /**
     * The address a push through this channel would target — null means the
     * person is unreachable and a send should be SKIPPED, not failed. The
     * broadcast job uses this so its skip/fail split matches what send() does.
     */
    public function destinationFor(Person $person, ?Channel $channel): ?string
    {
        return in_array($channel?->driver, self::DEVICE_DRIVERS, true)
            ? $this->describeDevices($this->devices($person, $channel))
            : $this->onesignalAlias($person);
    }

    /**
     * Whether pushes through this channel go to browsers: a `webpush`
     * channel always does, an Expo channel once it holds VAPID keys.
     */
    public function reachesBrowsers(?Channel $channel): bool
    {
        return match ($channel?->driver) {
            'webpush' => true,
            'expo' => WebPushSender::configured($channel->credentials ?? []),
            default => false,
        };
    }

    /**
     * The person's devices a push through this channel goes to.
     *
     * @return array{phones: array<int, string>, browsers: array<int, array{endpoint: string, keys: array{p256dh: string, auth: string}, content_encoding: string}>}
     */
    public function devices(Person $person, ?Channel $channel): array
    {
        return [
            'phones' => $channel?->driver === 'expo' ? $this->expoTokens($person) : [],
            'browsers' => $this->reachesBrowsers($channel) ? $this->webPush->subscriptions($person) : [],
        ];
    }

    protected function onesignalAlias(Person $person): ?string
    {
        return ($person->getAttribute('attributes') ?? [])['onesignal_external_id'] ?? $person->external_id;
    }

    /**
     * Expo push tokens live on the profile, written by the app after
     * `getExpoPushTokenAsync()`. Accept either a list (multi-device, preferred)
     * or a bare string, and ignore anything that is not an Expo token so a
     * stray FCM/APNs token cannot poison the whole batch.
     *
     * @return array<int, string>
     */
    protected function expoTokens(Person $person): array
    {
        $attributes = $person->getAttribute('attributes') ?? [];
        $raw = $attributes['expo_push_tokens'] ?? $attributes['expo_push_token'] ?? [];

        return collect(Arr::wrap($raw))
            ->filter(fn ($token) => is_string($token) && preg_match('/^Expo(nent)?PushToken\[[^\]]+\]$/', trim($token)) === 1)
            ->map(fn (string $token) => trim($token))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * `to_address` is a single varchar, so summarise a multi-device fan-out
     * rather than overflowing it with a comma-joined token list.
     *
     * @param  array<int, string>  $tokens
     */
    protected function describeTokens(array $tokens): ?string
    {
        if ($tokens === []) {
            return null;
        }

        return count($tokens) === 1 ? $tokens[0] : $tokens[0].' +'.(count($tokens) - 1).' more';
    }

    /**
     * Phones as describeTokens() has them, then browsers by push service:
     * "ExponentPushToken[…] + 1 browser (fcm.googleapis.com)". A browser
     * endpoint is too long for the column and says nothing more.
     *
     * @param  array{phones: array<int, string>, browsers: array<int, array{endpoint: string}>}  $devices
     */
    protected function describeDevices(array $devices): ?string
    {
        $parts = array_filter([$this->describeTokens($devices['phones'])]);
        $browsers = count($devices['browsers']);

        if ($browsers > 0) {
            $hosts = collect($devices['browsers'])->map(fn (array $subscription) => $this->webPush->host($subscription['endpoint']))->unique()->implode(', ');
            $parts[] = $browsers.' '.($browsers === 1 ? 'browser' : 'browsers').' ('.$hosts.')';
        }

        return $parts === [] ? null : Str::limit(implode(' + ', $parts), 250);
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @param  array<string, mixed>  $data
     */
    protected function deliverViaOnesignal(array $credentials, Message $message, string $externalId, string $subject, string $body, ?string $url = null, array $data = []): void
    {
        // OneSignal's newer API tokens authenticate as "Key <token>", legacy
        // REST keys as "Basic <key>". Try modern first, fall back on an auth
        // rejection so either key type delivers.
        $response = $this->onesignalNotify($credentials, $message, $externalId, $subject, $body, 'Key', $url, $data);

        if (in_array($response->status(), [401, 403], true)) {
            $response = $this->onesignalNotify($credentials, $message, $externalId, $subject, $body, 'Basic', $url, $data);
        }

        $providerId = $response->json('id');

        if ($response->failed() || blank($providerId)) {
            throw new \RuntimeException('OneSignal rejected the message: '.$response->body());
        }

        $message->update([
            'status' => 'sent',
            'provider_message_id' => (string) $providerId,
            'sent_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @param  array<string, mixed>  $data
     */
    protected function onesignalNotify(array $credentials, Message $message, string $externalId, string $subject, string $body, string $scheme, ?string $url = null, array $data = []): Response
    {
        return Http::baseUrl('https://api.onesignal.com')
            ->withHeaders(['Authorization' => $scheme.' '.($credentials['api_key'] ?? '')])
            ->timeout((int) ($credentials['timeout'] ?? 10))
            ->retry(2, 250, throw: false)
            ->acceptJson()
            ->asJson()
            ->post('/notifications', array_filter([
                'app_id' => $credentials['app_id'] ?? null,
                'include_aliases' => ['external_id' => [$externalId]],
                'target_channel' => 'push',
                'headings' => ['en' => $subject],
                'contents' => ['en' => $body],
                // OneSignal opens `url` in the app when it is the app's own
                // scheme and in the browser otherwise; absent, the tap just
                // opens the app.
                'url' => $url,
                'data' => array_merge($data, ['trigger_engage_message_id' => $message->id]),
            ], fn ($value) => $value !== null));
    }

    /**
     * One push to every device the person has on this channel: their phones
     * through Expo, their browsers through Web Push. It counts as sent when
     * any device took it; what the others answered goes in the error as a
     * partial delivery. Only when no device took it does the send fail, with
     * each provider's reason, so a journey step retries it.
     *
     * @param  array<string, mixed>  $credentials
     * @param  array{phones: array<int, string>, browsers: array<int, array{endpoint: string, keys: array{p256dh: string, auth: string}, content_encoding: string}>}  $devices
     * @param  array<string, mixed>  $data
     */
    protected function deliverToDevices(array $credentials, Message $message, Person $person, array $devices, string $subject, string $body, ?string $url = null, array $data = []): void
    {
        $tickets = [];
        $browsersReached = 0;
        $receipt = null;
        $failures = [];
        $errors = [];

        if ($devices['phones'] !== []) {
            try {
                [$tickets, $rejections] = $this->sendToExpo($credentials, $message, $person, $devices['phones'], $subject, $body, $url, $data);
                $failures = $rejections;
            } catch (\Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if ($devices['browsers'] !== []) {
            try {
                $result = $this->webPush->send($credentials, $person, $devices['browsers'], $this->browserPayload($message, $person, $subject, $body, $url, $data));
                $browsersReached = $result['reached'];
                $receipt = $result['receipt'];
                $failures = [...$failures, ...$result['failures']];

                if ($browsersReached === 0) {
                    $errors[] = 'Web Push reached no browser — '.implode('; ', $result['failures']);
                }
            } catch (\Throwable $exception) {
                $errors[] = 'Web Push failed: '.$exception->getMessage();
            }
        }

        if ($tickets === [] && $browsersReached === 0) {
            throw new \RuntimeException(implode('; ', $errors));
        }

        // Expo's own failure reads as one line among the partial-delivery notes.
        $notes = [...$failures, ...array_filter($errors, fn (string $error) => ! str_starts_with($error, 'Web Push reached no browser'))];

        $message->update([
            'status' => 'sent',
            'provider_message_id' => $tickets[0] ?? $receipt,
            'pending_receipts' => $tickets === [] ? null : $tickets,
            'error' => $notes === [] ? null : 'Partially delivered — '.implode('; ', $notes),
            'sent_at' => now(),
        ]);
    }

    /**
     * Expo answers synchronously with one *ticket* per token. A ticket only
     * says Expo accepted the message — actual handoff to FCM/APNs is confirmed
     * later by PollExpoPushReceipts. A partial failure (one dead token out of
     * three) still counts as sent, because the other devices were reached.
     *
     * @param  array<string, mixed>  $credentials
     * @param  array<int, string>  $tokens
     * @param  array<string, mixed>  $data
     * @return array{0: array<int, string>, 1: array<int, string>} the accepted ticket ids, and a line per rejected token
     */
    protected function sendToExpo(array $credentials, Message $message, Person $person, array $tokens, string $subject, string $body, ?string $url = null, array $data = []): array
    {
        $response = $this->expoClient($credentials)
            ->retry(2, 250, throw: false)
            ->post('/--/api/v2/push/send', array_map(fn (string $token) => array_filter([
                'to' => $token,
                'title' => $subject !== '' ? $subject : null,
                'body' => $body,
                'sound' => $credentials['sound'] ?? 'default',
                'priority' => $credentials['priority'] ?? 'high',
                'channelId' => $credentials['android_channel_id'] ?? null,
                // Expo has no launch URL of its own; the app reads it off `data`.
                'data' => array_merge($data, array_filter(['url' => $url]), ['trigger_engage_message_id' => $message->id]),
            ], fn ($value) => $value !== null), $tokens));

        // A top-level `errors` array means the whole request was rejected
        // (bad access token, malformed body) — no tickets were issued.
        if ($response->failed() || filled($response->json('errors'))) {
            throw new \RuntimeException('Expo rejected the request: '.$response->body());
        }

        $tickets = $response->json('data');

        if (! is_array($tickets) || $tickets === []) {
            throw new \RuntimeException('Expo returned no push tickets: '.$response->body());
        }

        $accepted = [];
        $rejections = [];

        foreach ($tickets as $index => $ticket) {
            $token = $tokens[$index] ?? null;

            if (($ticket['status'] ?? null) === 'ok' && filled($ticket['id'] ?? null)) {
                $accepted[] = (string) $ticket['id'];

                continue;
            }

            $rejections[] = trim(($token ? $token.': ' : '').($ticket['message'] ?? 'unknown error'));

            if (Arr::get($ticket, 'details.error') === 'DeviceNotRegistered' && $token) {
                $this->forgetExpoToken($person, $token);
            }
        }

        if ($accepted === []) {
            throw new \RuntimeException('Expo rejected every token — '.implode('; ', $rejections));
        }

        return [$accepted, $rejections];
    }

    /**
     * What a browser's service worker gets: the same title and body as the
     * phone, the page a click opens (WebPushLinks maps an app link to one),
     * and the template's data with the message id, which the page sends back
     * when the push is clicked so it counts as opened.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function browserPayload(Message $message, Person $person, string $subject, string $body, ?string $url, array $data): array
    {
        return array_filter([
            'title' => $subject !== '' ? $subject : null,
            'body' => $body,
            'url' => $this->webLinks->forBrowser($person, $url, $data),
            'data' => array_merge($data, ['trigger_engage_message_id' => $message->id]),
        ], fn ($value) => $value !== null);
    }

    /**
     * The template's deep link, rendered through Liquid. Blank means none.
     */
    protected function renderDeepLink(mixed $url, array $context): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $rendered = trim($this->renderer->render($url, $context));

        return $rendered === '' ? null : $rendered;
    }

    /**
     * Extra key/value data for the app. Accepts an object or a JSON string of
     * one (older templates saved it as text); string values are rendered so
     * a campaign name can carry event fields. The message id key is reserved.
     *
     * @return array<string, mixed>
     */
    protected function renderData(mixed $data, array $context): array
    {
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($data)) {
            return [];
        }

        $rendered = [];

        foreach ($data as $key => $value) {
            $rendered[(string) $key] = is_string($value) ? $this->renderer->render($value, $context) : $value;
        }

        unset($rendered['trigger_engage_message_id']);

        return $rendered;
    }

    /** @param array<string, mixed> $credentials */
    public function expoClient(array $credentials): PendingRequest
    {
        $accessToken = $credentials['access_token'] ?? null;

        return Http::baseUrl($credentials['base_url'] ?? self::EXPO_BASE_URL)
            ->when(filled($accessToken), fn (PendingRequest $client) => $client->withToken((string) $accessToken))
            ->timeout((int) ($credentials['timeout'] ?? 10))
            ->acceptJson()
            ->asJson();
    }

    /**
     * Expo is explicit that a DeviceNotRegistered token must never be used
     * again. We prune the token rather than suppressing the person: a
     * reinstall issues a fresh token, and a channel-wide suppression would
     * permanently mute someone who is perfectly reachable again.
     */
    public function forgetExpoToken(Person $person, string $token): void
    {
        $attributes = $person->getAttribute('attributes') ?? [];
        $remaining = array_values(array_diff(Arr::wrap($attributes['expo_push_tokens'] ?? $attributes['expo_push_token'] ?? []), [$token]));

        unset($attributes['expo_push_token']);
        $attributes['expo_push_tokens'] = $remaining;

        $person->forceFill(['attributes' => $attributes])->save();

        // Tell the host even when the profile no longer held the token: its
        // own list is what the next profile sync copies back here.
        ExpoPushTokenForgotten::dispatch($person, $token);
    }
}
