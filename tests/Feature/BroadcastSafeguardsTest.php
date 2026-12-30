<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsBroadcasts;
use Tests\TestCase;
use TriggerEngage\Server\Engine\SegmentRuleValidator;
use TriggerEngage\Server\Events\BroadcastDebriefed;
use TriggerEngage\Server\Jobs\ProcessDeliveryWebhook;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\WebhookEvent;
use TriggerEngage\Server\Services\AudienceFatigue;
use TriggerEngage\Server\Services\BestHours;
use TriggerEngage\Server\Services\BroadcastDebrief;
use TriggerEngage\Server\Services\BroadcastInsights;
use TriggerEngage\Server\Services\BroadcastLeague;
use TriggerEngage\Server\Services\BroadcastLift;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\BroadcastSteering;
use TriggerEngage\Server\Services\BroadcastVariants;
use TriggerEngage\Server\Services\EmailReplies;
use TriggerEngage\Server\Services\EmailTracking;

/**
 * The awkward corners of broadcast reports and of sends that look after
 * themselves: a host between the pull and the migration, receipts read twice,
 * numbers too small to mean anything, and one broken broadcast among good ones.
 */
class BroadcastSafeguardsTest extends TestCase
{
    use BuildsBroadcasts, RefreshDatabase;

    protected const MIGRATION = 'database/migrations/trigger-engage/2026_12_30_000029_add_broadcast_insights.php';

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

