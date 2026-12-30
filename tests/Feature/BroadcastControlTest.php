<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as Bus;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsBroadcasts;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;
use TriggerEngage\Server\Events\BroadcastDebriefed;
use TriggerEngage\Server\Events\BroadcastNeedsAttention;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Services\AudienceFatigue;
use TriggerEngage\Server\Services\BestHours;
use TriggerEngage\Server\Services\BroadcastAudiences;
use TriggerEngage\Server\Services\BroadcastBrakes;
use TriggerEngage\Server\Services\BroadcastDebrief;
use TriggerEngage\Server\Services\BroadcastForecast;
use TriggerEngage\Server\Services\BroadcastLeague;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\BroadcastSteering;

class BroadcastControlTest extends TestCase
{
    use BuildsBroadcasts, CallsMcp, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorkspace();
        config(['trigger-engage-server.broadcasts.sync_inline_max' => 1000, 'trigger-engage-server.broadcasts.per_tick' => 1000]);
    }

    protected function draft(array $extra = []): Broadcast
    {
        return $this->broadcast(['status' => 'draft', 'started_at' => null, 'completed_at' => null, 'forecast' => null, ...$extra]);
    }

    protected function send(Broadcast $broadcast): Broadcast
    {
        app(BroadcastSender::class)->send($broadcast);

        return $broadcast->refresh();
    }

    protected function save(Broadcast $broadcast, array $extra)
    {
        return $this->put("/app/broadcasts/{$broadcast->id}", [
            'channel' => 'email', 'name' => $broadcast->name, 'subject' => $broadcast->subject, 'body' => $broadcast->body, 'layout' => 'mytherapist', ...$extra,
        ], $this->headers);
    }

    /** @return array<string, int> */
    protected function statuses(Broadcast $broadcast): array
    {
        return $broadcast->recipients()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->orderBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();
    }

    protected function history(array $people, int $each, array $message = [], $at = null): void
    {
        foreach ($people as $person) {
            for ($i = 0; $i < $each; $i++) {
                Message::create(['workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'channel' => 'email', 'to_address' => $person->email, 'subject' => 'Older', 'status' => 'sent', 'sent_at' => $at ?? now()->subDays(2), ...$message]);
            }
        }
    }

    public function test_nothing_is_sent_until_someone_says_what_it_is_for(): void
    {
        $this->people(2);
        $broadcast = $this->draft(['no_goal' => false]);

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers)->assertSessionHasErrors('goal');
        $this->assertSame(['draft', 0], [$broadcast->refresh()->status, $broadcast->recipients()->count()]);
        $this->get('/app/broadcasts', $this->headers)->assertInertia(fn (Assert $page) => $page->where('broadcasts.0.needs_goal', true));

        $this->save($broadcast, ['no_goal' => true])->assertSessionHasNoErrors();
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers)->assertSessionHasNoErrors();
        $this->assertSame(['sent' => 2], $this->statuses($broadcast));
    }

    public function test_the_composer_keeps_the_new_settings_and_checks_them(): void
    {
        $this->workspace->update(['timezone' => 'Africa/Lagos']);
        $booked = $this->event('session_booked');
        $broadcast = $this->draft(['no_goal' => true]);

        $this->save($broadcast, ['holdout_percent' => 10])->assertSessionHasErrors('holdout_percent');
        $this->save($broadcast, ['deadline_at' => '2020-01-01T10:00'])->assertSessionHasErrors('deadline_at');
        $this->save($broadcast, ['holdout_percent' => 90, 'goal_event_id' => $booked->id])->assertSessionHasErrors('holdout_percent');

        $deadline = now()->addDays(3)->setTime(17, 0);
        $this->save($broadcast, ['goal_event_id' => $booked->id, 'holdout_percent' => 10, 'rest_tired' => true, 'best_hour' => true, 'deadline_at' => $deadline->format('Y-m-d\TH:i')])->assertSessionHasNoErrors();

        $broadcast->refresh();
        $this->assertFalse($broadcast->no_goal, 'A goal replaces "no goal".');
        $this->assertSame([10, true, true], [$broadcast->holdout_percent, $broadcast->rest_tired, $broadcast->best_hour]);
        $this->assertSame($deadline->copy()->subHour()->format('Y-m-d H:i'), $broadcast->deadline_at->format('Y-m-d H:i'), 'Typed in Lagos, kept in the app\'s own time.');
        $this->get("/app/broadcasts/{$broadcast->id}/edit", $this->headers)->assertInertia(fn (Assert $page) => $page
            ->where('broadcast.deadline_at', $deadline->format('Y-m-d\TH:i'))
            ->where('broadcast.holdout_percent', 10)
            ->missing('forecast'));
        $this->assertSame(0, $this->deferred("/app/broadcasts/{$broadcast->id}/edit", 'Broadcasts/Edit', 'forecast')['reach']);

        // Taking the goal away while people are still left out for it.
        $this->save($broadcast, ['goal_event_id' => null])->assertSessionHasErrors('holdout_percent');
    }

    public function test_people_left_out_never_get_it_and_only_reachable_ones_are_picked(): void
    {
        $this->people(100);
        $nobody = $this->people(20, 'x');
        $nobody->each->update(['email' => null]);
        $broadcast = $this->send($this->draft(['goal_event_id' => $this->event('session_booked')->id, 'goal_window_days' => 7, 'holdout_percent' => 10]));

        $this->assertSame(['holdout' => 10, 'sent' => 90, 'skipped' => 20], $this->statuses($broadcast));
        $this->assertSame('completed', $broadcast->status);
        $left = $broadcast->recipients()->where('status', 'holdout')->pluck('person_id');
        $this->assertSame(0, Message::query()->whereIn('person_id', $left)->count());
        $this->assertSame(0, $left->intersect($nobody->pluck('id'))->count());

        $this->travel(2)->days();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(10, $this->statuses($broadcast)['holdout'], 'The tick leaves them alone too.');
        $this->get("/app/broadcasts/{$broadcast->id}?status=holdout", $this->headers)->assertInertia(fn (Assert $page) => $page->where('counts.holdout', 10)->has('recipients.data', 10));
    }

    public function test_tired_people_are_counted_and_can_be_given_a_rest(): void
    {
        $crowded = $this->people(2, 'c');
        $ignoring = $this->people(1, 'i');
        $this->people(5, 'ok');
        $this->history($crowded->all(), 3, ['opened_at' => now()]);
        $this->history($ignoring->all(), 5, [], now()->subDays(20));
        $broadcast = $this->draft();

        $fatigue = app(AudienceFatigue::class)->of($broadcast);
        $this->assertSame([8, 2, 1, 3, 'high'], [$fatigue['people'], $fatigue['crowded'], $fatigue['ignoring'], $fatigue['tired'], $fatigue['level']]);

        $broadcast->update(['rest_tired' => true]);
        $this->assertSame([5, 3], collect(app(BroadcastForecast::class)->for($broadcast->refresh()))->only('reach', 'resting')->values()->all());
        $this->send($broadcast);
        $this->assertSame(['sent' => 5, 'skipped' => 3], $this->statuses($broadcast));
        $this->assertSame([AudienceFatigue::SKIP_REASON], $broadcast->recipients()->where('status', 'skipped')->distinct()->pluck('error')->all());
    }

    public function test_each_person_gets_it_at_their_own_hour(): void
    {
        $this->travelTo('2026-12-20 09:30:00');
        [$evening, $morning, $unknown] = $this->people(3);
        $this->history([$evening], 3, ['human_opened_at' => now()->subDay()->setTime(20, 10)]);
        $this->history([$morning], 3, ['human_opened_at' => now()->subDay()->setTime(9, 5)]);
        $this->assertSame(['hour' => 20, 'opens' => 3], app(BestHours::class)->forPerson($evening));

        $broadcast = $this->send($this->draft(['best_hour' => true]));
        $status = fn ($person) => $broadcast->recipients()->where('person_id', $person->id)->sole()->status;

        $this->assertSame(['queued', 'sent', 'sent'], [$status($evening), $status($morning), $status($unknown)]);
        $this->travelTo('2026-12-20 19:55:00');
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame('queued', $status($evening));
        $this->travelTo('2026-12-20 20:01:00');
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame('sent', $status($evening));
        $this->assertSame('completed', $broadcast->refresh()->status);

        $this->get("/app/people/{$evening->id}", $this->headers)->assertInertia(fn (Assert $page) => $page->where('bestHour.hour', 20));
    }

    public function test_a_deadline_beats_a_persons_own_hour(): void
    {
        $this->travelTo('2026-12-20 09:30:00');
        [$evening] = $this->people(1);
        $this->history([$evening], 3, ['human_opened_at' => now()->subDay()->setTime(20, 10)]);

        $broadcast = $this->send($this->draft(['best_hour' => true, 'deadline_at' => now()->addHours(4)]));

        $this->assertSame(['sent' => 1], $this->statuses($broadcast));
    }

    /** A broadcast part way through going out: some sent, some still to go. */
    protected function goingOut(int $sent, array $extra = [], array $message = []): Broadcast
    {
        $broadcast = $this->broadcast(['status' => 'sending', 'completed_at' => null, 'started_at' => now()->subHours(3), ...$extra]);
        foreach ($this->people($sent, 'g') as $person) {
            $this->deliver($broadcast, $person, $message, ['sent_at' => now()->subHours(2)]);
        }
        foreach ($this->people(5, 'q') as $person) {
            $broadcast->recipients()->create(['person_id' => $person->id, 'status' => 'queued']);
        }

        return $broadcast;
    }

    public function test_it_stops_itself_when_too_many_bounce_and_a_person_can_overrule_it(): void
    {
        Bus::fake([BroadcastNeedsAttention::class]);
        $broadcast = $this->goingOut(100);
        $bounce = fn (int $count) => Message::query()->whereIn('id', $broadcast->recipients()->whereNotNull('message_id')->limit($count)->pluck('message_id'))->update(['bounced_at' => now(), 'status' => 'bounced']);

        $bounce(4);
        $this->assertSame(0, app(BroadcastBrakes::class)->check(), 'Four could be bad luck.');
        $bounce(5);
        $this->artisan('engage:tick')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame(['paused', 'bounces'], [$broadcast->status, $broadcast->brake_reason]);
        $this->assertSame(5, $this->statuses($broadcast)['queued'], 'It stopped before this run sent any more.');
        Bus::assertDispatched(BroadcastNeedsAttention::class, fn ($event) => $event->reason === 'bounces' && $event->broadcast->is($broadcast));

        $this->post("/app/broadcasts/{$broadcast->id}/unpause", [], $this->headers)->assertSessionHasNoErrors();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(['completed', true], [$broadcast->refresh()->status, $broadcast->brakes_off]);
        Bus::assertDispatchedTimes(BroadcastNeedsAttention::class, 1);
    }

    public function test_it_stops_itself_on_spam_reports_and_on_links_nobody_can_click(): void
    {
        $spam = $this->goingOut(100);
        Message::query()->whereIn('id', $spam->recipients()->whereNotNull('message_id')->limit(3)->pluck('message_id'))->update(['complained_at' => now()]);
        $this->assertSame(1, app(BroadcastBrakes::class)->check());
        $this->assertSame('complaints', $spam->refresh()->brake_reason);

        $regulars = $this->people(1, 'r');
        $this->people(100, 'n');
        $dead = $this->broadcast(['status' => 'sending', 'completed_at' => null, 'started_at' => now()->subHours(3)]);
        $people = $this->segment->people()->where('external_id', 'like', 'n%')->get();
        $people->each(fn ($person) => $this->deliver($dead, $person, [], ['sent_at' => now()->subHours(2)]));
        $dead->recipients()->create(['person_id' => $regulars[0]->id, 'status' => 'queued']);

        // Automations here get a click from everyone. That says nothing about a newsletter.
        $this->history($this->people(30, 'j')->all(), 10, ['clicked_at' => now()], now()->subDays(20));
        $this->assertSame(0, app(BroadcastBrakes::class)->check());

        // The worst of three past broadcasts got a click from one in ten.
        foreach ([10, 12, 30] as $rate) {
            $this->broadcast(['started_at' => now()->subDays(20), 'completed_at' => now()->subDays(20)])->update(['stats' => ['sent' => 500, 'click_rate' => $rate], 'stats_at' => now(), 'forecast' => []]);
        }
        $this->assertSame(1, app(BroadcastBrakes::class)->check());
        $this->assertSame('no_clicks', $dead->refresh()->brake_reason);
    }

    public function test_no_links_means_no_clicks_is_no_alarm(): void
    {
        $regulars = $this->people(30, 'r');
        $this->history($regulars->all(), 10, ['clicked_at' => now()], now()->subDays(20));
        $broadcast = $this->goingOut(100, ['body' => '<p>We are closed on Friday.</p>']);

        $this->assertSame(0, app(BroadcastBrakes::class)->check());
        $this->assertSame('sending', $broadcast->refresh()->status);
    }

    protected function steered(int $people, array $extra = []): Broadcast
    {
        $this->people($people);
        $broadcast = $this->draft($extra);
        $this->save($broadcast, [
            'no_goal' => ! isset($extra['goal_event_id']), 'goal_event_id' => $extra['goal_event_id'] ?? null, 'goal_window_days' => 7,
            'holdout_percent' => $extra['holdout_percent'] ?? null,
            'variants' => [['weight' => 50], ['weight' => 50, 'subject' => 'Other']], 'ab_metric' => 'clicked',
            'ab_test_percent' => 20, 'steer_every_hours' => 6,
        ])->assertSessionHasNoErrors();

        return $this->send($broadcast->refresh());
    }

    protected function click(Broadcast $broadcast, string $version, int $count): void
    {
        $ids = $broadcast->recipients()->where('variant', $version)->whereNotNull('message_id')->orderBy('id')->limit($count)->pluck('message_id');
        Message::query()->whereIn('id', $ids)->update(['clicked_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()]);
    }

    public function test_a_self_steering_send_grows_in_waves_and_leans_to_the_better_version(): void
    {
        $broadcast = $this->steered(400);
        $this->assertSame(['held' => 320, 'sent' => 80], $this->statuses($broadcast));
        $this->click($broadcast, 'A', 3);
        $this->click($broadcast, 'B', 8);

        $this->travel(5)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(320, $this->statuses($broadcast)['held'], 'Not time yet.');

        $this->travel(2)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $broadcast->refresh();
        $wave = $broadcast->steer_waves[0]['people'];
        $this->assertSame(160, array_sum($wave), 'Twice the test group.');
        $this->assertGreaterThan($wave['A'], $wave['B']);
        $this->assertGreaterThanOrEqual(16, $wave['A'], 'The one behind can still catch up.');
        $this->assertSame(['held' => 160, 'sent' => 240], $this->statuses($broadcast));

        // B runs away with it: everyone left gets B.
        $this->click($broadcast, 'B', 70);
        $this->travel(7)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(['B', ['sent' => 400]], [$broadcast->refresh()->ab_winner, $this->statuses($broadcast)]);
        $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)->assertInertia(fn (Assert $page) => $page->where('abTest.test_group.steer_every_hours', 6)->has('abTest.test_group.waves', 1));
    }

    public function test_shares_follow_the_evidence(): void
    {
        $broadcast = $this->broadcast(['steer_every_hours' => 6]);
        $shares = fn (int $a, int $b) => app(BroadcastSteering::class)->shares($broadcast, collect([
            ['key' => 'A', 'sent' => 200, 'clicked' => $a], ['key' => 'B', 'sent' => 200, 'clicked' => $b],
        ]), 'clicked');

        $this->assertEqualsWithDelta(0.5, $shares(10, 10)['A'], 0.06);
        $this->assertGreaterThan(0.6, $shares(10, 14)['B']);
        $this->assertEqualsWithDelta(0.9, $shares(5, 40)['B'], 0.01);
        $this->assertEqualsWithDelta(1, array_sum($shares(3, 9)), 0.0001);
    }

    public function test_a_self_steering_send_stops_when_people_left_out_do_better(): void
    {
        Bus::fake([BroadcastNeedsAttention::class]);
        $booked = $this->event('session_booked');
        $broadcast = $this->steered(1000, ['goal_event_id' => $booked->id, 'holdout_percent' => 20]);
        $this->assertSame(['held' => 640, 'holdout' => 200, 'sent' => 160], $this->statuses($broadcast));
        $broadcast->recipients()->with('person')->where('status', 'holdout')->limit(60)->get()->each(fn ($recipient) => $this->did($booked, $recipient->person));
        $broadcast->recipients()->with('person')->where('status', 'sent')->limit(5)->get()->each(fn ($recipient) => $this->did($booked, $recipient->person));

        $this->travel(7)->hours();
        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame(['paused', 'worse_than_nothing'], [$broadcast->refresh()->status, $broadcast->brake_reason]);
        $this->assertSame(640, $this->statuses($broadcast)['held']);
        Bus::assertDispatched(BroadcastNeedsAttention::class, fn ($event) => $event->reason === 'worse_than_nothing');
    }

    public function test_the_forecast_goes_by_past_broadcasts_and_is_checked_afterwards(): void
    {
        $people = $this->people(100);
        foreach ([4, 6] as $clicks) {
            $past = $this->broadcast(['started_at' => now()->subDays(20), 'completed_at' => now()->subDays(20)]);
            $past->update(['stats' => ['sent' => 100, 'open_rate' => 20, 'click_rate' => $clicks, 'unsubscribe_rate' => 0], 'stats_at' => now()]);
        }
        $broadcast = $this->draft();

        $forecast = app(BroadcastForecast::class)->for($broadcast);
        $this->assertSame([100, 'same_segment', 2], [$forecast['reach'], $forecast['based_on'], $forecast['broadcasts']]);
        $this->assertLessThanOrEqual(4, $forecast['expected']['clicked']['low']);
        $this->assertGreaterThanOrEqual(6, $forecast['expected']['clicked']['high']);
        $this->assertLessThan(15, $forecast['expected']['clicked']['high']);

        $this->send($broadcast);
        $this->assertSame(100, $broadcast->forecast['reach']);
        Message::query()->whereIn('person_id', $people->take(30)->pluck('id'))->update(['clicked_at' => now(), 'opened_at' => now()]);
        $check = collect($this->deferred("/app/broadcasts/{$broadcast->id}", 'Broadcasts/Show', 'insights')['forecast'])->keyBy('key');
        $this->assertSame([30, 'above'], [$check['clicked']['actual'], $check['clicked']['verdict']]);
    }

    public function test_the_forecast_counts_past_broadcasts_nobody_has_counted_yet(): void
    {
        $people = $this->people(60);
        foreach ([30, 20] as $daysAgo) {
            $past = $this->broadcast(['started_at' => now()->subDays($daysAgo), 'completed_at' => now()->subDays($daysAgo)]);
            $people->each(fn ($person) => $this->deliver($past, $person));
            $this->assertNull($past->refresh()->stats);
        }

        $forecast = app(BroadcastForecast::class)->for($this->draft());

        $this->assertSame(['same_segment', 2], [$forecast['based_on'], $forecast['broadcasts']]);
        $this->assertSame(60, $past->refresh()->stats['sent']);
    }

    public function test_the_forecast_says_when_an_ab_test_is_too_small_and_when_it_misses_the_deadline(): void
    {
        config(['trigger-engage-server.broadcasts.sync_inline_max' => 20, 'trigger-engage-server.broadcasts.per_tick' => 10]);
        $this->people(100);
        $broadcast = $this->draft(['deadline_at' => now()->addMinutes(5)]);
        $this->save($broadcast, ['no_goal' => true, 'variants' => [['weight' => 50], ['weight' => 50, 'subject' => 'Other']], 'ab_metric' => 'opened']);

        $forecast = app(BroadcastForecast::class)->for($broadcast->refresh());

        $this->assertSame([10, true], [$forecast['minutes'], $forecast['misses_deadline']]);
        $this->assertSame([50, false], [$forecast['ab_test']['per_version'], $forecast['ab_test']['big_enough']]);
        $this->assertGreaterThan(50, $forecast['ab_test']['needed_per_version']);
    }

    public function test_a_debrief_is_written_once_two_days_after(): void
    {
        Bus::fake([BroadcastDebriefed::class]);
        $booked = $this->event('session_booked');
        $broadcast = $this->broadcast(['goal_event_id' => $booked->id, 'goal_window_days' => 7]);
        $people = $this->people(10);
        $people->each(fn ($person, $index) => $this->deliver($broadcast, $person, $index < 4 ? ['clicked_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()] : []));
        $this->did($booked, $people[0], now()->addHour());

        $this->travel(47)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertNull($broadcast->refresh()->debrief);

        config(['trigger-engage-server.insights.event_words' => ['session_booked' => 'booked a session']]);
        $this->travel(2)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->artisan('engage:tick')->assertSuccessful();
        $debrief = $broadcast->refresh()->debrief;
        $this->assertSame('10 people got it and 4 clicked (40%).', $debrief['headline']);
        $this->assertStringContainsString('1 person booked a session within 7 days of getting it (10%).', implode(' ', $debrief['lines']));
        $this->assertStringContainsString("3 people clicked but haven't booked a session.", implode(' ', $debrief['next']));
        Bus::assertDispatchedTimes(BroadcastDebriefed::class, 1);

        $old = $this->broadcast(['started_at' => now()->subDays(60), 'completed_at' => now()->subDays(60)]);
        $this->deliver($old, $people[0], [], ['sent_at' => now()->subDays(60)]);
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertNull($old->refresh()->debriefed_at, 'Old broadcasts are not news.');

        config(['trigger-engage-server.insights.event_words' => []]);
        $this->assertStringContainsString('1 person did "session booked" within 7 days', implode(' ', app(BroadcastDebrief::class)->write($broadcast)['lines']));
    }

    public function test_any_result_becomes_an_audience_that_keeps_up(): void
    {
        $booked = $this->event('session_booked');
        $broadcast = $this->broadcast(['goal_event_id' => $booked->id, 'goal_window_days' => 7]);
        [$finished, $stopped, $opened, $ignored, $left] = $this->people(5);
        $clicked = ['clicked_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()];
        $this->deliver($broadcast, $finished, $clicked);
        $stoppedMessage = $this->deliver($broadcast, $stopped, $clicked)->message;
        $this->deliver($broadcast, $opened, ['opened_at' => now(), 'human_opened_at' => now()]);
        $this->deliver($broadcast, $ignored, ['opened_at' => now()]); // only a mail app opened it
        $broadcast->recipients()->create(['person_id' => $left->id, 'status' => BroadcastRecipient::STATUS_HOLDOUT]);
        $this->did($booked, $finished, now()->addMinute());
        $audiences = app(BroadcastAudiences::class);
        $who = fn (string $result) => $audiences->people($broadcast, $result)->orderBy('id')->pluck('external_id')->all();

        $this->assertSame(['p1', 'p2', 'p3', 'p4'], $who('received'));
        $this->assertSame(['p1', 'p2', 'p3'], $who('opened'));
        $this->assertSame(['p4'], $who('not_opened'));
        $this->assertSame(['p3'], $who('opened_not_clicked'));
        $this->assertSame(['p1'], $who('goal'));
        $this->assertSame(['p5'], $who('holdout'));

        $this->post("/app/broadcasts/{$broadcast->id}/audience", ['result' => 'clicked_no_goal'], $this->headers)->assertSessionHasNoErrors()->assertRedirect();
        $segment = $this->workspace->segments()->latest('id')->first();
        $this->assertSame([Segment::TYPE_RULE, ['p2']], [$segment->type, $segment->people()->pluck('external_id')->all()]);
        $this->assertSame(0, $stopped->occurrences()->count(), 'Nobody starts a journey because an audience was saved.');

        $this->post("/app/broadcasts/{$broadcast->id}/audience", ['result' => 'clicked_no_goal'], $this->headers)->assertSessionHasNoErrors();
        $this->assertSame(3, $this->workspace->segments()->where('type', '!=', Segment::TYPE_ALL)->pluck('name')->unique()->count());

        // They finish after all, and drop out of it.
        $this->did($booked, $stopped, now()->addMinutes(2));
        $this->travel(1)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(0, $segment->people()->count());

        $this->get('/app/segments', $this->headers)->assertOk()->assertInertia(fn (Assert $page) => $page->where('broadcastOptions.0.has_goal', true));
        $this->assertNotNull($stoppedMessage);
    }

    public function test_an_audience_needs_a_goal_a_sent_broadcast_and_its_own_workspace(): void
    {
        $sent = $this->broadcast();
        $this->post("/app/broadcasts/{$sent->id}/audience", ['result' => 'goal'], $this->headers)->assertSessionHasErrors('result');
        $this->post("/app/broadcasts/{$sent->id}/audience", ['result' => 'nonsense'], $this->headers)->assertSessionHasErrors('result');

        $draft = $this->draft();
        try {
            app(BroadcastAudiences::class)->save($draft, 'received');
            $this->fail('A draft has no results.');
        } catch (ValidationException) {
        }

        [$other, $key] = $this->makeWorkspace();
        $this->post("/app/broadcasts/{$sent->id}/audience", ['result' => 'received'], $this->authHeaders($other, $key))->assertNotFound();
        // A rule about a broadcast that is gone picks nobody, never everybody.
        $this->people(2);
        $this->assertNull(app(BroadcastAudiences::class)->recipients(['broadcast_id' => 999999, 'result' => 'received']));
    }

    public function test_the_comparison_teaches_only_what_really_differs(): void
    {
        $make = fn (string $sender, float $rate, int $hour) => $this->broadcast(['from_name' => $sender, 'started_at' => now()->subDays(40)->setTime($hour, 0)])
            ->forceFill(['stats' => ['sent' => 500, 'click_rate' => $rate, 'open_rate' => 20, 'real_open_rate' => null, 'unsubscribe_rate' => 0, 'subject' => 'An update', 'sender' => $sender, 'hour' => $hour, 'weekday' => 2, 'money' => null], 'stats_at' => now()])->save();
        foreach ([4.1, 4.4, 5.2, 4.8] as $index => $rate) {
            $make('Seun', $rate, $index % 2 ? 9 : 14);
        }

        $league = app(BroadcastLeague::class);
        $this->assertSame([], $league->for($this->workspace)['lessons'], 'One sender has nobody to be compared with.');

        foreach ([1.1, 0.8, 1.9, 1.4] as $index => $rate) {
            $make('Mytherapist.ng', $rate, $index % 2 ? 9 : 14);
        }
        $result = $league->for($this->workspace);
        $this->assertSame(8, $result['compared']);
        $lessons = collect($result['lessons'])->where('kind', 'sender')->keyBy('value');
        $this->assertSame([true, false], [$lessons['Seun']['better'], $lessons['Mytherapist.ng']['better']]);
        $this->assertSame([], collect($result['lessons'])->where('kind', 'time')->all(), 'Morning and afternoon did the same.');

        $this->get('/app/broadcasts/compare?channel=sms', $this->headers)->assertInertia(fn (Assert $page) => $page->component('Broadcasts/Compare')->where('filters.channel', 'sms')->missing('league'));
        $this->assertCount(8, $this->deferred('/app/broadcasts/compare', 'Broadcasts/Compare', 'league')['broadcasts']);
        $this->assertCount(0, $this->deferred('/app/broadcasts/compare?channel=sms', 'Broadcasts/Compare', 'league')['broadcasts']);
    }

    public function test_agents_can_forecast_compare_and_make_an_audience(): void
    {
        config(['trigger-engage-server.mcp.writes' => true]);
        $booked = $this->event('session_booked');
        $people = $this->people(3);
        $call = fn (string $tool, array $arguments): array => $this->tool($this->key, $tool, $arguments);

        $draft = $call('create_broadcast_draft', ['name' => 'Come back', 'segment_id' => $this->segment->id, 'template_id' => $this->template->id, 'channel_id' => $this->channel->id, 'goal_event' => 'session_booked', 'holdout_percent' => 10, 'rest_tired' => true]);
        $this->assertSame(['event' => 'session_booked', 'window_days' => 7], $draft['goal']);
        $this->assertTrue($draft['ready_to_send']);
        $this->assertSame(3, $call('forecast_broadcast', ['broadcast_id' => $draft['broadcast']['id']])['forecast']['reach']);

        $sent = $this->broadcast(['goal_event_id' => $booked->id, 'goal_window_days' => 7]);
        $this->deliver($sent, $people[0], ['clicked_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()]);
        $this->assertSame(1, $call('get_broadcast', ['broadcast_id' => $sent->id])['report']['totals']['clicked']);
        $this->assertSame(1, collect($call('compare_broadcasts', [])['broadcasts'])->firstWhere('id', $sent->id)['stats']['clicked']);
        $this->assertSame(1, collect($call('list_broadcasts', [])['items'])->firstWhere('id', $sent->id)['results']['clicked']);
        $made = $call('create_segment_from_broadcast', ['broadcast_id' => $sent->id, 'result' => 'clicked_no_goal']);
        $this->assertSame(1, $made['people']);
        $this->assertStringContainsString('clicked no goal broadcast', json_encode($call('get_segment', ['segment_id' => $made['segment']['id']])));
    }

    public function test_a_host_that_has_not_migrated_yet_still_sends_and_ticks(): void
    {
        $this->people(3);
        $broadcast = $this->draft(['no_goal' => false]);
        $migration = require base_path('database/migrations/trigger-engage/2026_12_30_000029_add_broadcast_insights.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('broadcasts', 'no_goal'));

        $broadcast = Broadcast::query()->findOrFail($broadcast->id);
        app(BroadcastSender::class)->send($broadcast);
        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame(['sent' => 3], $this->statuses($broadcast));
        $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)->assertOk();
        $this->get('/app/broadcasts', $this->headers)->assertOk();

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('broadcasts', 'no_goal'), 'And running it twice does no harm.');
    }
}
