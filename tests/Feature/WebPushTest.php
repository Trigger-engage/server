<?php

namespace Tests\Feature;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\RequestInterface;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Engine\Channels\PushChannel;
use TriggerEngage\Server\Engine\Channels\WebPushSender;
use TriggerEngage\Server\Events\WebPushSubscriptionForgotten;
use TriggerEngage\Server\Mcp\Redactor;
use TriggerEngage\Server\Models\ApiKey;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\PushOpens;

/**
 * Browser push: a `webpush` channel reaches browsers only, and an Expo
 * channel with VAPID keys reaches phones and browsers in one message, so a
 * tap on either counts once as the push's open.
 */
class WebPushTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    /** @var array<int, array{request: RequestInterface}> */
    protected array $requests = [];

    /** @var array<int, array<string, mixed>> what each send asked the service worker to show */
    protected array $payloads = [];

    /** @var array{publicKey: string, privateKey: string} */
    protected array $vapid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vapid = VAPID::createVapidKeys();
    }

    /** Push services answer from this queue, in order; every request is kept. */
    protected function fakePushServices(Response ...$responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));

        $sender = new class extends WebPushSender
        {
            /** @var \Closure(array<string, mixed>): void */
            public \Closure $record;

            public function send(array $credentials, Person $person, array $subscriptions, array $payload): array
            {
                ($this->record)($payload);

                return parent::send($credentials, $person, $subscriptions, $payload);
            }
        };
        $sender->record = function (array $payload): void {
            $this->payloads[] = $payload;
        };

        $this->app->instance(WebPushSender::class, $sender->usingHandler($stack));
    }

    /** @return array{vapid_public_key: string, vapid_private_key: string, vapid_subject: string} */
    protected function vapidCredentials(): array
    {
        return [
            'vapid_public_key' => $this->vapid['publicKey'],
            'vapid_private_key' => $this->vapid['privateKey'],
            'vapid_subject' => 'mailto:engineering@example.com',
        ];
    }

    /** A browser's subscription, with a real P-256 key so the payload can be encrypted for it. */
    protected function subscription(string $endpoint): array
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($key)['ec'];
        $point = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $encode = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => $encode($point), 'auth' => $encode(random_bytes(16))]];
    }

    protected function makePushAutomation(Workspace $workspace, string $driver, array $credentials): Channel
    {
        $template = $workspace->templates()->create([
            'channel' => 'push', 'name' => 'Push', 'subject' => 'Your therapist replied', 'body' => 'Hi Ada',
            'settings' => ['url' => 'https://app.example.com/messages', 'data' => ['campaign' => 'replies']],
        ]);
        $channel = $workspace->channels()->create(['type' => 'push', 'driver' => $driver, 'name' => 'Push', 'is_default' => true, 'credentials' => $credentials]);

        $this->makeAutomation($workspace, 'remind', [
            'nodes' => [
                ['id' => 'trigger', 'type' => 'trigger', 'config' => []],
                ['id' => 'send', 'type' => 'send_push', 'config' => ['template_id' => $template->id, 'channel_id' => $channel->id]],
                ['id' => 'done', 'type' => 'exit', 'config' => []],
            ],
            'edges' => [['from' => 'trigger', 'to' => 'send'], ['from' => 'send', 'to' => 'done']],
        ]);

        return $channel;
    }

    protected function fire(Workspace $workspace, string $key, string $externalId = 'user-42'): void
    {
        $this->postJson('/api/v1/events', ['name' => 'remind', 'person_id' => $externalId], $this->authHeaders($workspace, $key))->assertAccepted();
    }

    public function test_a_web_push_channel_reaches_each_trusted_browser_with_the_message_id(): void
    {
        $this->fakePushServices(new Response(201, ['Location' => 'https://fcm.googleapis.com/fcm/send/receipt-1']), new Response(201));
        [$workspace, $key] = $this->makeWorkspace();
        $this->makePushAutomation($workspace, 'webpush', [...$this->vapidCredentials(), 'ttl' => 3600, 'urgency' => 'high']);

        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'user-42', 'attributes' => ['web_push_subscriptions' => [
            $this->subscription('https://fcm.googleapis.com/fcm/send/chrome-laptop'),
            $this->subscription('https://updates.push.services.mozilla.com/wpush/v2/firefox'),
            // Not a push service this server trusts: never contacted.
            $this->subscription('https://evil.example.com/collect'),
        ]]]);

        $this->fire($workspace, $key);

        $message = Message::query()->sole();
        $this->assertSame('sent', $message->status);
        $this->assertNull($message->error);
        $this->assertSame('https://fcm.googleapis.com/fcm/send/receipt-1', $message->provider_message_id);
        $this->assertSame('2 browsers (fcm.googleapis.com, updates.push.services.mozilla.com)', $message->to_address);
        $this->assertNull($message->pending_receipts, 'browsers have no Expo receipts to poll');

        $this->assertSame(
            ['fcm.googleapis.com', 'updates.push.services.mozilla.com'],
            array_map(fn (array $entry) => $entry['request']->getUri()->getHost(), $this->requests),
        );
        $request = $this->requests[0]['request'];
        $this->assertSame('3600', $request->getHeaderLine('TTL'));
        $this->assertSame('high', $request->getHeaderLine('Urgency'));
        $this->assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
        $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));

        $this->assertSame([
            'title' => 'Your therapist replied',
            'body' => 'Hi Ada',
            'url' => 'https://app.example.com/messages',
            'data' => ['campaign' => 'replies', 'trigger_engage_message_id' => $message->id],
        ], $this->payloads[0]);
    }

    public function test_an_app_deep_link_is_left_for_the_host_to_map_to_a_page(): void
    {
        $this->fakePushServices(new Response(201));
        [$workspace, $key] = $this->makeWorkspace();
        $channel = $this->makePushAutomation($workspace, 'webpush', $this->vapidCredentials());
        $workspace->templates()->sole()->update(['settings' => ['url' => 'mytherapistng://chat/12']]);

        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'user-42', 'attributes' => [
            'web_push_subscriptions' => $this->subscription('https://fcm.googleapis.com/fcm/send/solo'),
        ]]);

        $this->fire($workspace, $key);

        $this->assertSame('sent', Message::query()->sole()->status, 'a single subscription object works too');
        $this->assertArrayNotHasKey('url', $this->payloads[0], 'a browser cannot open an app link');
    }

    public function test_an_expo_channel_with_vapid_keys_reaches_phones_and_browsers_as_one_message(): void
    {
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'ticket-1']]])]);
        $this->fakePushServices(new Response(201));
        [$workspace, $key] = $this->makeWorkspace();
        $this->makePushAutomation($workspace, 'expo', [...$this->vapidCredentials(), 'priority' => 'high']);

        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'user-42', 'attributes' => [
            'expo_push_tokens' => ['ExponentPushToken[phone]'],
            'web_push_subscriptions' => [$this->subscription('https://fcm.googleapis.com/fcm/send/laptop')],
        ]]);

        $this->fire($workspace, $key);

        $message = Message::query()->sole();
        $this->assertSame('sent', $message->status);
        $this->assertSame('ticket-1', $message->provider_message_id);
        $this->assertSame(['ticket-1'], $message->pending_receipts);
        $this->assertSame('ExponentPushToken[phone] + 1 browser (fcm.googleapis.com)', $message->to_address);
        Http::assertSent(fn ($request) => $request[0]['data']['trigger_engage_message_id'] === $message->id);
        $this->assertSame($message->id, $this->payloads[0]['data']['trigger_engage_message_id'], 'phone and browser carry the same id');
        $this->assertCount(1, $this->requests);
    }

    public function test_an_expo_channel_without_vapid_keys_leaves_browsers_alone(): void
    {
        Http::fake();
        $this->fakePushServices();
        [$workspace, $key] = $this->makeWorkspace();
        $this->makePushAutomation($workspace, 'expo', []);

        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'user-42', 'attributes' => [
            'web_push_subscriptions' => [$this->subscription('https://fcm.googleapis.com/fcm/send/laptop')],
        ]]);

        $this->fire($workspace, $key);

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], $this->requests);
        Http::assertNothingSent();
    }

    public function test_a_browser_that_is_gone_is_removed_and_the_host_is_told(): void
    {
        Event::fake([WebPushSubscriptionForgotten::class]);
        $this->fakePushServices(new Response(410), new Response(201));
        [$workspace, $key] = $this->makeWorkspace();
        $this->makePushAutomation($workspace, 'webpush', $this->vapidCredentials());

        $dead = 'https://fcm.googleapis.com/fcm/send/uninstalled';
        $person = Person::create(['workspace_id' => $workspace->id, 'external_id' => 'user-42', 'attributes' => [
            'first_name' => 'Ada',
            'web_push_subscriptions' => [
                $this->subscription($dead),
                $this->subscription('https://fcm.googleapis.com/fcm/send/live'),
            ],
        ]]);

        $this->fire($workspace, $key);

        $message = Message::query()->sole();
        $this->assertSame('sent', $message->status, 'the other browser was reached');
        $this->assertSame('Partially delivered — browser on fcm.googleapis.com: subscription gone (410), removed', $message->error);

        $attributes = $person->fresh()->getAttribute('attributes');
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/live'], array_column($attributes['web_push_subscriptions'], 'endpoint'));
        $this->assertSame('Ada', $attributes['first_name']);
        Event::assertDispatched(WebPushSubscriptionForgotten::class, fn ($event) => $event->endpoint === $dead && $event->person->is($person));
    }

    public function test_a_push_no_browser_takes_fails_with_the_reason(): void
    {
        $this->fakePushServices(new Response(500, [], 'internal error'));
        [$workspace, $key] = $this->makeWorkspace();
        $this->makePushAutomation($workspace, 'webpush', $this->vapidCredentials());

        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'user-42', 'attributes' => [
            'web_push_subscriptions' => [$this->subscription('https://fcm.googleapis.com/fcm/send/laptop')],
        ]]);

        $this->fire($workspace, $key);

        $message = Message::query()->sole();
        $this->assertSame('failed', $message->status);
        $this->assertStringStartsWith('Web Push reached no browser — browser on fcm.googleapis.com: 500', $message->error);
        $this->assertCount(1, $this->requests, 'a server error is not a dead subscription');
    }

    public function test_broadcast_audiences_count_browsers_for_channels_that_reach_them(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $template = $workspace->templates()->create(['channel' => 'push', 'name' => 'Push', 'subject' => 'Hi', 'body' => 'Hello']);
        $segment = $workspace->segments()->where('type', 'all')->sole();
        $channels = [
            'webpush' => $workspace->channels()->create(['type' => 'push', 'driver' => 'webpush', 'name' => 'Browsers', 'credentials' => $this->vapidCredentials()]),
            'expo' => $workspace->channels()->create(['type' => 'push', 'driver' => 'expo', 'name' => 'Phones', 'credentials' => []]),
            'both' => $workspace->channels()->create(['type' => 'push', 'driver' => 'expo', 'name' => 'Phones and browsers', 'credentials' => $this->vapidCredentials()]),
        ];

        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'phone', 'attributes' => ['expo_push_tokens' => ['ExponentPushToken[live]']]]);
        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'browser', 'attributes' => ['web_push_subscriptions' => [$this->subscription('https://fcm.googleapis.com/fcm/send/a')]]]);
        Person::create(['workspace_id' => $workspace->id, 'external_id' => 'nothing']);

        foreach ($channels as $name => $channel) {
            $workspace->broadcasts()->create([
                'no_goal' => true,
                'name' => $name, 'channel' => 'push', 'segment_id' => $segment->id,
                'template_id' => $template->id, 'channel_id' => $channel->id, 'status' => 'draft', 'body' => 'Hello',
            ]);
        }

        $sendable = collect($this->get('/app/broadcasts', $this->authHeaders($workspace, $key))->viewData('page')['props']['broadcasts'])
            ->mapWithKeys(fn (array $broadcast) => [$broadcast['name'] => $broadcast['audience']['sendable']]);

        $this->assertSame(1, $sendable['webpush']);
        $this->assertSame(1, $sendable['expo']);
        $this->assertSame(2, $sendable['both']);
    }

    public function test_a_web_push_channel_needs_a_working_key_pair_and_never_shows_the_private_key(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $headers = $this->authHeaders($workspace, $key);
        $other = VAPID::createVapidKeys();

        $this->post('/app/channels', ['type' => 'push', 'name' => 'Browsers', 'driver' => 'webpush', ...$this->vapidCredentials(), 'vapid_private_key' => $other['privateKey']], $headers)
            ->assertSessionHasErrors(['vapid_public_key' => 'The VAPID public and private keys are not a pair. Paste both from the same generated pair.']);
        $this->post('/app/channels', ['type' => 'push', 'name' => 'Browsers', 'driver' => 'webpush', ...$this->vapidCredentials(), 'vapid_subject' => 'engineering@example.com'], $headers)
            ->assertSessionHasErrors('vapid_public_key');
        $this->assertSame(0, $workspace->channels()->count());

        $this->post('/app/channels', ['type' => 'push', 'name' => 'Browsers', 'driver' => 'webpush', ...$this->vapidCredentials()], $headers)
            ->assertSessionHasNoErrors();
        $channel = $workspace->channels()->sole();
        $this->assertSame(['vapid_public_key' => $this->vapid['publicKey'], 'vapid_private_key' => $this->vapid['privateKey'], 'vapid_subject' => 'mailto:engineering@example.com', 'ttl' => 86400, 'urgency' => 'normal'], $channel->credentials);

        $response = $this->get('/app/channels', $headers);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('channels.0.settings.vapid_public_key', $this->vapid['publicKey'])
            ->missing('channels.0.settings.vapid_private_key')
            ->where('channels.0.secrets', ['vapid_private_key']));
        $this->assertStringNotContainsString($this->vapid['privateKey'], $response->getContent());

        // Left blank on edit, the stored private key stays.
        $this->put("/app/channels/{$channel->id}", ['name' => 'Browsers', 'driver' => 'webpush', 'vapid_public_key' => $this->vapid['publicKey'], 'vapid_subject' => 'https://example.com', 'ttl' => 600, 'urgency' => 'low'], $headers)
            ->assertSessionHasNoErrors();
        $this->assertSame($this->vapid['privateKey'], $channel->fresh()->credentials['vapid_private_key']);
        $this->assertSame(['https://example.com', 600, 'low'], [$channel->fresh()->credentials['vapid_subject'], $channel->fresh()->credentials['ttl'], $channel->fresh()->credentials['urgency']]);
    }

    public function test_vapid_keys_on_an_expo_channel_are_optional_but_whole(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $headers = $this->authHeaders($workspace, $key);
        $push = app(PushChannel::class);

        $this->post('/app/channels', ['type' => 'push', 'name' => 'Phones', 'driver' => 'expo'], $headers)->assertSessionHasNoErrors();
        $channel = $workspace->channels()->sole();
        $this->assertFalse($push->reachesBrowsers($channel));

        $this->put("/app/channels/{$channel->id}", ['name' => 'Phones', 'driver' => 'expo', 'vapid_public_key' => $this->vapid['publicKey']], $headers)
            ->assertSessionHasErrors('vapid_public_key');

        $this->put("/app/channels/{$channel->id}", ['name' => 'Phones and browsers', 'driver' => 'expo', ...$this->vapidCredentials()], $headers)->assertSessionHasNoErrors();
        $this->assertTrue($push->reachesBrowsers($channel->fresh()));

        // Clearing the public key takes the set away: back to phones only.
        $this->put("/app/channels/{$channel->id}", ['name' => 'Phones', 'driver' => 'expo', 'vapid_public_key' => '', 'vapid_subject' => 'mailto:engineering@example.com'], $headers)->assertSessionHasNoErrors();
        $credentials = $channel->fresh()->credentials;
        $this->assertNull($credentials['vapid_public_key']);
        $this->assertNull($credentials['vapid_private_key']);
        $this->assertFalse($push->reachesBrowsers($channel->fresh()));
    }

    public function test_the_connection_test_checks_the_key_pair_offline(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $headers = $this->authHeaders($workspace, $key);

        $this->post('/app/channels/test', ['driver' => 'webpush', ...$this->vapidCredentials()], $headers)
            ->assertSessionHas('success', 'The VAPID keys are a valid pair. Browsers must subscribe with this public key to get these pushes.');
        $this->post('/app/channels/test', ['driver' => 'webpush', ...$this->vapidCredentials(), 'vapid_private_key' => VAPID::createVapidKeys()['privateKey']], $headers)
            ->assertSessionHas('error');
        $this->post('/app/channels/test', ['driver' => 'webpush'], $headers)->assertSessionHas('error');
    }

    public function test_a_browser_click_counts_as_an_open_and_the_report_says_where(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $person = Person::create(['workspace_id' => $workspace->id, 'external_id' => 'user-1']);
        $push = fn () => Message::create([
            'workspace_id' => $workspace->id, 'person_id' => $person->id, 'channel' => 'push', 'to_address' => '1 browser (fcm.googleapis.com)',
            'subject' => 'Your therapist replied', 'body' => 'Tap to read it.', 'status' => 'sent', 'sent_at' => now()->subHour(),
        ]);
        [$tapped, $clicked, $viaClient, $unopened] = [$push(), $push(), $push(), $push()];

        $opens = app(PushOpens::class);
        $this->assertTrue($opens->record($workspace, $tapped->id, 'user-1'));
        $this->assertTrue($opens->record($workspace, $clicked->id, 'user-1', via: 'browser'));
        $this->assertNull($tapped->fresh()->opened_via, 'the host says where, or nothing is stored');
        $this->assertSame('browser', $clicked->fresh()->opened_via);

        [$client] = ApiKey::issueClient($workspace, 'Web app');
        $headers = ['X-TE-Key' => $client->public_key, 'X-TE-Person' => 'user-1', 'X-TE-Identity' => $client->identityTokenFor('user-1')];
        $this->postJson('/api/v1/client/push-opens', ['message_id' => $viaClient->id, 'via' => 'carrier-pigeon'], $headers)->assertJsonValidationErrors('via');
        $this->postJson('/api/v1/client/push-opens', ['message_id' => $viaClient->id, 'via' => 'browser'], $headers)->assertStatus(202)->assertJson(['counted' => true]);
        $this->assertSame('browser', $viaClient->fresh()->opened_via);

        $totals = $this->get('/app/analytics/push-opens', $this->authHeaders($workspace, $key))->viewData('page')['props']['totals'];
        $this->assertSame(['app' => 1, 'browser' => 2], $totals['opened_in']);
        $this->assertNull($unopened->fresh()->opened_at);
    }

    public function test_mcp_output_never_shows_subscription_keys_or_the_private_key(): void
    {
        $redactor = new Redactor;

        $this->assertSame('[1 value redacted]', $redactor->data([$this->subscription('https://fcm.googleapis.com/fcm/send/a')], 'web_push_subscriptions'));
        $this->assertSame(
            ['vapid_public_key' => 'BPublic', 'vapid_subject' => 'mailto:engineering@example.com'],
            $redactor->withoutSecrets(['vapid_public_key' => 'BPublic', 'vapid_private_key' => 'secret', 'vapid_subject' => 'mailto:engineering@example.com']),
        );
    }
}