    protected function email(Person $person, array $extra = []): Message
    {
        return Message::create(['workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'channel' => 'email', 'to_address' => $person->email, 'subject' => 'Hello', 'status' => 'sent', 'sent_at' => now()->subHour(), ...$extra]);
    }

    protected function receipt(string $name, Person $person, string $requestId, $at = null): WebhookEvent
    {
        $event = WebhookEvent::create(['provider' => 'zeptomail', 'provider_event_id' => $name.$requestId.$at, 'channel_id' => $this->channel->id, 'payload' => [
            'event_name' => [$name],
            'event_message' => [['request_id' => $requestId, 'email_info' => ['subject' => 'Hello', 'to' => [['email_address' => ['address' => $person->email]]]], 'event_data' => [['object' => $name]]]],
        ]]);
        if ($at) {
            $event->forceFill(['created_at' => $at])->save();
        }

        return $event;
    }

    public function test_between_the_pull_and_the_migration_drafts_save_and_reports_open(): void
    {
        $this->people(3);
        $draft = $this->draft();
        $sent = $this->broadcast(['goal_event_id' => $this->event('booked')->id, 'goal_window_days' => 7]);
        $this->deliver($sent, $this->segment->people()->first());
        (require base_path(self::MIGRATION))->down();

        $this->put("/app/broadcasts/{$draft->id}", [
            'channel' => 'email', 'name' => 'Renamed', 'subject' => 'Hi', 'body' => 'Hi', 'layout' => 'mytherapist', 'variants' => [], 'ab_metric' => 'opened',
            'goal_event_id' => null, 'goal_window_days' => 7, 'no_goal' => true, 'holdout_percent' => null, 'deadline_at' => null, 'rest_tired' => false, 'best_hour' => false, 'steer_every_hours' => null,
        ], $this->headers)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Renamed', $draft->refresh()->name);

        $list = collect($this->get('/app/broadcasts', $this->headers)->assertOk()->viewData('page')['props']['broadcasts'])->keyBy('id');
        $this->assertFalse($list[$draft->id]['needs_goal'], 'There is nowhere to keep the answer yet, so it is not asked for.');
        $this->get("/app/broadcasts/{$sent->id}", $this->headers)->assertOk();
        $this->get('/app/broadcasts/compare', $this->headers)->assertOk();
    }

    public function test_between_the_pull_and_the_migration_winners_complaints_and_replies_still_work(): void
    {
        [$person] = $this->people(100);
        $draft = $this->draft(['ab_test_percent' => 80, 'ab_winner_after_hours' => 1, 'ab_metric' => 'clicked']);
        $draft->variants()->create(['key' => 'A', 'weight' => 50]);
        $draft->variants()->create(['key' => 'B', 'weight' => 50, 'subject' => 'Other']);
        (require base_path(self::MIGRATION))->down();

        app(BroadcastSender::class)->send($draft = Broadcast::query()->findOrFail($draft->id));
        Message::query()->whereIn('id', $draft->recipients()->where('variant', 'B')->pluck('message_id'))->update(['clicked_at' => now()]);
        $this->travel(2)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(['B', 0], [$draft->refresh()->ab_winner, $draft->recipients()->where('status', 'held')->count()]);

        $message = $this->email($person);
        $this->assertTrue($message->is(app(EmailReplies::class)->record($this->workspace, $person->email, 'Re: Hello')));

        $receipt = $this->receipt('feedback_loop_complaint', $person, 'r1');
        (new ProcessDeliveryWebhook($receipt->id))->handle();
        $this->assertTrue($person->fresh()->isSuppressed('email'));
        $this->assertNotNull($receipt->refresh()->processed_at);
    }

    public function test_replaying_recent_receipts_keeps_what_older_ones_said(): void
    {
        [$person] = $this->people(1);
        $message = $this->email($person, ['sent_at' => now()->subDays(3)]);
        foreach ([['hardbounce', now()->subDays(3)], ['email_open', now()]] as [$name, $at]) {
            (new ProcessDeliveryWebhook($this->receipt($name, $person, 'r1', $at)->id))->handle();
        }
        $this->assertSame('bounced', $message->refresh()->status);

        $this->artisan('engage:replay-receipts', ['--since' => now()->subDay()->toDateTimeString()])->assertSuccessful();

        $this->assertSame(['bounced', 'r1'], [$message->refresh()->status, $message->provider_message_id]);
        $this->assertNotNull($message->bounced_at);
    }

    public function test_a_replay_does_not_block_someone_who_was_unblocked_since(): void
    {
        [$unblocked, $missed] = $this->people(2);
        $this->email($unblocked);
        $this->email($missed);
        (new ProcessDeliveryWebhook($this->receipt('hardbounce', $unblocked, 'r1')->id))->handle();
        $this->assertTrue($unblocked->fresh()->isSuppressed('email'));
        $unblocked->suppressions()->delete();
        $this->receipt('hardbounce', $missed, 'r2'); // Stored, but never read.

        $this->artisan('engage:replay-receipts')->assertSuccessful();

        $this->assertFalse($unblocked->fresh()->isSuppressed('email'));
        $this->assertTrue($missed->fresh()->isSuppressed('email'));
    }

    public function test_a_batch_waits_for_each_persons_own_hour(): void
    {
        $this->travelTo('2026-12-20 02:00:00');
        $people = $this->people(200);
        $people->each(fn ($person) => collect([1, 2, 3])->each(fn () => $this->email($person, ['sent_at' => now()->subDays(5), 'human_opened_at' => now()->subDays(5)->setTime(20, 10)])));
        $draft = $this->draft(['best_hour' => true, 'ab_test_percent' => 20, 'steer_every_hours' => 6, 'ab_metric' => 'clicked']);
        $draft->variants()->create(['key' => 'A', 'weight' => 50]);
        $draft->variants()->create(['key' => 'B', 'weight' => 50, 'subject' => 'Other']);
        app(BroadcastSender::class)->send($draft);
        $this->travelTo('2026-12-20 20:01:00');
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame('completed', $draft->refresh()->status);

        // Six hours on it is 2am, and nobody wants it then.
        $this->travelTo('2026-12-21 02:05:00');
        $this->assertSame(1, app(BroadcastSteering::class)->steer());

        $this->assertSame(40, $draft->recipients()->where('status', 'sent')->count());
        $this->assertSame(['2026-12-21 20:00:00'], $draft->recipients()->where('status', 'queued')->get()->map(fn ($row) => $row->send_after->toDateTimeString())->unique()->values()->all());
    }

    public function test_an_automatic_winner_waits_until_everyone_in_the_test_had_time(): void
    {
        $broadcast = $this->broadcast(['started_at' => now()->subHours(20), 'completed_at' => now()->subHour(), 'ab_test_percent' => 20, 'ab_winner_after_hours' => 4]);

        $this->assertTrue($broadcast->winnerDueAt()->isPast());
        $broadcast->best_hour = true;
        $this->assertSame(now()->addHours(3)->timestamp, $broadcast->winnerDueAt()->timestamp);
    }

    public function test_more_people_than_an_hour_fits_are_spread_around_it(): void
    {
        $this->travelTo('2026-12-20 09:30:00');
        config(['trigger-engage-server.broadcasts.per_tick' => 1]);
        $people = $this->people(240);
        $people->take(40)->each(fn ($person) => collect([1, 2, 3])->each(fn () => $this->email($person, ['human_opened_at' => now()->subDay()->setTime(20, 10)])));

        $schedule = app(BestHours::class)->schedule($this->draft(['best_hour' => true]), $people->pluck('id')->all(), now());

        // 60 an hour, and 200 people we know nothing about: 6pm to 9pm, not 8pm to midnight.
        $this->assertSame([18 => 60, 19 => 60, 20 => 100, 21 => 20], collect($schedule)->countBy(fn ($at) => (int) $at->format('G'))->sortKeys()->all());
        $this->assertSame(20, (int) $schedule[$people[0]->id]->format('G'), 'Someone whose hour we know keeps it.');
    }

    public function test_one_broken_broadcast_does_not_stop_the_others(): void
    {
        $this->people(100);
        $drafts = collect([1, 2])->map(function (): Broadcast {
            $draft = $this->draft(['ab_test_percent' => 80, 'ab_winner_after_hours' => 1, 'ab_metric' => 'clicked', 'no_goal' => true]);
            $draft->variants()->create(['key' => 'A', 'weight' => 50]);
            $draft->variants()->create(['key' => 'B', 'weight' => 50, 'subject' => 'Other']);
            app(BroadcastSender::class)->send($draft);
            Message::query()->whereIn('id', $draft->recipients()->where('variant', 'B')->pluck('message_id'))->update(['clicked_at' => now()]);

            return $draft;
        });
        $this->travel(2)->hours();
        $working = app(BroadcastVariants::class);
        $this->mock(BroadcastVariants::class, fn ($mock) => $mock->shouldReceive('results')
            ->andReturnUsing(fn (Broadcast $broadcast) => $broadcast->is($drafts[0]) ? throw new \RuntimeException('Broken') : $working->results($broadcast)));

        app(BroadcastSender::class)->sendDueWinners();

        $this->assertSame([null, 'B'], $drafts->map(fn ($draft) => $draft->refresh()->ab_winner)->all());
    }

    public function test_a_debrief_that_fails_is_written_an_hour_later(): void
    {
        Bus::fake([BroadcastDebriefed::class]);
        $broadcast = $this->broadcast(['started_at' => now()->subDays(3), 'completed_at' => now()->subDays(3), 'forecast' => []]);
        $this->deliver($broadcast, $this->people(1)[0]);
        $working = app(BroadcastInsights::class);
        $this->mock(BroadcastInsights::class, fn ($mock) => $mock->shouldReceive('for')->once()->andThrow(new \RuntimeException('Database went away')));

        $this->assertSame(0, app(BroadcastDebrief::class)->writeDue());
        $this->assertNull($broadcast->refresh()->debriefed_at);
        $this->assertSame(0, app(BroadcastDebrief::class)->writeDue(), 'Not again straight away.');

        $this->instance(BroadcastInsights::class, $working);
        $this->travel(61)->minutes();
        $this->assertSame(1, app(BroadcastDebrief::class)->writeDue());
        $this->assertNotNull($broadcast->refresh()->debrief);
    }

    public function test_upgrading_does_not_announce_old_broadcasts(): void
    {
        $events = [];
        app('events')->listen(BroadcastDebriefed::class, function ($event) use (&$events): void {
            $events[] = $event->broadcast->id;
        });
        [$old, $new] = collect([null, []])->map(function ($forecast): Broadcast {
            $broadcast = $this->broadcast(['started_at' => now()->subDays(3), 'completed_at' => now()->subDays(3)]);
            $broadcast->update(['forecast' => $forecast]);
            $this->deliver($broadcast, $this->people(1, 'd'.uniqid())[0]);

            return $broadcast;
        })->all();

        $this->assertSame(2, app(BroadcastDebrief::class)->writeDue());

        $this->assertNotNull($old->refresh()->debrief);
        $this->assertSame([$new->id], $events);
    }

    public function test_only_unopened_emails_count_as_ignoring_us(): void
    {
        [$texted, $emailed] = $this->people(2);
        foreach (range(1, 5) as $i) {
            $this->email($texted, ['channel' => 'sms', 'sent_at' => now()->subDays(20)]);
            $this->email($emailed, ['sent_at' => now()->subDays(20)]);
        }

        $this->assertSame([$emailed->id], app(AudienceFatigue::class)->tiredIds($this->draft()));
    }

    public function test_a_handful_of_goals_is_not_called_a_result(): void
    {
        $this->assertSame('not_clear', BroadcastLift::compare(64, 26410, 1, 1390)['verdict']);
        $this->assertSame('not_clear', BroadcastLift::compare(1, 1390, 64, 26410)['verdict']);
        $this->assertSame('better', BroadcastLift::compare(200, 2000, 8, 220)['verdict']);
        $this->assertSame('worse', BroadcastLift::compare(40, 2000, 14, 220)['verdict']);
    }

    public function test_three_broadcasts_against_three_teach_nothing(): void
    {
        $send = fn (string $subject, float $rate) => $this->broadcast(['subject' => $subject])->update(['stats' => ['sent' => 500, 'click_rate' => $rate, 'subject' => $subject, 'sender' => 'Us', 'hour' => 10, 'weekday' => 2], 'stats_at' => now()]);
        foreach ([5, 6, 7] as $rate) {
            $send('Do you want to talk about it this week, or later?', $rate);
        }
        foreach ([1, 2, 3] as $rate) {
            $send('A longer subject that says what is inside the email', $rate);
        }
        $lessons = fn () => collect(app(BroadcastLeague::class)->for($this->workspace)['lessons'])->pluck('value')->all();

        $this->assertSame([], $lessons());
        foreach ([1.5, 2.5] as $rate) {
            $send('A longer subject that says what is inside the email', $rate);
        }
        $this->assertSame(['question'], $lessons());
    }

    public function test_a_link_that_cannot_be_read_is_refused(): void
    {
        $broadcast = $this->broadcast();
        $rules = fn ($link) => ['match' => 'all', 'conditions' => [['kind' => 'broadcast', 'broadcast_id' => $broadcast->id, 'result' => 'clicked', 'link' => $link]]];

        $this->assertNull(app(SegmentRuleValidator::class)->validate($rules(null), $this->workspace->id)['conditions'][0]['link']);
        $this->expectException(ValidationException::class);
        app(SegmentRuleValidator::class)->validate($rules('https://example.com/book'), $this->workspace->id);
    }

    public function test_a_scanner_cannot_use_up_a_persons_clicks_and_a_cubot_is_a_phone(): void
    {
        $message = $this->email($this->people(1)[0]);
        foreach (range(1, 55) as $i) {
            app(EmailTracking::class)->recordClick($message->id, "https://example.com/{$i}", 'Barracuda link checker');
        }
        $this->assertNull($message->refresh()->clicked_at);

        app(EmailTracking::class)->recordClick($message->id, 'https://example.com/book', 'Mozilla/5.0 (Linux; Android 12; CUBOT X50) AppleWebKit/537.36 Chrome/120 Mobile Safari/537.36');

        $this->assertNotNull($message->refresh()->clicked_at);
        $this->assertDatabaseHas('message_clicks', ['message_id' => $message->id, 'url' => 'https://example.com/book', 'automatic' => false]);
        $this->assertDatabaseCount('message_clicks', 51);
    }

    public function test_the_migration_finds_money_behind_a_free_one_and_the_tick_keeps_counts_fresh(): void
    {
        [$person] = $this->people(1);
        $booked = $this->event('booked');
        $this->did($booked, $person, now()->subDays(2), ['amount_minor' => 500000]);
        $this->did($booked, $person, now()->subDay());
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $migration->up();
        $this->assertTrue((bool) $booked->refresh()->carries_money);

        $broadcasts = collect(range(1, 4))->map(fn () => tap($this->broadcast(), fn ($broadcast) => $this->deliver($broadcast, $person)));
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(1, Broadcast::query()->whereNull('stats_at')->count());
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(0, Broadcast::query()->whereNull('stats_at')->count());
        $this->assertSame(1, $broadcasts[0]->refresh()->stats['sent']);
    }
}
