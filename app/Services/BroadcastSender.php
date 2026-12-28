<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Jobs\SendBroadcastRecipient;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;

class BroadcastSender
{
    /** A recipient whose send was cut off before we heard back from the provider. */
    public const CUT_OFF_ERROR = 'Cut off mid-send, so it may or may not have arrived. A retry could send it twice.';

    /** Recipient rows written per statement when a send starts. */
    protected const WRITE_CHUNK = 1000;

    /**
     * Queue a draft broadcast for every current member of its segment.
     *
     * $afterResponse holds the per-recipient dispatches until the response
     * has gone out. On a sync queue they otherwise run inside the request, and
     * a large audience keeps an API caller (an MCP client) waiting until it
     * times out mid-send.
     */
    public function send(Broadcast $broadcast, bool $afterResponse = false): int
    {
        $this->refuseUnusableLinks($broadcast);

        $recipientIds = DB::transaction(function () use ($broadcast): array {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['broadcast' => 'This broadcast has already been sent.']);
            }

            $personIds = $locked->segment->people()->pluck('people.id');

            if ($personIds->isEmpty()) {
                throw ValidationException::withMessages(['broadcast' => 'The selected segment has no members.']);
            }

            // Under an A/B test each person is given their version now, so a
            // retry or a redelivered job sends them the same one again. With a
            // test group, everyone outside it is held for the winner instead:
            // a row with no version that the send job ignores.
            [$variants, $held] = app(BroadcastVariants::class)->split($locked, $personIds);
            $held = array_flip($held);

            // In batches: one statement for the whole audience binds six
            // values a person, and MySQL refuses more than 65,535 in one.
            $now = now();
            foreach ($personIds->chunk(self::WRITE_CHUNK) as $chunk) {
                $locked->recipients()->insertOrIgnore($chunk->map(fn ($id) => [
                    'broadcast_id' => $locked->id,
                    'person_id' => $id,
                    'variant' => $variants[$id] ?? null,
                    'status' => isset($held[$id]) ? BroadcastRecipient::STATUS_HELD : 'queued',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }
            $locked->update(['status' => 'sending', 'started_at' => $now]);

            return $locked->recipients()->where('status', 'queued')->pluck('id')->all();
        });

        $this->dispatch($recipientIds, $afterResponse);

        return count($recipientIds);
    }

    /** Queue a finished broadcast's failed recipients again. */
    public function retryFailed(Broadcast $broadcast, bool $afterResponse = false): int
    {
        $this->refuseUnusableLinks($broadcast);

        $recipientIds = DB::transaction(function () use ($broadcast): array {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);
            if ($locked->isPaused()) {
                throw ValidationException::withMessages(['broadcast' => 'This broadcast is paused. Unpause it and let it finish, then retry.']);
            }
            if ($locked->status !== 'completed') {
                throw ValidationException::withMessages(['broadcast' => 'Wait for the current send to finish before retrying.']);
            }

            $ids = $locked->recipients()->where('status', 'failed')->pluck('id');
            if ($ids->isEmpty()) {
                throw ValidationException::withMessages(['broadcast' => 'There are no failed recipients to retry.']);
            }

            $locked->recipients()->whereKey($ids)->update(['status' => 'queued', 'error' => null]);
            $locked->update(['status' => 'sending', 'completed_at' => null]);

            return $ids->all();
        });

        $this->dispatch($recipientIds, $afterResponse);

        return count($recipientIds);
    }

