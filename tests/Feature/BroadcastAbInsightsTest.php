<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkspaces;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;
use TriggerEngage\Server\Mail\TemplatedMail;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Event;
use TriggerEngage\Server\Models\EventOccurrence;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastVariants;

/**
 * Goals, confidence, unsubscribes, test sends, the per-version message list,
 * push titles and the MCP tools around broadcast A/B tests.
 */
class BroadcastAbInsightsTest extends TestCase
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
    }

    protected function makeDraft(int $people, string $channel = 'email'): Broadcast
    {
        $segment = $this->workspace->segments()->create(['name' => 'List '.$channel, 'type' => Segment::TYPE_MANUAL]);
        for ($i = 1; $i <= $people; $i++) {
            $person = Person::create(['workspace_id' => $this->workspace->id, 'external_id' => "{$channel}-{$i}", 'email' => "p{$i}@example.com", 'phone' => '+23480000000'.$i, 'attributes' => ['first_name' => "P{$i}"]]);
            $segment->people()->attach($person->id, ['source' => 'api', 'added_at' => now()]);
        }

        if ($channel === 'email') {
            $template = $this->makeEmailTemplate($this->workspace, 'Subject A', '<p>Body A</p>');
            $delivery = $this->makeLogEmailChannel($this->workspace);
        } else {
            $template = $this->workspace->templates()->create(['channel' => $channel, 'name' => 'Push', 'subject' => 'Title A', 'body' => 'Body A']);
            $delivery = $this->workspace->channels()->create(['type' => $channel, 'driver' => 'log', 'name' => 'Push log', 'is_default' => true]);
        }

        $this->post('/app/broadcasts', ['name' => 'Test '.$channel, 'channel' => $channel, 'segment_id' => $segment->id, 'template_id' => $template->id, 'channel_id' => $delivery->id], $this->headers);

        $broadcast = $this->workspace->broadcasts()->latest('id')->first();
        $broadcast->update(['no_goal' => true]);

        return $broadcast;
    }

    protected function save(Broadcast $broadcast, array $extra = [])
    {
        return $this->put("/app/broadcasts/{$broadcast->id}", [
            'channel' => $broadcast->channel, 'name' => $broadcast->name, 'subject' => $broadcast->subject,
            'body' => $broadcast->body, 'layout' => 'mytherapist', ...$extra,
        ], $this->headers);
    }

    protected function occur(Event $event, Person $person, $at): void
    {
        EventOccurrence::create(['workspace_id' => $this->workspace->id, 'event_id' => $event->id, 'person_id' => $person->id, 'occurred_at' => $at]);
    }

    public function test_a_goal_counts_conversions_per_version_inside_the_window_and_becomes_the_default_metric(): void
    {
        $booked = Event::create(['workspace_id' => $this->workspace->id, 'name' => 'session_booked', 'first_seen_at' => now()]);
        $broadcast = $this->makeDraft(4);
        $this->save($broadcast, [
            'variants' => [['weight' => 50], ['weight' => 50, 'subject' => 'Subject B']],
            'goal_event_id' => $booked->id, 'goal_window_days' => 3,
        ])->assertSessionHasNoErrors();
        $this->assertSame('converted', $broadcast->fresh()->abMetric());
        // Picking the leader by a goal that isn't there is refused.
        $this->save($broadcast->fresh(), ['goal_event_id' => null, 'ab_metric' => 'converted'])->assertSessionHasErrors('ab_metric');
        $this->assertSame($booked->id, $broadcast->fresh()->goal_event_id);

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers);
        $broadcast->refresh();
        $b = $broadcast->recipients()->where('variant', 'B')->with('person')->get();
        $a = $broadcast->recipients()->where('variant', 'A')->with('person')->first();

        $this->occur($booked, $b[0]->person, $broadcast->started_at->copy()->addDay());
        $this->occur($booked, $b[1]->person, $broadcast->started_at->copy()->addDays(2));
        $this->occur($booked, $a->person, $broadcast->started_at->copy()->addDays(5)); // after the window
        $this->occur($booked, $a->person, $broadcast->started_at->copy()->subDay());   // before the send

        $results = app(BroadcastVariants::class)->results($broadcast);
        $this->assertSame('converted', $results['metric']);
        $this->assertSame([0, 2], array_column($results['variants'], 'converted'));
        $this->assertSame('B', $results['leading']);
        $this->assertSame('too_early', $results['verdict'], 'Two people per version is far too few to call.');
        $this->assertSame('session_booked', $results['goal']['event']);

    }

    public function test_an_untested_broadcast_reports_its_goal_on_the_delivery_report(): void
    {
        $booked = Event::create(['workspace_id' => $this->workspace->id, 'name' => 'session_booked', 'first_seen_at' => now()]);
        $broadcast = $this->makeDraft(2);
        $this->save($broadcast, ['goal_event_id' => $booked->id, 'goal_window_days' => 7])->assertSessionHasNoErrors();
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers);
        $this->occur($booked, $broadcast->recipients()->first()->person, now()->addHour());

        $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)->assertInertia(fn (Assert $page) => $page
            ->where('abTest', null)
            ->where('goal.event', 'session_booked')
            ->where('goal.converted', 1)
            ->where('goal.sent', 2)
            ->where('goal.conversion_rate', 50)
        );
    }

    public function test_confidence_is_clear_for_a_big_gap_and_not_clear_for_a_small_one(): void
    {
        $broadcast = $this->makeDraft(120);
        $this->save($broadcast, ['variants' => [['weight' => 50], ['weight' => 50, 'subject' => 'B']], 'ab_metric' => 'opened']);
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers);
        // Too many to send inside the request on a sync queue: the tick sends them.
        config(['trigger-engage-server.broadcasts.per_tick' => 500]);
        $this->artisan('engage:tick')->assertSuccessful();
        $open = function (string $variant, int $count) use ($broadcast) {
            $broadcast->recipients()->where('variant', $variant)->with('message')->get()->take($count)
                ->each(fn ($recipient) => $recipient->message->update(['opened_at' => now(), 'human_opened_at' => now()]));
        };

        $open('A', 10);
        $open('B', 30);
        $clear = app(BroadcastVariants::class)->results($broadcast->fresh());
        $this->assertSame(['B', 'clear'], [$clear['leading'], $clear['verdict']]);
        $this->assertGreaterThanOrEqual(95, $clear['confidence']);

        $broadcast->recipients()->with('message')->get()->each(fn ($recipient) => $recipient->message->update(['opened_at' => null, 'human_opened_at' => null]));
        $open('A', 12);
        $open('B', 14);
        $close = app(BroadcastVariants::class)->results($broadcast->fresh());
        $this->assertSame(['B', 'not_clear'], [$close['leading'], $close['verdict']]);
        $this->assertLessThan(95, $close['confidence']);
    }

    public function test_unsubscribes_are_traced_to_the_message_and_counted_per_version(): void
    {
        $broadcast = $this->makeDraft(2);
        $this->save($broadcast, ['variants' => [['weight' => 50], ['weight' => 50, 'subject' => 'B']]]);
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers);
        $message = $broadcast->recipients()->where('variant', 'B')->with('message')->sole()->message;

        $this->post(URL::temporarySignedRoute('unsubscribe.destroy', now()->addDay(), ['message' => $message->id]), ['scope' => 'channel'])->assertRedirect();
        $this->assertNotNull($message->fresh()->unsubscribed_at);
        $this->assertSame([0, 1], array_column(app(BroadcastVariants::class)->results($broadcast->fresh())['variants'], 'unsubscribed'));

        $this->post(URL::temporarySignedRoute('unsubscribe.undo', now()->addDay(), ['message' => $message->id]), ['scope' => 'channel']);
        $this->assertNull($message->fresh()->unsubscribed_at, 'Changing their mind takes it off the count.');
    }

    public function test_a_test_send_emails_the_chosen_version_to_the_typed_address(): void
    {
        Mail::fake();
        $broadcast = $this->makeDraft(1);
        $this->save($broadcast, ['variants' => [['weight' => 50], ['weight' => 50, 'subject' => 'Subject B for {{ person.first_name }}']]]);

        $this->post("/app/broadcasts/{$broadcast->id}/test", ['email' => 'me@team.test', 'variant' => 'B'], $this->headers)->assertSessionHasNoErrors();
        Mail::assertSent(TemplatedMail::class, fn (TemplatedMail $mail) => $mail->hasTo('me@team.test') && str_starts_with($mail->renderedSubject, '[Test] Subject B for'));
        $this->assertSame(0, $broadcast->recipients()->count(), 'A test sends nothing to the audience.');

        $this->post("/app/broadcasts/{$broadcast->id}/test", ['email' => 'me@team.test', 'variant' => 'D'], $this->headers)->assertSessionHasErrors('test');
        $this->post("/app/broadcasts/{$broadcast->id}/test", ['email' => 'not-an-email'], $this->headers)->assertSessionHasErrors('email');
    }

    public function test_the_message_list_filters_to_one_version(): void
    {
        $broadcast = $this->makeDraft(4);
        $this->save($broadcast, ['variants' => [['weight' => 25], ['weight' => 75, 'subject' => 'B']]]);
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers);

        $this->get("/app/messages?broadcast={$broadcast->id}&variant=B", $this->headers)->assertInertia(fn (Assert $page) => $page
            ->where('filters.variant', 'B')
            ->has('messages.data', 3)
        );
        $this->get('/app/messages?variant=B', $this->headers)->assertInertia(fn (Assert $page) => $page->where('filters.variant', null));
    }

    public function test_push_titles_show_in_the_preview(): void
    {
        $broadcast = $this->makeDraft(1, 'push');

        $this->get("/app/broadcasts/{$broadcast->id}/edit", $this->headers)->assertInertia(fn (Assert $page) => $page
            ->where('broadcast.subject', 'Title A')
            ->where('preview.html', fn (string $html) => str_contains($html, 'Title A') && str_contains($html, 'Body A'))
        );
    }

    public function test_mcp_can_set_versions_and_a_goal_and_test_one_version(): void
    {
        Mail::fake();
        config(['trigger-engage-server.mcp.writes' => true, 'trigger-engage-server.mcp.test_recipient' => 'me@team.test']);
        Event::create(['workspace_id' => $this->workspace->id, 'name' => 'session_booked', 'first_seen_at' => now()]);
        $broadcast = $this->makeDraft(2);

        $edited = $this->tool($this->key, 'update_broadcast_draft', [
            'broadcast_id' => $broadcast->id,
            'ab_test' => ['versions' => [['weight' => 60], ['weight' => 40, 'subject' => 'Subject B']]],
            'goal_event' => 'session_booked', 'goal_window_days' => 14,
        ]);
        $this->assertSame('converted', $edited['ab_test']['leader_by']);
        $this->assertSame(['A', 'B'], array_column($edited['ab_test']['versions'], 'key'));
        $this->assertSame(['event' => 'session_booked', 'window_days' => 14], $edited['goal']);

        $this->assertStringContainsString('Version B', $this->toolError($this->key, 'update_broadcast_draft', [
            'broadcast_id' => $broadcast->id, 'ab_test' => ['versions' => [['weight' => 50], ['weight' => 50, 'body' => '{% if %}']]],
        ]));
        $this->assertStringContainsString('needs a goal', $this->toolError($this->key, 'update_broadcast_draft', [
            'broadcast_id' => $broadcast->id, 'goal_event' => '', 'ab_test' => ['leader_by' => 'converted'],
        ]));
        $this->assertStringContainsString('No tracked event', $this->toolError($this->key, 'update_broadcast_draft', ['broadcast_id' => $broadcast->id, 'goal_event' => 'nope']));

        $sent = $this->tool($this->key, 'send_test', ['broadcast_id' => $broadcast->id, 'variant' => 'B']);
        $this->assertSame('[Test] Subject B', $sent['subject']);

        $got = $this->tool($this->key, 'get_broadcast', ['broadcast_id' => $broadcast->id]);
        $this->assertSame('session_booked', $got['goal']['event']);
    }
}
