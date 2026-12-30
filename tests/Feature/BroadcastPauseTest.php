<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Engine\Channels\EmailChannel;
use TriggerEngage\Server\Engine\Channels\PushChannel;
use TriggerEngage\Server\Engine\Channels\SmsChannel;
use TriggerEngage\Server\Jobs\SendBroadcastRecipient;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\EmailLinks;

/**
 * A large broadcast goes out over hours. Pausing stops it for everyone it has
 * not reached; unpausing carries on with them and nobody else.
 */
class BroadcastPauseTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    protected Workspace $workspace;

    /** @var array<string, string> */
    protected array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        [$this->workspace, $key] = $this->makeWorkspace();
        $this->headers = $this->authHeaders($this->workspace, $key);
    }

    public function test_a_paused_broadcast_stops_and_unpausing_reaches_everyone_else_once(): void
    {
        config(['trigger-engage-server.broadcasts.per_tick' => 10]);
        $broadcast = $this->send(35);
        $this->tick();
        $this->assertSame(['queued' => 25, 'sent' => 10], $this->statuses($broadcast));

        $this->pause($broadcast)->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Paused. 25 people haven't got it yet, and they won't until you unpause it.");
        $this->tick(3);
        $this->assertSame('paused', $broadcast->refresh()->status);
        $this->assertNotNull($broadcast->paused_at);
        $this->assertSame(['queued' => 25, 'sent' => 10], $this->statuses($broadcast));

        $this->unpause($broadcast)->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Unpaused. It's going out to the 25 people who haven't got it yet.");
        $this->assertSame('sending', $broadcast->refresh()->status);
        $this->assertNull($broadcast->paused_at);
        $this->tick(3);

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(['sent' => 35], $this->statuses($broadcast));
        $this->assertSame(35, Message::query()->count());
        $this->assertSame(35, Message::query()->distinct()->count('person_id'), 'Nobody got it twice.');
    }

    public function test_pausing_takes_effect_in_the_middle_of_a_tick(): void
    {
        $broadcast = $this->send(25);
        // Someone presses Pause while the third message is being sent.
        Message::created(function () use ($broadcast): void {
            if (Message::query()->count() === 3) {
                app(BroadcastSender::class)->pause($broadcast);
            }
        });

        $this->tick();

        $this->assertSame('paused', $broadcast->refresh()->status);
        $this->assertSame(['queued' => 22, 'sent' => 3], $this->statuses($broadcast), 'The one in flight goes; the rest wait.');
    }

    /**
     * The tick gives up on a send that has not moved for a day. A pause of
     * three days looks the same unless the clock restarts on unpausing.
     */
    public function test_a_pause_longer_than_the_give_up_window_is_not_a_stall(): void
    {
        $broadcast = $this->send(25);
        $this->pause($broadcast);
        $this->travel(3)->days();
        $this->tick();
        $this->assertSame(['queued' => 25], $this->statuses($broadcast), 'Nobody is given up on while it is paused.');

        $this->unpause($broadcast);
        $this->tick();
        $this->assertSame(['sent' => 25], $this->statuses($broadcast));
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    /**
     * Before there was a Pause button, the way to stop a broadcast was to set
     * its status in the database, which records no time.
     */
    public function test_a_broadcast_paused_in_the_database_can_be_unpaused(): void
    {
        config(['trigger-engage-server.broadcasts.per_tick' => 10]);
        $broadcast = $this->send(35);
        $this->tick();
        Broadcast::query()->toBase()->where('id', $broadcast->id)->update(['status' => 'paused']);
        $this->travel(4)->days();
        $this->tick(2);
        $this->assertSame(['queued' => 25, 'sent' => 10], $this->statuses($broadcast));

        $this->withHeaders($this->headers)->get("/app/broadcasts/{$broadcast->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('broadcast.status', 'paused')->where('broadcast.paused_at', null));

        $this->unpause($broadcast)->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Unpaused. It's going out to the 25 people who haven't got it yet.");
        $this->assertSame(0, $broadcast->refresh()->paused_seconds);
        $this->tick(3);

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(['sent' => 35], $this->statuses($broadcast));
        $this->assertSame(35, Message::query()->distinct()->count('person_id'));
    }

    public function test_a_send_that_stalls_after_it_was_unpaused_is_still_given_up_on(): void
    {
        $broadcast = $this->send(25);
        $this->pause($broadcast);
        $this->travel(3)->days();
        $this->unpause($broadcast);

        $this->travel(25)->hours();
        $this->tick();

        $this->assertSame(['failed' => 25], $this->statuses($broadcast));
        $this->assertStringContainsString('stalled for over 24 hours', $broadcast->recipients()->first()->error);
    }

    public function test_on_a_worker_queue_unpausing_dispatches_everyone_still_waiting(): void
    {
        config(['queue.default' => 'database']);
        Bus::fake([SendBroadcastRecipient::class]);
        $broadcast = $this->send(4);
        Bus::assertDispatchedTimes(SendBroadcastRecipient::class, 4);
        $ids = $broadcast->recipients()->pluck('id');

        (new SendBroadcastRecipient($ids[0]))->handle(...$this->channels());
        $this->pause($broadcast);
        // The queue still holds the other three; they run and do nothing.
        $ids->slice(1)->each(fn ($id) => (new SendBroadcastRecipient($id))->handle(...$this->channels()));
        $this->assertSame(['queued' => 3, 'sent' => 1], $this->statuses($broadcast));

        $this->unpause($broadcast);
        Bus::assertDispatchedTimes(SendBroadcastRecipient::class, 7);
        $ids->slice(1)->each(fn ($id) => (new SendBroadcastRecipient($id))->handle(...$this->channels()));
        // And once more, as if an old job had survived the pause too.
        $ids->each(fn ($id) => (new SendBroadcastRecipient($id))->handle(...$this->channels()));

        $this->assertSame(['sent' => 4], $this->statuses($broadcast));
        $this->assertSame(4, Message::query()->count());
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    public function test_a_retry_that_arrives_while_paused_gives_its_recipient_back(): void
    {
        $broadcast = $this->makeBroadcast('sending');
        $recipient = $broadcast->recipients()->create(['person_id' => $this->makePeople(1)->sole()->id, 'status' => 'sending']);
        $this->pause($broadcast);

        $job = (new SendBroadcastRecipient($recipient->id))->withFakeQueueInteractions();
        $job->job->attempts = 2;
        $job->handle(...$this->channels());
        $this->assertSame('queued', $recipient->refresh()->status);

        $this->unpause($broadcast);
        $this->assertSame('sent', $recipient->refresh()->status);
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    public function test_a_broadcast_paused_during_its_last_message_completes(): void
    {
        $broadcast = $this->makeBroadcast('draft');
        $this->makePeople(3);
        Message::created(function () use ($broadcast): void {
            if (Message::query()->count() === 3) {
                app(BroadcastSender::class)->pause($broadcast);
            }
        });

        app(BroadcastSender::class)->send($broadcast);

        $broadcast->refresh();
        $this->assertSame(['sent' => 3], $this->statuses($broadcast));
        $this->assertSame('completed', $broadcast->status);
        $this->assertNull($broadcast->paused_at);
    }

    public function test_a_send_cut_off_just_before_the_pause_does_not_leave_it_paused_with_nobody_waiting(): void
    {
        $broadcast = $this->makeBroadcast('sending');
        $recipient = $broadcast->recipients()->create(['person_id' => $this->makePeople(1)->sole()->id, 'status' => 'sending']);
        $this->pause($broadcast);

        $this->travel(20)->minutes();
        $this->tick();

        $this->assertSame(BroadcastSender::CUT_OFF_ERROR, $recipient->refresh()->error);
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    public function test_pausing_holds_an_ab_winner_and_the_wait_carries_on_after(): void
    {
        config(['trigger-engage-server.broadcasts.sync_inline_max' => 500]);
        $broadcast = $this->sendAbTest(winnerAfterHours: 4, people: 70, percent: 86);
        $this->assertSame(['held' => 10, 'sent' => 60], $this->statuses($broadcast));
        $broadcast->recipients()->with('message')->where('variant', 'A')->get()->each(fn ($recipient) => $recipient->message->update(['delivered_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()]));
        $finished = $broadcast->refresh()->completed_at;

        $this->travel(3)->hours();
        $this->pause($broadcast)->assertSessionHas('success', 'Paused. Nothing else goes out until you unpause it.');
        $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)
            ->assertInertia(fn (Assert $page) => $page->where('abTest.test_group.auto_due_at', null)->where('broadcast.status', 'paused'));

        $this->travel(10)->hours();
        $this->tick();
        $this->assertSame(['held' => 10, 'sent' => 60], $this->statuses($broadcast), 'Due while paused, so not sent.');

        // Three of the four hours had passed, so there is one left.
        $this->unpause($broadcast)->assertSessionHas('success', 'Unpaused.');
        $broadcast->refresh();
        $this->assertSame('completed', $broadcast->status);
        $this->assertTrue($finished->equalTo($broadcast->completed_at));
        $this->assertSame(10 * 3600, $broadcast->paused_seconds);
        $this->assertTrue(now()->addHour()->equalTo($broadcast->winnerDueAt()));
        $this->travel(59)->minutes();
        $this->tick();
        $this->assertSame(10, $this->statuses($broadcast)['held']);

        $this->travel(2)->minutes();
        $this->tick();
        $this->assertSame('A', $broadcast->refresh()->ab_winner);
        $this->assertSame(['sent' => 70], $this->statuses($broadcast));
    }

    public function test_a_test_group_that_finishes_while_paused_does_not_release_the_winner(): void
    {
        config(['queue.default' => 'database']);
        Bus::fake([SendBroadcastRecipient::class]);
        $broadcast = $this->sendAbTest(winnerAfterHours: 1);
        [$first, $last] = $broadcast->recipients()->where('status', 'queued')->pluck('id')->all();
        (new SendBroadcastRecipient($first))->handle(...$this->channels());

        Message::created(fn () => app(BroadcastSender::class)->pause($broadcast));
        (new SendBroadcastRecipient($last))->handle(...$this->channels());

        $this->assertSame(['held' => 8, 'sent' => 2], $this->statuses($broadcast));
        $this->assertSame('paused', $broadcast->refresh()->status, 'Completed is what the tick sends winners from.');
    }

    public function test_a_paused_broadcast_refuses_a_winner_and_a_retry(): void
    {
        $test = $this->sendAbTest(winnerAfterHours: 4);
        $this->pause($test);
        $this->post("/app/broadcasts/{$test->id}/send-winner", ['variant' => 'A'], $this->headers)
            ->assertSessionHasErrors(['broadcast' => 'This broadcast is paused. Unpause it before you send the winner.']);
        $this->assertSame(8, $this->statuses($test)['held']);

        $test->recipients()->where('status', 'sent')->update(['status' => 'failed']);
        $this->post("/app/broadcasts/{$test->id}/retry-failed", [], $this->headers)
            ->assertSessionHasErrors(['broadcast' => 'This broadcast is paused. Unpause it and let it finish, then retry.']);
        $this->assertSame('paused', $test->refresh()->status);
    }

    public function test_only_a_broadcast_with_something_to_stop_can_be_paused(): void
    {
        $nothing = "This broadcast isn't going out right now, so there is nothing to pause.";
        $draft = $this->makeBroadcast('draft');
        $this->pause($draft)->assertSessionHasErrors(['broadcast' => $nothing]);
        $this->unpause($draft)->assertSessionHasErrors(['broadcast' => "This broadcast isn't paused."]);
        $this->assertSame('draft', $draft->refresh()->status);

        $done = $this->makeBroadcast('completed');
        $this->pause($done)->assertSessionHasErrors(['broadcast' => $nothing]);

        // Held for a person to pick, so nothing would go out on its own.
        $byHand = $this->sendAbTest(winnerAfterHours: null);
        $this->pause($byHand)->assertSessionHasErrors(['broadcast' => $nothing]);

        $sending = $this->makeBroadcast('sending');
        $this->pause($sending)->assertSessionHasNoErrors();
        $this->pause($sending)->assertSessionHasErrors(['broadcast' => 'This broadcast is already paused.']);
        $this->unpause($sending)->assertSessionHasNoErrors();
        $this->unpause($sending)->assertSessionHasErrors(['broadcast' => "This broadcast isn't paused."]);
    }

    public function test_another_workspace_cannot_pause_or_unpause_it(): void
    {
        $broadcast = $this->makeBroadcast('sending');
        [$other, $key] = $this->makeWorkspace();
        $headers = $this->authHeaders($other, $key);

        $this->post("/app/broadcasts/{$broadcast->id}/pause", [], $headers)->assertNotFound();
        $this->assertSame('sending', $broadcast->refresh()->status);
        $this->pause($broadcast);
        $this->post("/app/broadcasts/{$broadcast->id}/unpause", [], $headers)->assertNotFound();
        $this->assertSame('paused', $broadcast->refresh()->status);
    }

    public function test_an_email_broadcast_stays_paused_while_its_links_would_only_open_on_the_server(): void
    {
        $broadcast = $this->send(25);
        $this->pause($broadcast);
        config(['trigger-engage-server.links.allow_local' => false, 'app.url' => 'api.example.com']);

        $this->post("https://engage.example.com/app/broadcasts/{$broadcast->id}/unpause", [], $this->headers)->assertSessionHasErrors('broadcast');

        $this->assertSame('paused', $broadcast->refresh()->status);
        $this->assertSame(['queued' => 25], $this->statuses($broadcast));
    }

    public function test_the_list_and_the_report_say_what_is_waiting(): void
    {
        config(['trigger-engage-server.broadcasts.per_tick' => 10]);
        $broadcast = $this->send(25);
        $this->tick();
        $report = fn (string $status, bool $canPause) => $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)
            ->assertInertia(fn (Assert $page) => $page
                ->where('broadcast.status', $status)
                ->where('broadcast.can_pause', $canPause)
                ->where('counts.queued', 15));
        $report('sending', true);

        $this->pause($broadcast);
        $report('paused', false);
        $this->get('/app/broadcasts', $this->headers)
            ->assertInertia(fn (Assert $page) => $page->where('broadcasts.0.status', 'paused')->where('broadcasts.0.queued_count', 15));
    }

    /** Mytherapist.ng makes now() immutable, which has broken the tick before. */
    public function test_it_works_on_a_host_that_uses_immutable_dates(): void
    {
        Date::use(CarbonImmutable::class);

        try {
            $broadcast = $this->send(25);
            $this->pause($broadcast)->assertSessionHasNoErrors();
            $this->travel(2)->days();
            $this->unpause($broadcast)->assertSessionHasNoErrors();
            $this->tick();
            $this->assertSame('completed', $broadcast->refresh()->status);
            $this->assertSame(['sent' => 25], $this->statuses($broadcast));

            $test = $this->sendAbTest(winnerAfterHours: 4);
            $this->pause($test);
            $this->travel(1)->hours();
            $this->unpause($test);
            $this->assertTrue(now()->addHours(4)->equalTo($test->refresh()->winnerDueAt()));
        } finally {
            Date::use(Carbon::class);
        }
    }

    /** A host pulls the code first and migrates after; sends carry on in between. */
    public function test_broadcasts_still_finish_before_the_migration_has_run(): void
    {
        Schema::table('broadcasts', fn ($table) => $table->dropColumn(['paused_at', 'unpaused_at', 'paused_seconds']));

        $broadcast = $this->send(25);
        $this->tick();

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(['sent' => 25], $this->statuses($broadcast));
    }

    protected function pause(Broadcast $broadcast)
    {
        return $this->post("/app/broadcasts/{$broadcast->id}/pause", [], $this->headers)->assertRedirect();
    }

    protected function unpause(Broadcast $broadcast)
    {
        return $this->post("/app/broadcasts/{$broadcast->id}/unpause", [], $this->headers)->assertRedirect();
    }

    protected function tick(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->artisan('engage:tick')->assertSuccessful();
        }
    }

    /** Send to a new audience. Over 20 people on the sync queue, engage:tick does the sending. */
    protected function send(int $people): Broadcast
    {
        $this->makePeople($people);
        $broadcast = $this->makeBroadcast('draft');
        app(BroadcastSender::class)->send($broadcast);

        return $broadcast->refresh();
    }

    /** Ten people unless told otherwise: one each on A and B, eight held for the winner. */
    protected function sendAbTest(?int $winnerAfterHours, int $people = 10, int $percent = 20): Broadcast
    {
        $segment = $this->workspace->segments()->create(['name' => 'Test '.uniqid(), 'type' => Segment::TYPE_MANUAL]);
        $segment->people()->attach($this->makePeople($people)->pluck('id'), ['source' => 'api', 'added_at' => now()]);
        $broadcast = $this->makeBroadcast('draft', $segment);
        $broadcast->update(['ab_metric' => 'opened', 'ab_test_percent' => $percent, 'ab_winner_after_hours' => $winnerAfterHours]);
        $broadcast->variants()->createMany([['key' => 'A', 'weight' => 50], ['key' => 'B', 'weight' => 50, 'subject' => 'Other']]);
        app(BroadcastSender::class)->send($broadcast);

        return $broadcast->refresh();
    }

    protected function makeBroadcast(string $status, ?Segment $segment = null): Broadcast
    {
        return $this->workspace->broadcasts()->create([
            'no_goal' => true,
            'name' => 'Town hall',
            'channel' => 'email',
            'segment_id' => ($segment ?? $this->workspace->segments()->where('type', Segment::TYPE_ALL)->sole())->id,
            'template_id' => $this->makeEmailTemplate($this->workspace)->id,
            'channel_id' => $this->makeLogEmailChannel($this->workspace)->id,
            'status' => $status,
            'subject' => 'Town hall',
            'body' => '<p>Hello</p>',
            'started_at' => $status === 'draft' ? null : now(),
        ]);
    }

    /** @return Collection<int, Person> */
    protected function makePeople(int $count): Collection
    {
        return collect(range(1, $count))->map(fn () => Person::create([
            'workspace_id' => $this->workspace->id,
            'external_id' => $id = uniqid('person-'),
            'email' => "{$id}@example.com",
        ]));
    }

    /** @return array<string, int> status => count */
    protected function statuses(Broadcast $broadcast): array
    {
        return BroadcastRecipient::query()->where('broadcast_id', $broadcast->id)->toBase()
            ->selectRaw('status, count(*) as total')->groupBy('status')->orderBy('status')
            ->pluck('total', 'status')->map(fn ($total) => (int) $total)->all();
    }

    /** What the container hands SendBroadcastRecipient::handle(). */
    protected function channels(): array
    {
        return array_map(fn (string $class) => app($class), [
            EmailChannel::class,
            SmsChannel::class,
            PushChannel::class,
            EmailLinks::class,
        ]);
    }
}