    /**
     * Stop a broadcast partway. Recipients not sent to yet stay `queued` (or
     * `held` for an A/B winner) and nothing picks them up until unpause().
     * A message already on its way to the provider still goes.
     *
     * A broadcast whose test group is through can be paused too, which stops
     * the winner going out on its own.
     *
     * @return int people who are queued and now won't get it until it is unpaused
     */
    public function pause(Broadcast $broadcast): int
    {
        return DB::transaction(function () use ($broadcast): int {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);

            if ($locked->isPaused()) {
                throw ValidationException::withMessages(['broadcast' => 'This broadcast is already paused.']);
            }
            if (! $locked->canBePaused()) {
                throw ValidationException::withMessages(['broadcast' => "This broadcast isn't going out right now, so there is nothing to pause."]);
            }

            $locked->update(['status' => 'paused', 'paused_at' => now()]);

            return $locked->recipients()->where('status', 'queued')->count();
        });
    }

    /**
     * Carry on from where pause() stopped. Only people still queued are sent
     * to, so nobody it already reached gets it again.
     *
     * @return int people it is now going out to
     */
    public function unpause(Broadcast $broadcast, bool $afterResponse = false): int
    {
        $this->refuseUnusableLinks($broadcast);

        $recipientIds = DB::transaction(function () use ($broadcast): array {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);

            if (! $locked->isPaused()) {
                throw ValidationException::withMessages(['broadcast' => "This broadcast isn't paused."]);
            }

            // No paused_at when the status was set in the database rather than
            // by pause(): how long it was paused isn't known, so none is added.
            $now = now();
            $locked->update([
                'status' => 'sending',
                'paused_at' => null,
                'unpaused_at' => $now,
                'paused_seconds' => $locked->paused_seconds + ($locked->paused_at ? max(0, $now->getTimestamp() - $locked->paused_at->getTimestamp()) : 0),
            ]);

            return $locked->recipients()->where('status', 'queued')->pluck('id')->all();
        });

        // Paused while it waited for an A/B winner: nobody is left to send to
        // now, so it goes straight back to waiting.
        $this->completeIfFinished($broadcast->id);

        // On a worker queue the jobs from before the pause ran and did
        // nothing, so everyone still queued needs a new one.
        $this->dispatch($recipientIds, $afterResponse);

        return count($recipientIds);
    }

    /**
     * Send one version to everyone an A/B test group held back. It runs once:
     * the held rows take the version, are marked as the winner's send (so the
     * test's own results stay as they were) and go out like any other send.
     *
     * The broadcast completed when the test group finished; this puts it back
     * to sending until the rest are through.
     */
    public function sendWinner(Broadcast $broadcast, string $variant, bool $afterResponse = false): int
    {
        $this->refuseUnusableLinks($broadcast);

        $recipientIds = DB::transaction(function () use ($broadcast, $variant): array {
            $locked = Broadcast::query()->with('variants')->lockForUpdate()->findOrFail($broadcast->id);

            if ($locked->isPaused()) {
                throw ValidationException::withMessages(['broadcast' => 'This broadcast is paused. Unpause it before you send the winner.']);
            }

            if (! $locked->variants->contains('key', $variant)) {
                throw ValidationException::withMessages(['variant' => "This broadcast has no version {$variant}."]);
            }

            $ids = $locked->recipients()->where('status', BroadcastRecipient::STATUS_HELD)->pluck('id');
            if ($ids->isEmpty()) {
                throw ValidationException::withMessages(['broadcast' => 'No one is waiting for the winner. It may already have been sent.']);
            }

            $now = now();
            $locked->recipients()->whereKey($ids)->update(['status' => 'queued', 'variant' => $variant, 'winner_send' => true, 'updated_at' => $now]);
            $locked->update(['status' => 'sending', 'completed_at' => null, 'ab_winner' => $variant, 'ab_winner_sent_at' => $now]);

            return $ids->all();
        });

        $this->dispatch($recipientIds, $afterResponse);

        return count($recipientIds);
    }

    /**
     * For broadcasts set to pick their own winner: once the wait is over and
     * the test group has finished, send the leading version to the rest. When
     * no version is ahead, nothing is sent; the choice is left to a person and
     * the report says so. Called from engage:tick.
     *
     * @return array{0: int, 1: int} winners sent, broadcasts left for a person
     */
    public function sendDueWinners(): array
    {
        $sent = 0;
        $skipped = 0;
        $variants = app(BroadcastVariants::class);

        Broadcast::query()
            ->with('variants')
            ->where('status', 'completed')
            ->whereNotNull('ab_winner_after_hours')
            ->whereNull('ab_winner')
            ->whereNull('ab_winner_auto_skipped_at')
            ->whereHas('recipients', fn ($query) => $query->where('status', BroadcastRecipient::STATUS_HELD))
            ->get()
            ->filter(fn (Broadcast $broadcast) => $broadcast->winnerDueAt()?->lte(now()))
            ->each(function (Broadcast $broadcast) use ($variants, &$sent, &$skipped): void {
                $leading = $variants->results($broadcast)['leading'] ?? null;
                if ($leading === null) {
                    $broadcast->update(['ab_winner_auto_skipped_at' => now()]);
                    $skipped++;

                    return;
                }

                try {
                    $this->sendWinner($broadcast, $leading);
                    $sent++;
                } catch (ValidationException) {
                    // A person sent it, or paused the broadcast, between the
                    // query and here; or email is on hold and the next run
                    // tries again.
                }
            });

        return [$sent, $skipped];
    }

    /**
     * Finish broadcasts that stopped partway, and drain the ones handed to
     * the tick. Called from engage:tick.
     *
     * On a sync queue every send runs inside the process that dispatched it.
     * A web request is killed after a minute or so, which used to strand a
     * large broadcast: the rest of its recipients stayed `queued`, the one
     * being sent stayed `sending`, and the broadcast stayed `sending` with no
     * way out (retry refuses it). So on a sync queue the tick sends whatever
     * is still queued, in batches small enough to finish before the next run.
     * On a real queue it only steps in once a broadcast's recipients have not
     * moved for `stalled_after_minutes`: their jobs were lost.
     *
     * A recipient left `sending` that long was cut off mid-send. If its
     * message reached the provider it is marked sent; otherwise it is failed
     * with a reason and is never re-sent on its own, because the provider may
     * have taken it before the process died. Once nothing is left to send the
     * broadcast completes, so its failures can be retried.
     *
     * @return array{0: int, 1: int, 2: int} recipients sent or re-dispatched, cut off, given up on
     */
    public function resumeStalled(): array
    {
        $settings = (array) config('trigger-engage-server.broadcasts', []);
        $idleSince = now()->subMinutes(max(1, (int) ($settings['stalled_after_minutes'] ?? 10)));
        $giveUpHours = max(1, (int) ($settings['give_up_after_hours'] ?? 24));
        $giveUpBefore = now()->subHours($giveUpHours);
        $perTick = max(1, (int) ($settings['per_tick'] ?? 100));
        $deadline = microtime(true) + max(1, (int) ($settings['tick_seconds'] ?? 40));
        $inline = $this->runsInline();
        // An email sent from here would carry links only this server can
        // open, so email broadcasts wait, queued, until that is put right.
        $links = app(EmailLinks::class);
        $unusableRoot = $links->unusableRoot();

        // Read each broadcast's stall clock before settling anything. Settling
        // a cut-off send writes to its row, and measured after that a send
        // stalled for weeks looks as if it just moved, so its queued
        // recipients would get news long after it mattered.
        $broadcasts = Broadcast::query()
            ->where('status', 'sending')
            ->withMax('recipients as last_moved_at', 'updated_at')
            ->orderBy('id')
            ->get();

        $cutOff = $this->settleInterruptedSends($idleSince);
        $resumed = 0;
        $givenUp = 0;

        $broadcasts
            ->each(function (Broadcast $broadcast) use ($idleSince, $giveUpBefore, $giveUpHours, $perTick, $deadline, $inline, $links, $unusableRoot, &$resumed, &$givenUp): bool {
                // Paused since the list above was read.
                if (Broadcast::query()->whereKey($broadcast->id)->value('status') !== 'sending') {
                    return true;
                }

                $lastMoved = $broadcast->last_moved_at ? Carbon::parse($broadcast->last_moved_at) : $broadcast->started_at;
                // Time spent paused is not a stall: without this, unpausing
                // after a day would give up on everyone still queued.
                if ($broadcast->unpaused_at && (! $lastMoved || $broadcast->unpaused_at->gt($lastMoved))) {
                    $lastMoved = $broadcast->unpaused_at;
                }
                $queued = $broadcast->recipients()->where('status', 'queued');
                $onHold = $unusableRoot !== null && $broadcast->channel === 'email';

                if ($lastMoved && $lastMoved->lt($giveUpBefore)) {
                    // Too late to send on its own: news from days ago should
                    // only go out if a person decides it still should.
                    $givenUp += $queued->update([
                        'status' => 'failed',
                        'error' => "Not sent: this send stalled for over {$giveUpHours} hours, so it was held back rather than arriving late. Retry to send it now.",
                    ]);
                } elseif ($onHold) {
                    if ((clone $queued)->exists()) {
                        $links->report($unusableRoot);
                    }
                } elseif ($resumed < $perTick && microtime(true) < $deadline && ($inline || ! $lastMoved || $lastMoved->lte($idleSince))) {
                    $ids = $queued->orderBy('id')->limit($perTick - $resumed)->pluck('id');

                    if (! $inline) {
                        // A backed-up queue may still hold the original jobs.
                        // Touching the rows waits another full window before
                        // these are re-dispatched again; the job's claim makes
                        // a duplicate harmless either way.
                        BroadcastRecipient::query()->toBase()->whereIn('id', $ids)->where('status', 'queued')->update(['updated_at' => now()]);
                    }

                    foreach ($ids as $id) {
                        if (microtime(true) >= $deadline) {
                            break;
                        }
                        $this->dispatchOne((int) $id);
                        $resumed++;
                    }
                }

                $this->completeIfFinished($broadcast->id);

                return true;
            });

        // A paused broadcast whose last send was cut off has nothing left to
        // unpause.
        if ($cutOff > 0) {
            Broadcast::query()->where('status', 'paused')->pluck('id')->each(fn ($id) => $this->completeIfFinished((int) $id));
        }

        return [$resumed, $cutOff, $givenUp];
    }

    /**
     * Settle recipients a dead process left `sending`.
     *
     * Takes CarbonInterface, not Carbon: an embedding host may have called
     * Date::use(CarbonImmutable::class), and then now() is immutable.
     */
    protected function settleInterruptedSends(CarbonInterface $idleSince): int
    {
        $settled = 0;

        BroadcastRecipient::query()
            ->with('message:id,status,sent_at,error')
            ->where('status', 'sending')
            ->where('updated_at', '<=', $idleSince)
            ->orderBy('id')
            ->each(function (BroadcastRecipient $recipient) use (&$settled): void {
                $message = $recipient->message;
                $changes = match ($message?->status) {
                    'sent', 'delivered' => ['status' => 'sent', 'sent_at' => $message->sent_at ?? $recipient->updated_at, 'error' => null],
                    'failed' => ['status' => 'failed', 'error' => $message->error ?: 'Delivery failed.'],
                    default => ['status' => 'failed', 'error' => self::CUT_OFF_ERROR],
                };

                // Only if nothing touched the row since it was read.
                $settled += BroadcastRecipient::query()
                    ->whereKey($recipient->id)
                    ->where('status', 'sending')
                    ->where('updated_at', $recipient->updated_at)
                    ->update($changes);
            }, 500);

        return $settled;
    }

    /**
     * Complete a broadcast once nobody is left to send to.
     *
     * A paused one completes too when the message that was in flight turned
     * out to be the last. Not when people are held for an A/B winner, though:
     * completed is the state the tick sends winners from, so completing it
     * would undo the pause.
     */
    public function completeIfFinished(int $broadcastId): void
    {
        DB::transaction(function () use ($broadcastId): void {
            $locked = Broadcast::query()->lockForUpdate()->find($broadcastId);
            if (! $locked || ! in_array($locked->status, ['sending', 'paused'], true)) {
                return;
            }

            $unfinished = $locked->isPaused() ? ['queued', 'sending', BroadcastRecipient::STATUS_HELD] : ['queued', 'sending'];
            if ($locked->recipients()->whereIn('status', $unfinished)->exists()) {
                return;
            }

            // paused_at only when it was paused, so a host that has pulled this
            // code but not migrated yet can still finish its sends.
            $locked->update([
                'status' => 'completed',
                'completed_at' => $locked->completed_at ?? now(),
                ...($locked->isPaused() ? ['paused_at' => null] : []),
            ]);
        });
    }

    /**
     * Refuse to queue an email whose links would only open on this server,
     * while the draft, the failures or the held group are still untouched.
     */
    protected function refuseUnusableLinks(Broadcast $broadcast): void
    {
        if ($broadcast->channel !== 'email') {
            return;
        }

        $links = app(EmailLinks::class);

        if (($root = $links->unusableSendingRoot()) !== null) {
            throw ValidationException::withMessages(['broadcast' => $links->sendRefusal($root)]);
        }
    }

    /**
     * True when a dispatched job runs in the dispatching process (sync, or
     * deferred until its response is sent) rather than on a worker.
     */
    public function runsInline(): bool
    {
        $connection = config('queue.default');

        return in_array(config("queue.connections.{$connection}.driver"), ['sync', 'deferred'], true);
    }

    /** @param  array<int, int>  $recipientIds */
    protected function dispatch(array $recipientIds, bool $afterResponse): void
    {
        $inline = $this->runsInline();
        $settings = (array) config('trigger-engage-server.broadcasts', []);

        // Too many to send inside one request before it is killed: leave them
        // queued and engage:tick sends them in batches.
        if ($inline && count($recipientIds) > max(0, (int) ($settings['sync_inline_max'] ?? 20))) {
            return;
        }

        $send = function () use ($recipientIds, $inline, $settings): void {
            $deadline = $inline ? microtime(true) + max(1, (int) ($settings['sync_inline_seconds'] ?? 20)) : null;

            foreach ($recipientIds as $id) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return; // A slow provider: the tick sends the rest.
                }
                $this->dispatchOne($id);
            }
        };

        $afterResponse ? app()->terminating($send) : $send();
    }

    /**
     * On the sync queue a job that throws rethrows here after its failed()
     * handler already recorded the failure. Swallow it and keep going, or the
     * first bad recipient would stop every one after it.
     */
    protected function dispatchOne(int $id): void
    {
        try {
            SendBroadcastRecipient::dispatch($id);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
