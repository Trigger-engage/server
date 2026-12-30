<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkspaces;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;
use TriggerEngage\Server\Models\ApiKey;
use TriggerEngage\Server\Models\Automation;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Event;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastVariants;
use TriggerEngage\Server\Services\PushOpens;

/**
 * Push opens: the app reports a tap, the message records it once, and the
 * Push opens report compares pushes and their A/B versions on open rate.
 */
class PushOpensTest extends TestCase
{
    use BuildsWorkspaces, CallsMcp, RefreshDatabase;

    protected Workspace $workspace;

    protected string $key;

    /** @var array<string, string> */
    protected array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->workspace, $this->key] = $this->makeWorkspace();
        $this->headers = $this->authHeaders($this->workspace, $this->key);
        Http::fake(['exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'ticket-1']]])]);
    }

    protected function person(string $externalId): Person
    {
        return Person::create(['workspace_id' => $this->workspace->id, 'external_id' => $externalId, 'attributes' => [
            'expo_push_tokens' => ['ExponentPushToken['.$externalId.']'],
        ]]);
    }

    protected function push(Person $person, array $overrides = []): Message
    {
        return Message::create([
            'workspace_id' => $person->workspace_id,
            'person_id' => $person->id,
            'channel' => 'push',
            'to_address' => 'ExponentPushToken[x]',
            'subject' => 'Your therapist replied',
            'body' => 'Tap to read it.',
            'status' => 'sent',
            'sent_at' => now()->subHour(),
            ...$overrides,
        ]);
    }

    protected function expoChannel(): Channel
    {
        return $this->workspace->channels()->create(['type' => 'push', 'driver' => 'expo', 'name' => 'Expo', 'is_default' => true, 'credentials' => []]);
    }

    public function test_a_tap_counts_once_as_the_push_open_and_click(): void
    {
        $person = $this->person('user-1');
        $message = $this->push($person);
        $opens = app(PushOpens::class);

        $this->assertTrue($opens->record($this->workspace, $message->id, 'user-1'));
        $message->refresh();
        $this->assertNotNull($message->opened_at);
        $this->assertEquals($message->opened_at, $message->clicked_at, 'a tap is the open and the click');

        $first = $message->opened_at;
        $this->travel(10)->minutes();
        $this->assertFalse($opens->record($this->workspace, $message->id, 'user-1'), 'a second tap is not a new open');
        $this->assertEquals($first, $message->fresh()->opened_at);
    }

    public function test_only_the_persons_own_push_counts(): void
    {
        $mine = $this->push($this->person('user-1'));
        $theirs = $this->push($this->person('user-2'));
        $email = $this->push(Person::query()->where('external_id', 'user-1')->sole(), ['channel' => 'email', 'to_address' => 'a@example.com']);
        [$other] = $this->makeWorkspace();
        $opens = app(PushOpens::class);

        $this->assertNull($opens->record($this->workspace, $theirs->id, 'user-1'), 'someone else\'s push');
        $this->assertNull($opens->record($this->workspace, $email->id, 'user-1'), 'an email is not a push');
        $this->assertNull($opens->record($other, $mine->id, 'user-1'), 'another workspace\'s message');
        $this->assertNull($opens->record($this->workspace, 999999, 'user-1'));
        $this->assertSame(0, Message::query()->whereNotNull('opened_at')->count());

        // A trusted caller that has no person to check against.
        $this->assertTrue($opens->record($this->workspace, $theirs->id));
    }

    public function test_a_late_report_keeps_its_time_but_never_lands_before_the_send_or_in_the_future(): void
    {
        $person = $this->person('user-1');
        $opens = app(PushOpens::class);
        $sentAt = now()->subHours(3)->startOfSecond();

        $late = $this->push($person, ['sent_at' => $sentAt]);
        $opens->record($this->workspace, $late->id, 'user-1', $sentAt->copy()->addMinutes(20));
        $this->assertEquals($sentAt->copy()->addMinutes(20), $late->fresh()->opened_at);

        $early = $this->push($person, ['sent_at' => $sentAt]);
        $opens->record($this->workspace, $early->id, 'user-1', $sentAt->copy()->subDay());
        $this->assertEquals($sentAt, $early->fresh()->opened_at);

        $future = $this->push($person, ['sent_at' => $sentAt]);
        $opens->record($this->workspace, $future->id, 'user-1', now()->addDay());
        $this->assertTrue($future->fresh()->opened_at->lessThanOrEqualTo(now()));
    }

    public function test_the_app_reports_a_tap_through_the_client_api(): void
    {
        [$client] = ApiKey::issueClient($this->workspace, 'App');
        $message = $this->push($this->person('user-1'));
        $this->push($this->person('user-2'));
        $headers = fn (?string $person) => array_filter([
            'X-TE-Key' => $client->public_key,
            'X-TE-Person' => $person,
            'X-TE-Identity' => $person ? $client->identityTokenFor($person) : null,
        ]);

        $this->postJson('/api/v1/client/push-opens', ['message_id' => $message->id], $headers(null))->assertUnauthorized();
        $this->postJson('/api/v1/client/push-opens', ['message_id' => 'abc'], $headers('user-1'))->assertUnprocessable()->assertJsonValidationErrors('message_id');
        $this->postJson('/api/v1/client/push-opens', ['message_id' => $message->id], $headers('user-2'))
            ->assertStatus(202)->assertJson(['counted' => false]);
        $this->assertNull($message->fresh()->opened_at);

        $this->postJson('/api/v1/client/push-opens', ['message_id' => $message->id], $headers('user-1'))
            ->assertStatus(202)->assertJson(['counted' => true]);
        $this->assertNotNull($message->fresh()->opened_at);
    }

    public function test_a_push_ab_test_leads_on_opens_and_the_report_compares_its_versions(): void
    {
        $segment = $this->workspace->segments()->create(['name' => 'Everyone', 'type' => Segment::TYPE_MANUAL]);
        for ($i = 1; $i <= 60; $i++) {
            $segment->people()->attach($this->person("user-{$i}")->id, ['source' => 'api', 'added_at' => now()]);
        }
        $template = $this->workspace->templates()->create(['channel' => 'push', 'name' => 'Check-in', 'subject' => 'How are you doing?', 'body' => 'Take a minute for yourself.']);
        $channel = $this->expoChannel();

        $this->post('/app/broadcasts', ['name' => 'December check-in', 'channel' => 'push', 'segment_id' => $segment->id, 'template_id' => $template->id, 'channel_id' => $channel->id], $this->headers);
        $broadcast = Broadcast::query()->latest('id')->firstOrFail();
        $broadcast->update(['no_goal' => true]);
        $this->put("/app/broadcasts/{$broadcast->id}", [
            'channel' => 'push', 'name' => $broadcast->name, 'subject' => $broadcast->subject, 'body' => $broadcast->body,
            'variants' => [['weight' => 50], ['weight' => 50, 'subject' => 'A minute for you?']],
        ], $this->headers)->assertSessionHasNoErrors();
        $this->assertSame('opened', $broadcast->fresh()->abMetric(), 'push tests lead on opens by default');
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers);
        // More than 20 people on a sync queue: the tick finishes the send.
        $this->artisan('engage:tick')->assertSuccessful();
        $broadcast->refresh();
        $this->assertSame(60, Message::query()->where('status', 'sent')->count());

        $opens = app(PushOpens::class);
        $tap = fn (string $variant, int $count) => $broadcast->recipients()->with('message.person')->where('variant', $variant)->take($count)->get()
            ->each(fn ($recipient) => $opens->record($this->workspace, $recipient->message_id, $recipient->message->person->external_id));
        $tap('A', 3);
        $tap('B', 15);

        $results = app(BroadcastVariants::class)->results($broadcast->fresh());
        $this->assertSame('opened', $results['metric']);
        $this->assertSame('B', $results['leading']);

        $this->get('/app/analytics/push-opens', $this->headers)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('PushOpens')
                ->where('days', 30)
                ->where('totals.sent.current', 60)
                ->where('totals.opened.current', 18)
                ->where('totals.open_rate.current', 30)
                ->where('totals.median_minutes_to_open', 0)
                ->has('series.sent', 30)
                ->has('timing', 6)
                ->where('timing.0.value', 18)
                ->has('ab_tests', 1)
                ->where('ab_tests.0.name', 'December check-in')
                ->where('ab_tests.0.source', 'broadcast')
                ->where('ab_tests.0.leading', 'B')
                ->where('ab_tests.0.verdict', 'clear')
                ->where('ab_tests.0.versions.0.title', 'How are you doing?')
                ->where('ab_tests.0.versions.0.open_rate', 10)
                ->where('ab_tests.0.versions.1.title', 'A minute for you?')
                ->where('ab_tests.0.versions.1.open_rate', 50)
                ->has('pushes', 1)
                ->where('pushes.0.ab_test', true)
                ->where('pushes.0.path', 'broadcasts/'.$broadcast->id)
                ->where('tracking_started_in_window', true)
            );
    }

    public function test_journey_push_steps_and_their_ab_versions_are_reported(): void
    {
        $event = Event::create(['workspace_id' => $this->workspace->id, 'name' => 'signed_up', 'first_seen_at' => now()]);
        $automation = $this->workspace->automations()->create(['name' => 'Welcome', 'trigger_event_id' => $event->id, 'reentry_policy' => Automation::REENTRY_EVERY_TIME]);
        $channel = $this->expoChannel();
        $a = $this->workspace->templates()->create(['channel' => 'push', 'name' => 'Welcome A', 'subject' => 'Welcome in', 'body' => 'A']);
        $b = $this->workspace->templates()->create(['channel' => 'push', 'name' => 'Welcome B', 'subject' => 'Glad you are here', 'body' => 'B']);
        $nudge = $this->workspace->templates()->create(['channel' => 'push', 'name' => 'Day 2 nudge', 'subject' => 'Ready when you are', 'body' => 'C']);
        $this->put("/app/automations/{$automation->id}/publish", ['steps' => [
            ['type' => 'split', 'variants' => [
                ['key' => 'A', 'weight' => 50, 'type' => 'push', 'template_id' => $a->id, 'channel_id' => $channel->id],
                ['key' => 'B', 'weight' => 50, 'type' => 'push', 'template_id' => $b->id, 'channel_id' => $channel->id],
            ]],
            ['type' => 'send_push', 'template_id' => $nudge->id, 'channel_id' => $channel->id],
        ]], $this->headers)->assertSessionHasNoErrors();

        for ($i = 1; $i <= 8; $i++) {
            $this->person("user-{$i}");
            $this->postJson('/api/v1/events', ['name' => 'signed_up', 'person_id' => "user-{$i}"], $this->headers)->assertAccepted();
        }
        $this->assertSame(16, Message::query()->where('status', 'sent')->count());
        $nudged = Message::query()->where('template_id', $nudge->id)->with('person')->first();
        app(PushOpens::class)->record($this->workspace, $nudged->id, $nudged->person->external_id);

        $report = $this->get('/app/analytics/push-opens?days=7', $this->headers)->assertOk()->viewData('page')['props'];

        $this->assertSame(7, $report['days']);
        $this->assertCount(1, $report['ab_tests']);
        $test = $report['ab_tests'][0];
        $this->assertSame(['journey', 'Welcome', 'window', 'too_early'], [$test['source'], $test['name'], $test['scope'], $test['verdict']]);
        $this->assertSame(['A', 'B'], array_column($test['versions'], 'key'));
        $this->assertSame(['Welcome in', 'Glad you are here'], array_column($test['versions'], 'title'));
        $this->assertSame(8, array_sum(array_column($test['versions'], 'sent')));

        $this->assertCount(2, $report['pushes']);
        $rows = collect($report['pushes'])->keyBy('detail');
        $this->assertSame([8, 1, 12.5], [$rows['Day 2 nudge']['sent'], $rows['Day 2 nudge']['opened'], $rows['Day 2 nudge']['open_rate']]);
        $this->assertTrue($rows['A/B test step']['ab_test']);
        $this->assertSame('automations/'.$automation->id, $rows['A/B test step']['path']);
    }

    public function test_the_report_says_when_nothing_has_been_tracked_and_stays_in_its_workspace(): void
    {
        $this->push($this->person('user-1'));
        [$other, $otherKey] = $this->makeWorkspace();
        $stranger = Person::create(['workspace_id' => $other->id, 'external_id' => 'user-9']);
        $theirs = Message::create(['workspace_id' => $other->id, 'person_id' => $stranger->id, 'channel' => 'push', 'to_address' => 'x', 'status' => 'sent', 'sent_at' => now(), 'opened_at' => now()]);

        $this->get('/app/analytics/push-opens', $this->headers)
            ->assertInertia(fn (Assert $page) => $page
                ->where('tracking_since', null)
                ->where('totals.sent.current', 1)
                ->where('totals.opened.current', 0)
                ->where('totals.open_rate.current', 0)
                ->where('totals.median_minutes_to_open', null)
                ->where('ab_tests', [])
            );
        $this->get('/app/analytics/push-opens', $this->authHeaders($other, $otherKey))
            ->assertInertia(fn (Assert $page) => $page->where('totals.opened.current', 1)->where('pushes.0.name', 'Other pushes'));
        $this->assertNotNull($theirs->id);
        $this->get('/app/analytics/push-opens')->assertUnauthorized();
    }

    public function test_pushes_from_before_the_window_are_left_out_and_the_rate_compares_in_points(): void
    {
        $person = $this->person('user-1');
        $this->push($person, ['sent_at' => now()->subDays(40), 'opened_at' => now()->subDays(40)]);
        $this->push($person, ['sent_at' => now()->subDays(45)]);
        $this->push($person, ['sent_at' => now()->subDays(2)]);
        $this->push($person, ['sent_at' => now()->subDays(1), 'opened_at' => now()->subDays(1)->addMinutes(90)]);

        $totals = $this->get('/app/analytics/push-opens', $this->headers)->viewData('page')['props']['totals'];

        $this->assertSame([2, 2], [$totals['sent']['current'], $totals['sent']['previous']]);
        $this->assertSame(50.0, (float) $totals['open_rate']['current']);
        $this->assertSame(0.0, (float) $totals['open_rate']['delta'], '50% against 50% the window before');
        $this->assertSame(90, $totals['median_minutes_to_open']);
    }

    public function test_sms_tests_still_lead_on_clicks(): void
    {
        $broadcast = new Broadcast(['channel' => 'sms']);
        $this->assertSame('clicked', $broadcast->abMetric());
        $this->assertSame('opened', (new Broadcast(['channel' => 'push']))->abMetric());
        $this->assertSame('opened', (new Broadcast(['channel' => 'email']))->abMetric());
    }

    public function test_the_mcp_tool_reads_the_same_report(): void
    {
        $message = $this->push($this->person('user-1'));
        app(PushOpens::class)->record($this->workspace, $message->id, 'user-1');

        $data = $this->tool($this->key, 'get_push_opens', ['days' => 7]);

        $this->assertSame(7, $data['days']);
        $this->assertSame(1, $data['totals']['opened']['current']);
        $this->assertArrayNotHasKey('series', $data);
        $this->assertStringContainsString('analytics/push-opens', $data['url']);
        $this->assertCount(7, $this->tool($this->key, 'get_push_opens', ['days' => 7, 'include_series' => true])['series']['opened']);
    }

    public function test_a_provider_reported_push_click_is_its_open(): void
    {
        $channel = $this->workspace->channels()->create(['type' => 'push', 'driver' => 'onesignal', 'name' => 'OneSignal', 'credentials' => ['webhook_token' => 'token']]);
        $message = $this->push($this->person('user-1'), ['provider_message_id' => 'os-1']);

        $this->postJson("/api/v1/webhooks/onesignal/{$channel->id}", [
            'event' => ['id' => 'evt-1', 'kind' => 'notification.clicked'],
            'message' => ['id' => 'os-1'],
        ], ['Authorization' => 'Bearer token'])->assertAccepted();

        $message->refresh();
        $this->assertNotNull($message->clicked_at);
        $this->assertNotNull($message->opened_at, 'tapping a push is opening it');
    }
}
