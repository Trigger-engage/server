<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Events\BroadcastNeedsAttention;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastForecast;
use TriggerEngage\Server\Services\BroadcastSender;

/**
 * A broadcast can be left to go out by itself at a set time. engage:tick sends
 * it, and says so when it can't.
 */
class BroadcastScheduleTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    protected Workspace $workspace;

    /** @var array<string, string> */
    protected array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        // 10:00 in Lagos, an hour ahead of the clock the app stores times in.
        $this->travelTo('2026-12-31 09:00:00');
        [$this->workspace, $key] = $this->makeWorkspace('Africa/Lagos');
        $this->headers = $this->authHeaders($this->workspace, $key);
    }

    public function test_it_goes_out_at_the_chosen_time_on_the_workspaces_clock_and_only_once(): void
    {
        $broadcast = $this->draft(people: 2);

        $this->schedule($broadcast, '2027-01-01T09:00')->assertSessionHasNoErrors()
            ->assertRedirect("/app/broadcasts/{$broadcast->id}/edit")
            ->assertSessionHas('success', 'Scheduled. It will go out tomorrow at 9:00am.');
        $this->assertSame('scheduled', $broadcast->refresh()->status);
        $this->assertSame('2027-01-01 08:00:00', $broadcast->scheduled_at->format('Y-m-d H:i:s'), 'Stored in the app timezone.');

        $this->travelTo('2027-01-01 07:59:59');
        $this->tick();
        $this->assertSame('scheduled', $broadcast->refresh()->status);
        $this->assertSame(0, Message::query()->count());

        $this->travelTo('2027-01-01 08:00:00');
        $this->tick();
        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame('2027-01-01 08:00:00', $broadcast->started_at->format('Y-m-d H:i:s'));
        $this->assertSame(2, Message::query()->count());

        $this->travel(1)->minutes();
        $this->tick();
        $this->assertSame(2, Message::query()->count(), 'Nobody gets it twice.');
    }

    public function test_a_large_one_starts_in_the_same_run_that_finds_it_due(): void
    {
        config(['trigger-engage-server.broadcasts.per_tick' => 10]);
        $broadcast = $this->scheduled('2026-12-31T11:00', people: 25);

        $this->travelTo('2026-12-31 10:00:00');
        $this->tick();

        $this->assertSame('sending', $broadcast->refresh()->status);
        $this->assertSame(10, Message::query()->count());
    }

    public function test_sms_and_push_can_be_scheduled_too(): void
    {
        Http::fake([
            'https://termii.test/*' => Http::response(['message_id' => 'sms-1', 'code' => 'ok']),
            'https://exp.host/*' => Http::response(['data' => [['status' => 'ok', 'id' => 'ticket-1']]]),
        ]);
        foreach (['sms' => ['phone' => '+2348000000001'], 'push' => ['attributes' => ['expo_push_tokens' => ['ExponentPushToken[device-1]']]]] as $channel => $profile) {
            $person = Person::create(['workspace_id' => $this->workspace->id, 'external_id' => $channel, ...$profile]);
            $broadcast = $this->draft(channel: $channel, members: [$person]);
            $this->schedule($broadcast, '2026-12-31T11:00')->assertSessionHasNoErrors();

            $this->travelTo('2026-12-31 10:00:00');
            $this->tick();

            $this->assertNotNull($broadcast->refresh()->started_at, $channel);
            $this->assertSame('completed', $broadcast->status, $channel);
            $this->assertSame([$channel, 'sent', null], [Message::query()->sole()->channel, ...array_values($broadcast->recipients()->sole()->only('status', 'error'))]);
            Message::query()->delete();
            $this->travelTo('2026-12-31 09:00:00');
        }
    }

    public function test_it_goes_to_whoever_is_in_the_segment_when_it_goes_out(): void
    {
        $broadcast = $this->scheduled('2026-12-31T11:00', people: 1);
        $late = $this->person();
        $broadcast->segment->people()->attach($late->id, ['source' => 'api', 'added_at' => now()]);

        $this->travelTo('2026-12-31 10:00:00');
        $this->tick();

        $this->assertSame(2, $broadcast->recipients()->count());
        $this->assertTrue($broadcast->recipients()->where('person_id', $late->id)->exists());
    }

    public function test_the_time_can_be_moved(): void
    {
        $broadcast = $this->scheduled('2026-12-31T11:00');

        $this->schedule($broadcast, '2027-01-04T18:30')->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Time changed. It will go out on Monday, 4 January 2027 at 6:30pm.');

        $this->travelTo('2026-12-31 10:00:00');
        $this->tick();
        $this->assertSame('scheduled', $broadcast->refresh()->status, 'The old time no longer counts.');

        $this->travelTo('2027-01-04 17:30:00');
        $this->tick();
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    public function test_cancelling_makes_it_a_draft_again_and_nothing_goes_out(): void
    {
        $broadcast = $this->scheduled('2026-12-31T11:00');

        $this->cancel($broadcast)->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Cancelled. It won’t go out, and you can edit it again.');
        $this->assertSame('draft', $broadcast->refresh()->status);
        $this->assertNull($broadcast->scheduled_at);

        $this->travelTo('2026-12-31 10:00:00');
        $this->tick();
        $this->assertSame('draft', $broadcast->refresh()->status);
        $this->assertSame(0, Message::query()->count());

        $this->cancel($broadcast)->assertSessionHasErrors(['broadcast' => 'This broadcast is not scheduled, so there is nothing to cancel.']);
    }

    public function test_cancelling_or_moving_it_as_the_tick_picks_it_up_stops_it(): void
    {
        $sender = app(BroadcastSender::class);
        $this->travelTo('2026-12-31 09:00:00');
        $cancelled = $this->scheduled('2026-12-31T11:00');
        $moved = $this->scheduled('2026-12-31T11:00');
        $this->travelTo('2026-12-31 10:00:00');

        // The tick read them while they were due; the person got there first.
        $sender->cancelSchedule($cancelled);
        $this->assertSame(0, $sender->send($cancelled, onSchedule: true));
        $sender->schedule($moved, now()->addDay());
        $this->assertSame(0, $sender->send($moved, onSchedule: true));

        $this->assertSame(['draft', 'scheduled'], [$cancelled->refresh()->status, $moved->refresh()->status]);
        $this->assertSame(0, Message::query()->count());
    }

    public function test_it_can_be_sent_now_without_waiting(): void
    {
        $broadcast = $this->scheduled('2027-01-01T09:00', people: 1);

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers)->assertSessionHasNoErrors();
        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertNull($broadcast->scheduled_at);

        $this->travelTo('2027-01-01 08:00:00');
        $this->tick();
        $this->assertSame(1, Message::query()->count());
        $this->cancel($broadcast)->assertSessionHasErrors(['broadcast' => 'This broadcast has already started going out, so it is too late to cancel. You can pause it.']);
        $this->schedule($broadcast, '2027-01-02T09:00')->assertSessionHasErrors(['broadcast' => 'This broadcast has already been sent.']);
    }

    public function test_what_was_scheduled_is_what_goes_out(): void
    {
        $broadcast = $this->scheduled('2027-01-01T09:00');

        $this->put("/app/broadcasts/{$broadcast->id}", ['name' => 'Changed', 'channel' => 'email', 'subject' => 'Changed', 'body' => '<p>Changed</p>'], $this->headers)
            ->assertSessionHasErrors(['broadcast' => 'This broadcast is already scheduled. Cancel the schedule first, then you can edit the message.']);

        $this->assertSame('Town hall', $broadcast->refresh()->subject);
    }

    public function test_times_that_make_no_sense_are_refused(): void
    {
        $broadcast = $this->draft();
        $refused = fn (?string $at, string $why) => $this->schedule($broadcast, $at)->assertSessionHasErrors(['scheduled_at' => $why]);

        $refused(null, 'Choose a date and time.');
        $refused('2027-01-01', 'Choose a date and time.');
        $refused('next week', 'Choose a date and time.');
        // 09:30 UTC hasn't come yet, but 09:30 in Lagos has.
        $refused('2026-12-31T09:30', 'That time has already passed. Choose a later one.');
        $refused('2028-01-01T09:00', 'That is more than a year away. Check the date.');

        $broadcast->update(['deadline_at' => '2027-01-05 16:00:00']);
        $refused('2027-01-05T17:00', 'The deadline in this message is on Tuesday, 5 January 2027 at 5:00pm. Choose a time before that.');
        $this->schedule($broadcast, '2027-01-05T16:59')->assertSessionHasNoErrors();
    }

    public function test_the_goal_is_asked_for_when_scheduling_and_not_when_it_is_too_late(): void
    {
        $broadcast = $this->draft();
        $broadcast->update(['no_goal' => false]);

        $this->schedule($broadcast, '2027-01-01T09:00')->assertSessionHasErrors(['goal' => BroadcastSender::GOAL_NEEDED]);
        $this->assertSame('draft', $broadcast->refresh()->status);
    }

    public function test_one_with_nobody_to_send_to_goes_back_to_a_draft_and_the_team_is_told(): void
    {
        Event::fake([BroadcastNeedsAttention::class]);
        $broadcast = $this->scheduled('2026-12-31T11:00');
        $other = $this->scheduled('2026-12-31T11:00');
        $broadcast->segment->people()->detach();

        $this->travelTo('2026-12-31 10:00:00');
        $this->tick();

        $this->assertSame('draft', $broadcast->refresh()->status);
        $this->assertSame("There was nobody in “{$broadcast->segment->name}” at that time. Check the segment, then send it or choose another time.", $broadcast->schedule_error);
        $this->assertSame('completed', $other->refresh()->status, 'The others still go.');
        Event::assertDispatchedTimes(BroadcastNeedsAttention::class, 1);
        Event::assertDispatched(fn (BroadcastNeedsAttention $event) => $event->broadcast->is($broadcast) && $event->reason === 'not_sent' && $event->broadcast->schedule_error !== null);

        $this->get("/app/broadcasts/{$broadcast->id}/edit", $this->headers)->assertInertia(fn (Assert $page) => $page
            ->where('broadcast.status', 'draft')
            ->where('broadcast.scheduled_for', 'today at 11:00am')
            ->where('broadcast.schedule_error', $broadcast->schedule_error));

        // Scheduling it again clears the note.
        $this->schedule($broadcast, '2026-12-31T12:00')->assertSessionHasNoErrors();
        $this->assertNull($broadcast->refresh()->schedule_error);
    }

    public function test_one_found_long_after_its_time_is_not_sent_late(): void
    {
        Event::fake([BroadcastNeedsAttention::class]);
        $evening = $this->scheduled('2026-12-31T18:00');
        $recent = $this->scheduled('2026-12-31T20:30');

        // The scheduler was down until 9:30pm in Lagos.
        $this->travelTo('2026-12-31 20:30:00');
        $this->tick();

        $this->assertSame('draft', $evening->refresh()->status);
        $this->assertStringContainsString('was down at that time', $evening->schedule_error);
        $this->assertSame('completed', $recent->refresh()->status, 'An hour late still goes.');
        Event::assertDispatchedTimes(BroadcastNeedsAttention::class, 1);
    }

    public function test_one_whose_deadline_has_passed_is_not_sent(): void
    {
        $broadcast = $this->draft();
        $broadcast->update(['deadline_at' => now()->addMinutes(70)]);
        $this->schedule($broadcast, '2026-12-31T11:00')->assertSessionHasNoErrors();

        $this->travelTo('2026-12-31 10:15:00');
        $this->tick();

        $this->assertSame('draft', $broadcast->refresh()->status);
        $this->assertSame('The deadline in this message had already passed by then. Change the deadline, then send it or choose another time.', $broadcast->schedule_error);
        $this->assertSame(0, Message::query()->count());
    }

    public function test_the_forecast_counts_the_deadline_from_the_scheduled_time(): void
    {
        $broadcast = $this->draft();
        $broadcast->update(['best_hour' => true, 'deadline_at' => now()->addHours(30)]);
        $misses = fn () => app(BroadcastForecast::class)->for($broadcast->refresh())['misses_deadline'];

        $this->assertFalse($misses(), 'Sent now, the 24 hours it takes end in time.');
        $this->schedule($broadcast, '2026-12-31T22:00')->assertSessionHasNoErrors();
        $this->assertTrue($misses());
    }

    public function test_an_email_waits_while_emails_are_on_hold_and_goes_once_they_are_not(): void
    {
        $recovers = $this->scheduled('2026-12-31T11:00', people: 1);
        $this->travelTo('2026-12-31 10:00:00');
        config(['app.url' => 'http://localhost']);
        $this->app['env'] = 'production';
        $this->tick();
        $this->assertSame('scheduled', $recovers->refresh()->status);

        config(['app.url' => 'https://api.example.com']);
        url()->forceRootUrl('https://api.example.com');
        $this->travelTo('2026-12-31 10:20:00');
        $this->tick();
        $this->assertSame('completed', $recovers->refresh()->status);
    }

    public function test_a_scheduled_broadcast_shows_its_time_and_never_a_report(): void
    {
        $broadcast = $this->scheduled('2027-01-01T09:00', people: 1);

        $this->get('/app/broadcasts', $this->headers)->assertInertia(fn (Assert $page) => $page
            ->where('broadcasts.0.status', 'scheduled')
            ->where('broadcasts.0.scheduled_for', 'tomorrow at 9:00am'));
        $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)->assertRedirect("/app/broadcasts/{$broadcast->id}/edit");
        $this->get("/app/broadcasts/{$broadcast->id}/edit", $this->headers)->assertInertia(fn (Assert $page) => $page
            ->where('broadcast.editable', false)
            ->where('broadcast.can_schedule', true)
            ->where('broadcast.scheduled_at', '2027-01-01T09:00')
            ->where('broadcast.audience.sendable', 1));

        // Pages that offer sent broadcasts leave it out.
        $this->get('/app/messages', $this->headers)->assertInertia(fn (Assert $page) => $page->has('broadcasts', 0));
        $this->get('/app/segments', $this->headers)->assertInertia(fn (Assert $page) => $page->has('broadcastOptions', 0));
        $this->get('/app/broadcasts/compare', $this->headers)->assertInertia(fn (Assert $page) => $page->has('segments', 0));
    }

    public function test_another_workspaces_broadcast_cannot_be_scheduled_or_cancelled(): void
    {
        $broadcast = $this->scheduled('2027-01-01T09:00');
        [$other, $key] = $this->makeWorkspace();
        $this->headers = $this->authHeaders($other, $key);

        $this->schedule($broadcast, '2027-01-02T09:00')->assertNotFound();
        $this->cancel($broadcast)->assertNotFound();
        $this->assertSame('2027-01-01 08:00:00', $broadcast->refresh()->scheduled_at->format('Y-m-d H:i:s'));
    }

    public function test_it_works_on_a_host_that_makes_every_date_immutable(): void
    {
        Date::use(CarbonImmutable::class);
        $broadcast = $this->scheduled('2027-01-01T09:00');
        $this->assertSame('2027-01-01 08:00:00', $broadcast->scheduled_at->format('Y-m-d H:i:s'));

        $this->travelTo('2027-01-01 08:00:00');
        $this->tick();
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    public function test_a_host_that_has_not_migrated_yet_still_sends(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Dropping columns ends the test transaction on MySQL.');
        }

        Schema::table('broadcasts', fn ($table) => $table->dropColumn(['scheduled_at', 'schedule_error']));
        $broadcast = $this->draft();

        $this->get("/app/broadcasts/{$broadcast->id}/edit", $this->headers)->assertInertia(fn (Assert $page) => $page->where('broadcast.can_schedule', false));
        $this->get('/app/broadcasts', $this->headers)->assertOk();
        $this->schedule($broadcast, '2027-01-01T09:00')->assertSessionHasErrors('broadcast');
        $this->tick();
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers)->assertSessionHasNoErrors();
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    protected function schedule(Broadcast $broadcast, ?string $at)
    {
        return $this->post("/app/broadcasts/{$broadcast->id}/schedule", ['scheduled_at' => $at], $this->headers);
    }

    protected function cancel(Broadcast $broadcast)
    {
        return $this->delete("/app/broadcasts/{$broadcast->id}/schedule", [], $this->headers);
    }

    protected function tick(): void
    {
        $this->artisan('engage:tick')->assertSuccessful();
    }

    protected function scheduled(string $at, int $people = 1): Broadcast
    {
        $broadcast = $this->draft($people);
        $this->schedule($broadcast, $at)->assertSessionHasNoErrors();

        return $broadcast->refresh();
    }

    protected function person(): Person
    {
        return Person::create(['workspace_id' => $this->workspace->id, 'external_id' => $id = uniqid('person-'), 'email' => "{$id}@example.com"]);
    }

    /** @param  array<int, Person>|null  $members */
    protected function draft(int $people = 1, string $channel = 'email', ?array $members = null): Broadcast
    {
        $segment = $this->workspace->segments()->create(['name' => 'Segment '.uniqid(), 'type' => Segment::TYPE_MANUAL]);
        $members ??= array_map(fn () => $this->person(), range(1, $people));
        $segment->people()->attach(collect($members)->pluck('id'), ['source' => 'api', 'added_at' => now()]);

        return $this->workspace->broadcasts()->create([
            'no_goal' => true,
            'name' => 'Town hall',
            'channel' => $channel,
            'segment_id' => $segment->id,
            'template_id' => ($channel === 'email'
                ? $this->makeEmailTemplate($this->workspace)
                : $this->workspace->templates()->create(['name' => 'Short '.$channel, 'channel' => $channel, 'subject' => 'Town hall', 'body' => 'Hello']))->id,
            'channel_id' => ($channel === 'email'
                ? $this->makeLogEmailChannel($this->workspace)
                : $this->workspace->channels()->create([
                    'name' => ucfirst($channel), 'type' => $channel, 'driver' => $channel === 'sms' ? 'termii' : 'expo',
                    'credentials' => $channel === 'sms' ? ['api_key' => 'test', 'base_url' => 'https://termii.test', 'sender_id' => 'Test'] : [],
                ]))->id,
            'subject' => 'Town hall',
            'body' => $channel === 'email' ? '<p>Hello</p>' : 'Hello',
        ])->refresh();
    }
}
