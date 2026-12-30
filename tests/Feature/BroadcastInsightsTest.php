<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsBroadcasts;
use Tests\TestCase;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\WebhookEvent;
use TriggerEngage\Server\Services\BroadcastInsights;
use TriggerEngage\Server\Services\BroadcastLift;
use TriggerEngage\Server\Services\BroadcastOutcomes;
use TriggerEngage\Server\Services\BroadcastVariants;
use TriggerEngage\Server\Services\EmailReplies;
use TriggerEngage\Server\Services\EmailTracking;
use TriggerEngage\Server\Services\PersonTraits;
use TriggerEngage\Server\Services\ZeptoMailEvents;
use TriggerEngage\Server\Support\FailureReason;

class BroadcastInsightsTest extends TestCase
{
    use BuildsBroadcasts;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorkspace();
    }

    protected function insights($broadcast): array
    {
        return app(BroadcastInsights::class)->for($broadcast->refresh());
    }

    protected function receipt(string $event, Message $message, string $requestId, string $processed, array $data = []): WebhookEvent
    {
        return WebhookEvent::create([
            'channel_id' => $this->channel->id, 'provider' => 'zeptomail', 'provider_event_id' => $requestId.$event,
            'payload' => ['event_name' => [$event], 'event_message' => [[
                'request_id' => $requestId,
                'email_info' => ['subject' => $message->subject, 'processed_time' => $processed, 'to' => [['email_address' => ['address' => $message->to_address]]]],
                'event_data' => $data,
            ]]],
        ]);
    }

    public function test_a_receipt_finds_its_own_email_when_the_app_runs_on_lagos_time(): void
    {
        // ZeptoMail writes UTC; the database holds Lagos time, an hour ahead.
        config(['app.timezone' => 'Africa/Lagos']);
        date_default_timezone_set('Africa/Lagos');

        try {
            $this->travelTo('2026-12-30 15:00:00');
            [$ada] = $this->people(1);
            $broadcast = $this->broadcast();
            $older = $this->deliver($broadcast, $ada, [], ['sent_at' => now()->subDays(3)])->message;
            $newer = Message::create([...$older->only('workspace_id', 'person_id', 'channel', 'to_address', 'subject'), 'status' => 'sent', 'sent_at' => now()]);

            app(ZeptoMailEvents::class)->apply($this->receipt('email_delivered', $newer, 'req-1', '2026-12-30T14:00:02Z'));

            $this->assertSame('delivered', $newer->refresh()->status);
            $this->assertSame('sent', $older->refresh()->status);
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function test_stored_receipts_can_be_matched_again_and_move_off_the_wrong_email(): void
    {
        [$ada, $tobi] = $this->people(2);
        $broadcast = $this->broadcast();
        $right = $this->deliver($broadcast, $ada)->message;
        $wrong = Message::create([...$right->only('workspace_id', 'person_id', 'channel', 'to_address', 'subject'), 'status' => 'delivered', 'delivered_at' => now(), 'sent_at' => now()->subDays(4), 'provider_message_id' => 'req-1']);
        $bounced = $this->deliver($broadcast, $tobi)->message;
        $this->receipt('email_delivered', $right, 'req-1', now()->toIso8601ZuluString());
        $this->receipt('hardbounce', $bounced, 'req-2', now()->toIso8601ZuluString())->update(['error' => 'No Trigger Engage message matched this event.']);

        $this->artisan('engage:replay-receipts', ['--dry-run' => true])->expectsOutputToContain('2 webhooks are stored, 1 of them matched no email');
        $this->assertSame('delivered', $wrong->refresh()->status);

        // Run twice: it must come out the same.
        foreach ([1, 2] as $run) {
            $this->artisan('engage:replay-receipts')->expectsOutputToContain('2 matched an email')->assertSuccessful();
            $this->assertSame(['delivered', 'sent', 'bounced'], [$right->refresh()->status, $wrong->refresh()->status, $bounced->refresh()->status], "Run {$run}");
        }
        $this->assertNull($wrong->delivered_at);
        $this->assertSame(['bounce'], $tobi->suppressions()->pluck('reason')->all());

        $totals = app(BroadcastOutcomes::class)->totals($broadcast);
        $this->assertSame([2, 1, 1, 50.0], [$totals['sent'], $totals['delivered'], $totals['bounced'], (float) $totals['bounce_rate']]);
    }

    public function test_a_spam_complaint_is_counted_and_an_old_one_does_not_block_a_new_address(): void
    {
        [$ada] = $this->people(1);
        $message = $this->deliver($this->broadcast(), $ada)->message;
        $ada->update(['email' => 'new@example.com']);

        app(ZeptoMailEvents::class)->apply($this->receipt('email_fbl', $message, 'req-9', now()->toIso8601ZuluString()));

        $this->assertNotNull($message->refresh()->complained_at);
        $this->assertSame(0, $ada->suppressions()->count());
    }

    public function test_a_goal_counts_only_inside_each_persons_own_days(): void
    {
        $booked = $this->event('session_booked');
        [$early, $late, $before] = $this->people(3);
        $broadcast = $this->broadcast(['goal_event_id' => $booked->id, 'goal_window_days' => 3, 'started_at' => now()->subDays(10)]);
        // The send took days. Each person's three days start at their own message.
        $this->deliver($broadcast, $early, [], ['sent_at' => now()->subDays(10)]);
        $this->deliver($broadcast, $late, [], ['sent_at' => now()->subDays(5)]);
        $this->deliver($broadcast, $before, [], ['sent_at' => now()->subDays(5)]);
        $this->did($booked, $early, now()->subDays(6));   // four days after theirs
        $this->did($booked, $late, now()->subDays(3));    // two days after theirs
        $this->did($booked, $before, now()->subDays(6));  // a day before theirs

        $goal = app(BroadcastVariants::class)->goal($broadcast);

        $this->assertSame([3, 1], [$goal['sent'], $goal['converted']]);
        $this->assertTrue(now()->subDays(2)->isSameDay($goal['closes_at']), 'Counted until the last person\'s days are over.');
    }

    public function test_failures_that_differ_only_by_an_id_are_one_reason(): void
    {
        $error = fn (string $id) => 'HTTP request returned status code 500: {"error":{"code":"TM_4001","message":"Sender daily limit reached","request_id":"'.$id.'"}}';
        $broadcast = $this->broadcast();
        foreach ($this->people(3) as $index => $person) {
            $broadcast->recipients()->create(['person_id' => $person->id, 'status' => 'failed', 'error' => $error('2d6f.'.str_repeat((string) $index, 12))]);
        }

        $reasons = app(BroadcastOutcomes::class)->reasons($broadcast);

        $this->assertCount(1, $reasons);
        $this->assertSame([3, 'Sender daily limit reached.'], [$reasons[0]['total'], $reasons[0]['plain']]);
        $this->assertSame(FailureReason::normalize($error('aaaa1111bbbb')), FailureReason::normalize($error('cccc2222dddd')));
        $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)->assertInertia(fn (Assert $page) => $page->has('reasons', 1)->where('reasons.0.plain', 'Sender daily limit reached.'));
    }

    public function test_opens_and_clicks_by_machines_are_kept_apart_from_a_persons(): void
    {
        [$ada, $tobi, $chi] = $this->people(3);
        $broadcast = $this->broadcast();
        [$scanned, $apple, $read] = [$this->deliver($broadcast, $ada)->message, $this->deliver($broadcast, $tobi)->message, $this->deliver($broadcast, $chi)->message];
        $tracking = app(EmailTracking::class);
        $phone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15';

        $tracking->recordClick($scanned->id, 'https://example.com/book', $phone);           // the second it arrived
        $this->travel(2)->hours();
        $tracking->recordOpen($apple->id, 'Mozilla/5.0');                                   // a mail app's own open
        $tracking->recordClick($read->id, 'https://example.com/book?token=abc123&utm=dec', $phone);
        $tracking->recordClick($read->id, 'https://example.com/book?token=zzz999&utm=dec', $phone);
        $tracking->recordClick($read->id, 'https://example.com/help', 'Barracuda Sentinel');

        $totals = app(BroadcastOutcomes::class)->totals($broadcast);
        $this->assertSame([3, 1, 1], [$totals['opened'], $totals['real_opened'], $totals['clicked']]);

        $links = collect($this->insights($broadcast)['links'])->keyBy('url');
        $dated = $links->first(fn (array $link) => str_contains($link['url'], 'utm=dec'));
        $this->assertSame([1, 2, 0], [$dated['people'], $dated['clicks'], $dated['automatic']], 'One link, though each person has their own token in it.');
        $this->assertStringNotContainsString('abc123', json_encode($links));
        $this->assertSame([0, 1], [$links['https://example.com/help']['people'], $links['https://example.com/help']['automatic']]);
    }

    public function test_a_broadcast_from_before_real_opens_says_it_does_not_know_them(): void
    {
        $broadcast = $this->broadcast(['forecast' => null]);
        $this->deliver($broadcast, $this->people(1)[0], ['opened_at' => now()]);

        $totals = app(BroadcastOutcomes::class)->totals($broadcast);
        $this->assertSame([1, null, null], [$totals['opened'], $totals['real_opened'], $totals['real_open_rate']]);

        config(['trigger-engage-server.tracking.opens' => false]);
        $this->assertFalse($this->broadcast()->tellsRealOpensApart(), 'A provider only says "opened".');
    }

    public function test_a_reply_is_tied_to_the_email_it_answers(): void
    {
        [$ada] = $this->people(1);
        $message = $this->deliver($this->broadcast(), $ada)->message;
        $this->travel(1)->days();
        $replies = app(EmailReplies::class);

        $this->assertNull($replies->record($this->workspace, 'p1@example.com', 'An update'), 'A new email with the same subject is not a reply.');
        $this->assertNull($replies->record($this->workspace, 'someone@example.com', 'Re: An update'));
        $this->assertSame($message->id, $replies->record($this->workspace, 'P1@example.com', 'RE: Re: An update')?->id);
        $this->assertNotNull($message->refresh()->replied_at);
        $this->assertNotNull($message->human_opened_at);

        $this->travel(90)->days();
        $this->assertNull($replies->record($this->workspace, 'p1@example.com', 'Re: An update'));
    }

    public function test_the_report_follows_the_money_the_clicks_and_the_support_chats(): void
    {
        [$ada, $tobi, $chi] = $this->people(3);
        $broadcast = $this->broadcast(['started_at' => now()->subDays(4)]);
        $sent = now()->subDays(4);
        foreach ([$ada, $tobi, $chi] as $person) {
            $this->deliver($broadcast, $person, $person->is($chi) ? [] : ['clicked_at' => $sent->copy()->addHour(), 'opened_at' => $sent->copy()->addHour(), 'human_opened_at' => $sent->copy()->addHour()], ['sent_at' => $sent]);
        }
        $funded = $this->event('wallet_funded', money: true);
        $this->did($funded, $ada, $sent->copy()->addHours(3), ['amount_minor' => 1250000, 'currency' => 'NGN']);
        $this->did($funded, $ada, $sent->copy()->addHours(9), ['amount_minor' => 250000, 'currency' => 'NGN']);
        $this->did($funded, $tobi, $sent->copy()->addDays(2), ['amount_minor' => 4000, 'currency' => 'USD']);
        $this->did($funded, $chi, $sent->copy()->subHour(), ['amount_minor' => 9900000, 'currency' => 'NGN']);
        // The same event with nothing paid is not a payment.
        $this->did($funded, $chi, $sent->copy()->addHour(), ['free' => true]);
        config(['trigger-engage-server.insights.event_words' => ['wallet_funded' => 'added money to their wallet']]);
        $support = $this->event('support_conversation_opened');
        $this->did($support, $ada, $sent->copy()->addHours(5));
        $this->did($support, $chi, $sent->copy()->subHours(5));
        $this->did($support, $tobi, $sent->copy()->addDays(3));

        $insights = $this->insights($broadcast);

        $words = ['did' => 'added money to their wallet', 'done' => 'added money to their wallet', 'title' => 'Added money to their wallet'];
        $this->assertSame([
            ['event' => 'wallet_funded', 'words' => $words, 'currency' => 'NGN', 'amount' => 1500000, 'people' => 1, 'times' => 2],
            ['event' => 'wallet_funded', 'words' => $words, 'currency' => 'USD', 'amount' => 4000, 'people' => 1, 'times' => 1],
        ], $insights['money']);
        $this->assertSame([1, 1], [$insights['cost']['support_after'], $insights['cost']['support_before']]);
        $this->assertSame(2, $insights['after_click']['people']);
        $this->assertSame(['support_conversation_opened' => 1, 'wallet_funded' => 2], collect($insights['after_click']['events'])->pluck('people', 'event')->sortKeys()->all());
    }

    public function test_an_event_with_an_amount_is_noticed_as_money(): void
    {
        $this->people(1);
        $this->postJson('/api/v1/events', ['person_id' => 'p1', 'name' => 'plan_paid', 'data' => ['amount_minor' => 5000, 'currency' => 'NGN']], $this->headers);
        $this->postJson('/api/v1/events', ['person_id' => 'p1', 'name' => 'page_seen', 'data' => ['page' => 'home']], $this->headers);

        $this->assertSame(['plan_paid'], $this->workspace->events()->where('carries_money', true)->pluck('name')->all());
    }

    public function test_the_report_says_when_people_opened_and_who_was_in_time(): void
    {
        $this->travelTo('2026-12-20 08:00:00');
        $people = $this->people(4);
        $broadcast = $this->broadcast(['deadline_at' => now()->addHours(12)]);
        foreach ([5 => 0, 40 => 1, 60 * 20 => 2] as $minutes => $index) {
            $at = now()->addMinutes($minutes);
            $this->deliver($broadcast, $people[$index], ['opened_at' => $at, 'human_opened_at' => $at]);
        }
        $this->deliver($broadcast, $people[3], [], ['sent_at' => now()->addHours(13)]);
        $this->travel(2)->days();

        $timing = $this->insights($broadcast)['timing'];

        $this->assertSame([3, 40 * 60], [$timing['opens'], $timing['median_seconds']]);
        $this->assertSame([1, 2, 2, 2, 3, 3], array_column($timing['within'], 'people'));
        $this->assertSame([4 => 1, 8 => 2], array_filter($timing['hours']));
        $this->workspace->update(['timezone' => 'Africa/Lagos']);
        $this->assertSame([5 => 1, 9 => 2], array_filter($this->insights($broadcast)['timing']['hours']), 'An hour later in Lagos.');
        $this->assertSame([true, 2, 1], [$timing['deadline']['passed'], $timing['deadline']['opened'], $timing['deadline']['late']]);
    }

    public function test_results_are_split_by_who_people_were_that_day(): void
    {
        config(['trigger-engage-server.insights.groups' => [
            ['key' => 'sessions', 'label' => 'Sessions', 'attribute' => 'sessions_done', 'buckets' => [['max' => 0, 'label' => 'None yet'], ['max' => 4, 'label' => '1 to 4'], ['label' => '5 or more']]],
            ['key' => 'prime', 'label' => 'Prime', 'attribute' => 'is_prime', 'values' => ['1' => 'Prime'], 'otherwise' => 'Not on Prime'],
        ]]);
        Mail::fake();
        [$new] = $this->people(1, 'new', ['sessions_done' => 0, 'is_prime' => false]);
        // On our list for something else, so neither of these is known.
        $this->people(1, 'reader');
        [$regular] = $this->people(1, 'reg', ['sessions_done' => 9, 'is_prime' => true]);
        $regular->update(['email' => 'reg1@gmail.com']);
        $broadcast = $this->broadcast(['status' => 'draft', 'started_at' => null, 'completed_at' => null, 'forecast' => null]);
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->headers);
        $broadcast->recipients()->where('person_id', $regular->id)->sole()->message->update(['clicked_at' => now()]);
        $new->update(['attributes' => ['sessions_done' => 3]]);

        $groups = collect($this->insights($broadcast)['groups'])->keyBy('key');

        $this->assertSame(['5 or more' => 1, 'None yet' => 0, 'Not known' => 0], collect($groups['sessions']['rows'])->pluck('clicked', 'name')->sortKeys()->all());
        $this->assertSame(['Not known', 'Not on Prime', 'Prime'], collect($groups['prime']['rows'])->pluck('name')->sort()->values()->all());
        $this->assertSame(['Gmail', 'Other'], collect($groups['mailbox']['rows'])->pluck('name')->sort()->values()->all());
        $this->assertSame(['Yahoo', 'Other'], [PersonTraits::mailbox('a@yahoo.co.uk'), PersonTraits::mailbox('nonsense')]);
    }

    public function test_people_left_out_show_what_the_message_caused(): void
    {
        $booked = $this->event('session_booked');
        $funded = $this->event('wallet_funded', money: true);
        $broadcast = $this->broadcast(['goal_event_id' => $booked->id, 'goal_window_days' => 7, 'holdout_percent' => 50, 'started_at' => now()->subDays(8)]);
        $sent = $this->people(100, 's');
        $left = $this->people(100, 'l');
        $sent->each(fn ($person) => $this->deliver($broadcast, $person, [], ['sent_at' => now()->subDays(8)]));
        $left->each(fn ($person) => $broadcast->recipients()->create(['person_id' => $person->id, 'status' => BroadcastRecipient::STATUS_HOLDOUT]));
        $sent->take(30)->each(fn ($person) => $this->did($booked, $person, now()->subDays(7)));
        $left->take(10)->each(fn ($person) => $this->did($booked, $person, now()->subDays(7)));
        $this->did($funded, $sent[0], now()->subDays(7), ['amount_minor' => 1000000, 'currency' => 'NGN']);

        $lift = $this->insights($broadcast)['lift'];

        $this->assertSame(['sent' => 100, 'holdout' => 100], $lift['people']);
        $this->assertFalse($lift['still_counting']);
        $this->assertSame(['better', 20], [$lift['goal']['verdict'], $lift['goal']['extra']]);
        $this->assertGreaterThan(0, $lift['goal']['extra_low']);
        $this->assertSame([10000, 0, 1000000], [$lift['money'][0]['sent_each'], $lift['money'][0]['holdout_each'], $lift['money'][0]['extra']]);
        $totals = app(BroadcastOutcomes::class)->totals($broadcast);
        $this->assertSame([100, 30], [$totals['recipients'], $totals['converted']], 'People left out are not part of what the message did.');
    }

    public function test_a_comparison_only_speaks_up_when_it_can(): void
    {
        $this->assertSame('too_early', BroadcastLift::compare(9, 1000, 0, 10)['verdict']);
        $this->assertSame('too_early', BroadcastLift::compare(4, 1000, 1, 100)['verdict']);
        $this->assertSame('not_clear', BroadcastLift::compare(100, 1000, 10, 100)['verdict']);
        $this->assertSame('worse', BroadcastLift::compare(20, 1000, 15, 100)['verdict']);
        $this->assertSame('better', BroadcastLift::compare(150, 1000, 0, 200)['verdict']);
    }

    public function test_the_report_page_loads_the_heavy_part_after_the_rest(): void
    {
        $broadcast = $this->broadcast();
        $this->deliver($broadcast, $this->people(1)[0], ['clicked_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()]);

        $this->get("/app/broadcasts/{$broadcast->id}", $this->headers)->assertInertia(fn (Assert $page) => $page
            ->component('Broadcasts/Show')
            ->where('counts.sent', 1)
            ->where('counts.holdout', 0)
            ->missing('insights'));

        $insights = $this->deferred("/app/broadcasts/{$broadcast->id}", 'Broadcasts/Show', 'insights');
        $this->assertSame([1, null], [$insights['totals']['clicked'], $insights['lift']]);
        $this->assertCount(24, $insights['timing']['hours']);

        $this->get('/app/broadcasts', $this->headers)->assertInertia(fn (Assert $page) => $page->where('broadcasts.0.stats.clicked', 1)->where('broadcasts.0.needs_goal', false));
    }
}
