<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Jobs\SendBroadcastRecipient;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastSender;

/**
 * On a sync queue a broadcast used to send inside the web request that
 * started it, and the request was killed partway through a large audience:
 * the rest stayed queued, the broadcast stayed `sending`, and retry refused
 * it. These cover the way out (engage:tick) and the handoff to it.
 */
class BroadcastResumeTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    public function test_a_456_person_dashboard_send_on_a_sync_queue_is_finished_by_the_tick(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $headers = $this->authHeaders($workspace, $key);
        foreach (range(1, 456) as $n) {
            Person::create(['workspace_id' => $workspace->id, 'external_id' => "p{$n}", 'email' => "p{$n}@example.com"]);
        }
        $broadcast = $this->makeBroadcast($workspace, 'draft');
        config(['trigger-engage-server.broadcasts.per_tick' => 200]);

        // The request only records who it is for; nothing is sent inside it.
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('sending', $broadcast->refresh()->status);
        $this->assertSame(456, $broadcast->recipients()->where('status', 'queued')->count());
        $this->assertSame(0, Message::query()->count());

        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame(200, $broadcast->recipients()->where('status', 'sent')->count());
        $this->assertSame('sending', $broadcast->refresh()->status);

        $this->artisan('engage:tick')->assertSuccessful();
        $this->artisan('engage:tick')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame('completed', $broadcast->status);
        $this->assertNotNull($broadcast->completed_at);
        $this->assertSame(456, $broadcast->recipients()->where('status', 'sent')->count());
        $this->assertSame(456, Message::query()->count());
    }

    public function test_a_small_send_on_a_sync_queue_still_goes_out_at_once(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $this->makePeople($workspace, 3);
        $broadcast = $this->makeBroadcast($workspace, 'draft');

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->authHeaders($workspace, $key))->assertRedirect();

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(3, $broadcast->recipients()->where('status', 'sent')->count());
    }

    public function test_stranded_queued_recipients_are_sent_by_the_tick_and_the_broadcast_completes(): void
    {
        [$workspace] = $this->makeWorkspace();
        $people = $this->makePeople($workspace, 5);
        $broadcast = $this->makeBroadcast($workspace, 'sending');
        // The request died after two: the rest were never dispatched.
        $this->addRecipients($broadcast, $people->take(2), 'sent', now()->subHour());
        $this->addRecipients($broadcast, $people->slice(2), 'queued', now()->subHour());

        $this->artisan('engage:tick')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame('completed', $broadcast->status);
        $this->assertSame(5, $broadcast->recipients()->where('status', 'sent')->count());
        $this->assertSame(3, Message::query()->count(), 'Only the stranded three are sent; the two already sent are not sent again.');
    }

    public function test_a_send_cut_off_mid_way_is_failed_with_a_reason_so_it_can_be_retried(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        [$cutOff, $reachedProvider, $queued] = $this->makePeople($workspace, 3)->all();
        $broadcast = $this->makeBroadcast($workspace, 'sending');

        $this->addRecipients($broadcast, collect([$queued]), 'queued', now()->subMinutes(20));
        $unsent = $this->addRecipients($broadcast, collect([$cutOff]), 'sending', now()->subMinutes(20))->sole();
        $unsent->forceFill(['message_id' => $this->makeMessage($workspace, $cutOff, 'queued')->id])->saveQuietly();
        $sent = $this->addRecipients($broadcast, collect([$reachedProvider]), 'sending', now()->subMinutes(20))->sole();
        $sent->forceFill(['message_id' => $this->makeMessage($workspace, $reachedProvider, 'sent')->id])->saveQuietly();
        $this->backdate($unsent->id, $sent->id);

        $this->artisan('engage:tick')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame('completed', $broadcast->status);
        $this->assertSame(['failed', BroadcastSender::CUT_OFF_ERROR], [$unsent->refresh()->status, $unsent->error]);
        $this->assertSame('sent', $sent->refresh()->status, 'Its message reached the provider, so it counts as sent.');
        $this->assertSame(1, $broadcast->recipients()->where('status', 'failed')->count());

        // Completed, so a person can now choose to retry it.
        $this->post("/app/broadcasts/{$broadcast->id}/retry-failed", [], $this->authHeaders($workspace, $key))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('sent', $unsent->refresh()->status);
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    public function test_a_send_still_in_flight_is_left_alone(): void
    {
        [$workspace] = $this->makeWorkspace();
        $broadcast = $this->makeBroadcast($workspace, 'sending');
        $recipient = $this->addRecipients($broadcast, $this->makePeople($workspace, 1), 'sending', now()->subMinute())->sole();

        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame('sending', $recipient->refresh()->status);
        $this->assertNull($recipient->error);
        $this->assertSame('sending', $broadcast->refresh()->status);
    }

    public function test_a_send_stalled_past_the_give_up_window_is_failed_rather_than_sent_late(): void
    {
        [$workspace] = $this->makeWorkspace();
        $people = $this->makePeople($workspace, 3);
        $broadcast = $this->makeBroadcast($workspace, 'sending', startedAt: now()->subDays(30));
        $this->addRecipients($broadcast, $people->take(1), 'sent', now()->subDays(30));
        $this->addRecipients($broadcast, $people->slice(1), 'queued', now()->subDays(30));

        $this->artisan('engage:tick')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame('completed', $broadcast->status);
        $this->assertSame(0, Message::query()->count());
        $failed = $broadcast->recipients()->where('status', 'failed')->get();
        $this->assertCount(2, $failed);
        $this->assertStringContainsString('stalled for over 24 hours', $failed->first()->error);
    }

    /**
     * Settling a cut-off send writes to its row. Measured after that, the
     * stall clock read "just moved", and on Mytherapist.ng a broadcast stalled
     * for a month sent its 20 queued recipients a notice about a date that had
     * already passed. The clock has to be read before anything is settled.
     */
    public function test_settling_a_cut_off_send_does_not_restart_the_stall_clock(): void
    {
        [$workspace] = $this->makeWorkspace();
        [$sent, $cutOffPerson, $first, $second] = $this->makePeople($workspace, 4)->all();
        $broadcast = $this->makeBroadcast($workspace, 'sending', startedAt: now()->subDays(29));

        $this->addRecipients($broadcast, collect([$sent]), 'sent', now()->subDays(29));
        $cutOff = $this->addRecipients($broadcast, collect([$cutOffPerson]), 'sending', now()->subDays(29))->sole();
        $cutOff->forceFill(['message_id' => $this->makeMessage($workspace, $cutOffPerson, 'queued')->id])->saveQuietly();
        BroadcastRecipient::query()->toBase()->where('id', $cutOff->id)->update(['updated_at' => now()->subDays(29)]);
        $queued = $this->addRecipients($broadcast, collect([$first, $second]), 'queued', now()->subDays(29));

        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame(['failed', BroadcastSender::CUT_OFF_ERROR], [$cutOff->refresh()->status, $cutOff->error]);
        foreach ($queued as $recipient) {
            $recipient->refresh();
            $this->assertSame('failed', $recipient->status, 'A month-old send is held back, not sent late.');
            $this->assertStringContainsString('stalled for over 24 hours', $recipient->error);
        }
        $this->assertSame(1, Message::query()->count(), 'Nothing new was sent.');
        $this->assertSame('completed', $broadcast->refresh()->status);
    }

    public function test_on_a_worker_queue_the_tick_only_redispatches_broadcasts_that_stopped_moving(): void
    {
        config(['queue.default' => 'database']);
        Bus::fake([SendBroadcastRecipient::class]);
        [$workspace] = $this->makeWorkspace();
        $people = $this->makePeople($workspace, 4);

        $moving = $this->makeBroadcast($workspace, 'sending');
        $this->addRecipients($moving, $people->take(1), 'sent', now()->subMinute());
        $this->addRecipients($moving, $people->slice(1, 1), 'queued', now()->subMinutes(30));
        $stopped = $this->makeBroadcast($workspace, 'sending');
        $lost = $this->addRecipients($stopped, $people->slice(2), 'queued', now()->subMinutes(30));

        $this->artisan('engage:tick')->assertSuccessful();

        Bus::assertDispatchedTimes(SendBroadcastRecipient::class, 2);
        foreach ($lost as $recipient) {
            Bus::assertDispatched(SendBroadcastRecipient::class, fn ($job) => $job->recipientId === $recipient->id);
        }

        // Re-dispatched once per idle window, not on every run.
        $this->artisan('engage:tick')->assertSuccessful();
        Bus::assertDispatchedTimes(SendBroadcastRecipient::class, 2);
    }

    /**
     * Mytherapist.ng calls Date::use(CarbonImmutable::class), so now() is a
     * CarbonImmutable there. A parameter typed Illuminate\Support\Carbon threw
     * a TypeError on every tick, and the tick swallows it to keep its other
     * work going: on production a 114-person broadcast sat at 0 sent.
     */
    public function test_the_tick_sends_and_settles_broadcasts_on_a_host_that_uses_immutable_dates(): void
    {
        Date::use(CarbonImmutable::class);

        try {
            [$workspace] = $this->makeWorkspace();
            $people = $this->makePeople($workspace, 5);

            $waiting = $this->makeBroadcast($workspace, 'sending');
            $this->addRecipients($waiting, $people->take(3), 'queued', now()->subMinute());
            $cutOff = $this->addRecipients($waiting, $people->slice(3, 1), 'sending', now()->subMinutes(20))->sole();

            $stale = $this->makeBroadcast($workspace, 'sending', startedAt: now()->subDays(30));
            $this->addRecipients($stale, $people->slice(4), 'queued', now()->subDays(30));

            $this->artisan('engage:tick')->assertSuccessful();

            $this->assertSame('completed', $waiting->refresh()->status);
            $this->assertSame(3, $waiting->recipients()->where('status', 'sent')->count());
            $this->assertSame(['failed', BroadcastSender::CUT_OFF_ERROR], [$cutOff->refresh()->status, $cutOff->error]);
            $this->assertSame('completed', $stale->refresh()->status);
            $this->assertSame(1, $stale->recipients()->where('status', 'failed')->count());
            $this->assertSame(3, Message::query()->count());
        } finally {
            Date::use(Carbon::class);
        }
    }

    public function test_a_recipient_another_job_has_claimed_is_not_sent_twice(): void
    {
        [$workspace] = $this->makeWorkspace();
        $broadcast = $this->makeBroadcast($workspace, 'sending');
        $recipient = $this->addRecipients($broadcast, $this->makePeople($workspace, 1), 'sending', now())->sole();

        SendBroadcastRecipient::dispatchSync($recipient->id);

        $this->assertSame('sending', $recipient->refresh()->status);
        $this->assertSame(0, Message::query()->count());
    }

    /** @return Collection<int, Person> */
    protected function makePeople(Workspace $workspace, int $count)
    {
        return collect(range(1, $count))->map(fn ($n) => Person::create([
            'workspace_id' => $workspace->id,
            'external_id' => "person-{$n}",
            'email' => "person-{$n}@example.com",
        ]));
    }

    protected function makeBroadcast(Workspace $workspace, string $status, $startedAt = null): Broadcast
    {
        return $workspace->broadcasts()->create([
            'no_goal' => true,
            'name' => 'Town hall',
            'channel' => 'email',
            'segment_id' => $workspace->segments()->where('type', Segment::TYPE_ALL)->sole()->id,
            'template_id' => $this->makeEmailTemplate($workspace)->id,
            'channel_id' => $this->makeLogEmailChannel($workspace)->id,
            'status' => $status,
            'body' => '<p>Hello</p>',
            'started_at' => $status === 'draft' ? null : ($startedAt ?? now()->subHour()),
        ]);
    }

    /** @return Collection<int, BroadcastRecipient> */
    protected function addRecipients(Broadcast $broadcast, $people, string $status, $at)
    {
        $recipients = $people->values()->map(fn (Person $person) => $broadcast->recipients()->create([
            'person_id' => $person->id,
            'status' => $status,
            'sent_at' => $status === 'sent' ? $at : null,
        ]));
        BroadcastRecipient::query()->toBase()->whereIn('id', $recipients->pluck('id'))->update(['created_at' => $at, 'updated_at' => $at]);

        return $recipients->map->refresh();
    }

    protected function backdate(int ...$ids): void
    {
        BroadcastRecipient::query()->toBase()->whereIn('id', $ids)->update(['updated_at' => now()->subMinutes(20)]);
    }

    protected function makeMessage(Workspace $workspace, Person $person, string $status): Message
    {
        return Message::query()->create([
            'workspace_id' => $workspace->id,
            'person_id' => $person->id,
            'channel' => 'email',
            'to_address' => $person->email,
            'status' => $status,
            'sent_at' => $status === 'sent' ? now()->subMinutes(20) : null,
        ]);
    }
}
