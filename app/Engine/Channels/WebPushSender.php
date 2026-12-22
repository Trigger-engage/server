<?php

namespace TriggerEngage\Server\Engine\Channels;

use Illuminate\Support\Str;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use TriggerEngage\Server\Events\WebPushSubscriptionForgotten;
use TriggerEngage\Server\Models\Person;

/**
 * Browser push: Web Push (RFC 8030) signed with the channel's VAPID keys,
 * sent straight to each browser's push service (FCM for Chrome and Edge,
 * Mozilla's for Firefox, Apple's for Safari). No third party holds the
 * subscriptions.
 *
 * A person's browsers live on their profile, as the browser hands them over
 * (`PushSubscription.toJSON()`), under the `web_push_subscriptions` attribute:
 *
 *     [{"endpoint": "https://fcm.googleapis.com/fcm/send/…",
 *       "keys": {"p256dh": "…", "auth": "…"}}]
 *
 * Only endpoints on a known push service are ever contacted. An endpoint is a
 * URL that came from outside, so without the allowlist anyone who can write a
 * profile could make this server send requests to a host of their choosing.
 */
class WebPushSender
{
    /** The browser push services a subscription may point at. */
    public const DEFAULT_ALLOWED_HOSTS = [
        'fcm.googleapis.com',          // Chrome, Edge, Opera, Samsung Internet
        'android.googleapis.com',      // older Chrome builds
        '*.push.services.mozilla.com', // Firefox
        '*.push.apple.com',            // Safari
        '*.notify.windows.com',        // legacy Edge
    ];

    /** How long a push service keeps a push for a browser that is offline. */
    public const DEFAULT_TTL = 86400;

    public const MAX_TTL = 2419200;

    public const URGENCIES = ['very-low', 'low', 'normal', 'high'];

    /** A Guzzle handler for the push requests; tests swap in a mock. */
    protected mixed $handler = null;

    /**
     * Whether a channel's credentials hold a complete VAPID key set. On a
     * `webpush` channel it is required; on an Expo channel it turns on
     * browser delivery beside the phones.
     *
     * @param  array<string, mixed>  $credentials
     */
    public static function configured(array $credentials): bool
    {
        return filled($credentials['vapid_public_key'] ?? null)
            && filled($credentials['vapid_private_key'] ?? null)
            && filled($credentials['vapid_subject'] ?? null);
    }

    /**
     * What is wrong with a channel's VAPID keys, or null when they work: both
     * keys in the URL-safe base64 `web-push generate-vapid-keys` prints, from
     * the same pair, and a subject push services can reach the sender at.
     * A wrong pair is the costly mistake: every push service refuses every
     * push, and nothing else says why.
     *
     * @param  array<string, mixed>  $credentials
     */
    public static function keyProblem(array $credentials): ?string
    {
        if (! static::configured($credentials)) {
            return 'Add the VAPID public key, private key and subject.';
        }

        $subject = trim((string) $credentials['vapid_subject']);
        if (! preg_match('#^(mailto:\S+@\S+|https://\S+)$#i', $subject)) {
            return 'The VAPID subject must be a mailto: address or an https:// URL, so push services can reach you.';
        }

        $public = static::decodeKey((string) $credentials['vapid_public_key']);
        if ($public === null || strlen($public) !== 65 || $public[0] !== "\x04") {
            return 'The VAPID public key is not a P-256 public key (87 URL-safe base64 characters).';
        }

        $private = static::decodeKey((string) $credentials['vapid_private_key']);
        if ($private === null || strlen($private) !== 32) {
            return 'The VAPID private key is not a P-256 private key (43 URL-safe base64 characters).';
        }

        // Sign with the private key, verify with the public one: they only
        // agree when they are the same pair.
        $sec1 = hex2bin('30770201010420').$private.hex2bin('a00a06082a8648ce3d030107a144034200').$public;
        $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$public;
        $pem = fn (string $der, string $label) => "-----BEGIN {$label}-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END {$label}-----\n";

        $signingKey = openssl_pkey_get_private($pem($sec1, 'EC PRIVATE KEY'));
        $verifyingKey = openssl_pkey_get_public($pem($spki, 'PUBLIC KEY'));
        $probe = 'trigger-engage-vapid-check';

        if ($signingKey === false || $verifyingKey === false
            || ! openssl_sign($probe, $signature, $signingKey, OPENSSL_ALGO_SHA256)
            || openssl_verify($probe, $signature, $verifyingKey, OPENSSL_ALGO_SHA256) !== 1) {
            return 'The VAPID public and private keys are not a pair. Paste both from the same generated pair.';
        }

        return null;
    }

    protected static function decodeKey(string $key): ?string
    {
        $key = trim($key);
        if ($key === '' || preg_match('/^[A-Za-z0-9_\-+\/]+=*$/', $key) !== 1) {
            return null;
        }

        $decoded = base64_decode(str_pad(strtr(rtrim($key, '='), '-_', '+/'), (int) (ceil(strlen(rtrim($key, '=')) / 4) * 4), '='), true);

        return $decoded === false ? null : $decoded;
    }

    public function usingHandler(callable $handler): static
    {
        $this->handler = $handler;

        return $this;
    }

    /**
     * The person's browsers this server may push to: well-formed
     * subscriptions on an allowed push service, one per endpoint.
     *
     * @return array<int, array{endpoint: string, keys: array{p256dh: string, auth: string}, content_encoding: string}>
     */
    public function subscriptions(Person $person): array
    {
        return collect($this->stored($person))
            ->map(fn (mixed $subscription) => $this->normalise($subscription))
            ->filter()
            ->unique('endpoint')
            ->values()
            ->all();
    }

    /**
     * Push one message to each browser. A browser that is gone (404/410) is
     * removed from the profile, the way a dead Expo token is.
     *
     * @param  array<string, mixed>  $credentials
     * @param  array<int, array{endpoint: string, keys: array{p256dh: string, auth: string}, content_encoding: string}>  $subscriptions
     * @param  array<string, mixed>  $payload  what the service worker receives, as JSON
     * @return array{reached: int, failures: array<int, string>, receipt: string|null}
     */
    public function send(array $credentials, Person $person, array $subscriptions, array $payload): array
    {
        if (! static::configured($credentials)) {
            throw new \RuntimeException('Web Push needs a VAPID public key, private key and subject on this channel.');
        }

        $client = $this->client($credentials);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $options = $this->options($credentials);

        foreach ($subscriptions as $subscription) {
            $client->queueNotification(Subscription::create([
                'endpoint' => $subscription['endpoint'],
                'publicKey' => $subscription['keys']['p256dh'],
                'authToken' => $subscription['keys']['auth'],
                'contentEncoding' => $subscription['content_encoding'],
            ]), $json, $options);
        }

        $reached = 0;
        $failures = [];
        $receipt = null;

        foreach ($client->flush() as $report) {
            $endpoint = $report->getEndpoint();
            $browser = 'browser on '.$this->host($endpoint);

            if ($report->isSuccess()) {
                $reached++;
                // The push service's id for the push, when it gives one.
                $location = (string) $report->getResponse()?->getHeaderLine('Location');
                $receipt ??= $location !== '' && strlen($location) <= 255 ? $location : null;

                continue;
            }

            $status = $report->getResponse()?->getStatusCode();

            if ($report->isSubscriptionExpired()) {
                $this->forget($person, $endpoint);
                $failures[] = "{$browser}: subscription gone ({$status}), removed";

                continue;
            }

            $failures[] = $browser.': '.Str::limit(trim(($status ? $status.' ' : '').$report->getReason()), 200);
        }

        return ['reached' => $reached, 'failures' => $failures, 'receipt' => $receipt];
    }

    /**
     * Drop a dead subscription from the profile and tell the host, which may
     * keep its own list (its next profile sync would copy the dead one back).
     */
    public function forget(Person $person, string $endpoint): void
    {
        $attributes = $person->getAttribute('attributes') ?? [];
        $attributes['web_push_subscriptions'] = array_values(array_filter(
            $this->stored($person),
            fn (mixed $subscription) => ! is_array($subscription) || ($subscription['endpoint'] ?? null) !== $endpoint,
        ));

        $person->forceFill(['attributes' => $attributes])->save();

        WebPushSubscriptionForgotten::dispatch($person, $endpoint);
    }

    /**
     * HTTPS on the default port, no user info, and a host on
     * `trigger-engage-server.web_push.allowed_hosts`: an exact name, or
     * `*.example.com` for any subdomain.
     */
    public function trustedEndpoint(mixed $endpoint): bool
    {
        if (! is_string($endpoint) || $endpoint === '' || strlen($endpoint) > 1000) {
            return false;
        }

        $parts = parse_url($endpoint);
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '') {
            return false;
        }

        foreach ($this->allowedHosts() as $allowed) {
            $allowed = strtolower((string) $allowed);
            if (str_starts_with($allowed, '*.') ? str_ends_with($host, substr($allowed, 1)) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }

    public function host(?string $endpoint): string
    {
        return strtolower((string) parse_url((string) $endpoint, PHP_URL_HOST)) ?: 'an unknown push service';
    }

    /** @return array<int, string> */
    protected function allowedHosts(): array
    {
        $hosts = config('trigger-engage-server.web_push.allowed_hosts');

        return is_array($hosts) && $hosts !== [] ? $hosts : self::DEFAULT_ALLOWED_HOSTS;
    }

    /**
     * The attribute as stored: a list of subscriptions, or one bare
     * subscription object.
     *
     * @return array<int|string, mixed>
     */
    protected function stored(Person $person): array
    {
        $raw = ($person->getAttribute('attributes') ?? [])['web_push_subscriptions'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        return isset($raw['endpoint']) ? [$raw] : $raw;
    }

    /** @return array{endpoint: string, keys: array{p256dh: string, auth: string}, content_encoding: string}|null */
    protected function normalise(mixed $subscription): ?array
    {
        if (! is_array($subscription)) {
            return null;
        }

        $endpoint = $subscription['endpoint'] ?? null;
        $keys = is_array($subscription['keys'] ?? null) ? $subscription['keys'] : [];
        $p256dh = $keys['p256dh'] ?? null;
        $auth = $keys['auth'] ?? null;

        if (! $this->trustedEndpoint($endpoint) || ! is_string($p256dh) || $p256dh === '' || ! is_string($auth) || $auth === '') {
            return null;
        }

        $encoding = $subscription['content_encoding'] ?? $subscription['contentEncoding'] ?? null;

        return [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => $p256dh, 'auth' => $auth],
            'content_encoding' => in_array($encoding, ['aesgcm', 'aes128gcm'], true) ? $encoding : 'aes128gcm',
        ];
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{TTL: int, urgency: string}
     */
    protected function options(array $credentials): array
    {
        $ttl = (int) ($credentials['ttl'] ?? self::DEFAULT_TTL);
        $urgency = $credentials['urgency'] ?? 'normal';

        return [
            'TTL' => max(0, min(self::MAX_TTL, $ttl)),
            'urgency' => in_array($urgency, self::URGENCIES, true) ? $urgency : 'normal',
        ];
    }

    /** @param  array<string, mixed>  $credentials */
    protected function client(array $credentials): WebPush
    {
        // Push services answer directly. A redirect could only lead off the
        // allowed hosts, so none is followed.
        $client = new WebPush([
            'VAPID' => [
                'subject' => (string) $credentials['vapid_subject'],
                'publicKey' => (string) $credentials['vapid_public_key'],
                'privateKey' => (string) $credentials['vapid_private_key'],
            ],
        ], [], (int) ($credentials['timeout'] ?? 10), array_filter([
            'allow_redirects' => false,
            'handler' => $this->handler,
        ], fn (mixed $value) => $value !== null));

        $client->setReuseVAPIDHeaders(true);

        return $client;
    }
}
