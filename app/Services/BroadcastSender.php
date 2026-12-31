<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Events\BroadcastNeedsAttention;
use TriggerEngage\Server\Jobs\SendBroadcastRecipient;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Support\SayWhen;

class BroadcastSender
{
    /** A recipient whose send was cut off before we heard back from the provider. */
    public const CUT_OFF_ERROR = 'Cut off mid-send, so it may or may not have arrived. A retry could send it twice.';

    public const GOAL_NEEDED = 'You haven\'t chosen a goal. Choose one, or choose "No goal", then send it.';

    /** How far ahead a send can be scheduled. A year more than meant is a slip of the finger. */
    public const SCHEDULE_MONTHS_AHEAD = 12;

    /** Recipient rows written per statement when a send starts. */
    protected const WRITE_CHUNK = 1000;

    /**
     * Queue a draft broadcast for every current member of its segment. A
     * scheduled one can be sent this way too, without waiting for its time.
     *
     * $afterResponse holds the per-recipient dispatches until the response
     * has gone out. On a sync queue they otherwise run inside the request, and
     * a large audience keeps an API caller (an MCP client) waiting until it
     * times out mid-send.
     *
     * $onSchedule is engage:tick sending it because its time has come. If
     * someone cancelled it or moved the time a moment ago, nothing is sent.
     */
    public function send(Broadcast $broadcast, bool $afterResponse = false, bool $onSchedule = false): int
    {
        $this->refuseUnusableLinks($broadcast);

        // What we expect it to do, worked out before anyone gets it and kept,
        // so the report can say whether it did better or worse than that.
        $forecast = $broadcast->isUnsent() && $broadcast->segment
            ? rescue(fn () => app(BroadcastForecast::class)->for($broadcast), [])
            : [];

        $recipientIds = DB::transaction(function () use ($broadcast, $forecast, $onSchedule): ?array {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);

            if ($onSchedule && ! ($locked->isScheduled() && $locked->scheduled_at?->lte(now()))) {
                return null;
            }

            if (! $locked->isUnsent()) {
                throw ValidationException::withMessages(['broadcast' => 'This broadcast has already been sent.']);
            }

            // A host that pulled this code and hasn't migrated yet has nowhere
            // to keep a "no goal" answer, so it isn't asked for one.
            $migrated = $locked->hasInsightColumns();
            if ($migrated && ! $locked->goalIsSettled()) {
                throw ValidationException::withMessages(['goal' => self::GOAL_NEEDED]);
            }

            $personIds = $locked->segment->people()->pluck('people.id');

            if ($personIds->isEmpty()) {
                throw ValidationException::withMessages(['broadcast' => 'The selected segment has no members.']);
            }

            // Under an A/B test each person is given their version now, so a
            // retry or a redelivered job sends them the same one again. With a
            // test group, everyone outside it is held for the winner instead:
            // a row with no version that the send job ignores. The same goes
            // for anyone left out to compare with, or given a rest.
            $now = now();
            $plan = app(BroadcastPlan::class)->for($locked, $personIds, $now);

            // In batches: one statement for the whole audience binds several
            // values a person, and MySQL refuses more than 65,535 in one.
            foreach ($personIds->chunk(self::WRITE_CHUNK) as $chunk) {
                $locked->recipients()->insertOrIgnore($chunk->map(fn ($id) => [
                    'broadcast_id' => $locked->id,
                    'person_id' => $id,
                    'variant' => $plan['variants'][$id] ?? null,
                    'status' => match (true) {
                        isset($plan['resting'][$id]) => 'skipped',
                        isset($plan['holdout'][$id]) => BroadcastRecipient::STATUS_HOLDOUT,
                        isset($plan['held'][$id]) => BroadcastRecipient::STATUS_HELD,
                        default => 'queued',
                    },
                    'error' => isset($plan['resting'][$id]) ? AudienceFatigue::SKIP_REASON : null,
                    ...($locked->best_hour ? ['send_after' => $plan['send_after'][$id] ?? null] : []),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }
            $locked->update([
                'status' => 'sending',
                'started_at' => $now,
                ...($migrated ? ['forecast' => $forecast] : []),
                ...($locked->hasScheduleColumns() ? ['schedule_error' => null, ...($onSchedule ? [] : ['scheduled_at' => null])] : []),
            ]);

            return $locked->recipients()->where('status', 'queued')->pluck('id')->all();
        });

        if ($recipientIds === null) {
            return 0;
        }

        // Everyone was left out: nobody's send will finish it.
        if ($recipientIds === []) {
            $this->completeIfFinished($broadcast->id);
        }

        $this->dispatch($recipientIds, $afterResponse);

        return count($recipientIds);
    }

    /**
     * Leave a draft for engage:tick to send at a set time, or move the time of
     * one already waiting. Its content can't change while it waits. Who gets
     * it is settled when it goes out, not now.
     */
    public function schedule(Broadcast $broadcast, CarbonInterface $at): void
    {
        DB::transaction(function () use ($broadcast, $at): void {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);
            $this->refuseSchedule($locked, $at);

            $locked->update([
                'status' => Broadcast::STATUS_SCHEDULED,
                'scheduled_at' => $at->copy()->setTimezone(config('app.timezone')),
                'schedule_error' => null,
            ]);
        });
    }

    /** Throws when this broadcast can't be scheduled for this time. */
    public function refuseSchedule(Broadcast $broadcast, CarbonInterface $at): void
    {
        if (! $broadcast->isUnsent()) {
            throw ValidationException::withMessages(['broadcast' => 'This broadcast has already been sent.']);
        }
        if (! $broadcast->hasScheduleColumns()) {
            throw ValidationException::withMessages(['broadcast' => 'Scheduling needs a database update first. Run php artisan migrate on the server.']);
        }
        if ($broadcast->hasInsightColumns() && ! $broadcast->goalIsSettled()) {
            throw ValidationException::withMessages(['goal' => self::GOAL_NEEDED]);
        }
        if ($at->lte(now())) {
            throw ValidationException::withMessages(['scheduled_at' => 'That time has already passed. Choose a later one.']);
        }
        if ($at->gt(now()->addMonths(self::SCHEDULE_MONTHS_AHEAD))) {
            throw ValidationException::withMessages(['scheduled_at' => 'That is more than a year away. Check the date.']);
        }
        if ($broadcast->deadline_at && $at->gte($broadcast->deadline_at)) {
            throw ValidationException::withMessages(['scheduled_at' => 'The deadline in this message is '
                .SayWhen::at($broadcast->deadline_at, SayWhen::timezone($broadcast->workspace)).'. Choose a time before that.']);
        }
    }

    /** Take a scheduled broadcast back to being a draft. Nothing goes out. */
    public function cancelSchedule(Broadcast $broadcast): void
    {
        DB::transaction(function () use ($broadcast): void {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);

            if ($locked->status === 'draft') {
                throw ValidationException::withMessages(['broadcast' => 'This broadcast is not scheduled, so there is nothing to cancel.']);
            }
            if (! $locked->isScheduled()) {
                throw ValidationException::withMessages(['broadcast' => 'This broadcast has already started going out, so it is too late to cancel. You can pause it.']);
            }

            $locked->update(['status' => 'draft', 'scheduled_at' => null]);
        });
    }

    /**
     * Send the broadcasts whose time has come. Called from engage:tick.
     *
     * One that can't go out goes back to being a draft that says why, and the
     * host is told, because whoever scheduled it isn't watching. The same
     * happens to one found long after its time (the scheduler was down): a
     * message planned for the evening does more harm than good at 3am.
     *
     * @return array{0: int, 1: int} broadcasts started, broadcasts that could not go out
     */
    public function sendDueScheduled(): array
    {
        $started = 0;
        $missed = 0;
        $graceMinutes = max(1, (int) config('trigger-engage-server.broadcasts.schedule_grace_minutes', 60));

        // Compared here and not in the query, so a host without the column
        // yet, which can't have any, doesn't fail every minute.
        Broadcast::query()
            ->with('workspace', 'segment')
            ->where('status', Broadcast::STATUS_SCHEDULED)
            ->orderBy('id')
            ->get()
            ->filter(fn (Broadcast $broadcast) => $broadcast->scheduled_at?->lte(now()))
            ->sortBy('scheduled_at')
            ->each(function (Broadcast $broadcast) use ($graceMinutes, &$started, &$missed): void {
                try {
                    $late = $broadcast->scheduled_at->lt(now()->subMinutes($graceMinutes));
                    $onHold = $broadcast->channel === 'email' && app(EmailLinks::class)->unusableSendingRoot() !== null;

                    $why = match (true) {
                        (bool) $broadcast->deadline_at?->lte(now()) => 'The deadline in this message had already passed by then. Change the deadline, then send it or choose another time.',
                        // Email on hold is often put right within minutes, so
                        // it gets the same time to recover as a late start.
                        $late && $onHold => 'Emails were on hold at that time because the links in them had a problem. Once the links are fixed, you can send this one or choose another time.',
                        $late => 'Trigger Engage was down at that time. By the time it came back, the time you chose had already passed. You can send it now or choose another time.',
                        ! $onHold && ! $broadcast->segment?->people()->exists() => 'There was nobody in “'.$broadcast->segment?->name.'” at that time. Check the segment, then send it or choose another time.',
                        default => null,
                    };

                    if ($why === null) {
                        if (! $onHold && $this->send($broadcast, onSchedule: true) > 0) {
                            $started++;
                        }

                        return;
                    }
                } catch (ValidationException $exception) {
                    $why = (string) collect($exception->errors())->flatten()->first();
                } catch (\Throwable $exception) {
                    // Still scheduled unless it had started, so the next run
                    // tries again, and the others still get theirs.
                    report($exception);

                    return;
                }

                if ($this->missSchedule($broadcast, $why)) {
                    $missed++;
                }
            });

        return [$started, $missed];
    }

    protected function missSchedule(Broadcast $broadcast, string $why): bool
    {
        // Only while it is still waiting for the same time: someone may have
        // cancelled it, moved it or sent it since it was read.
        $updated = Broadcast::query()
            ->whereKey($broadcast->id)
            ->where('status', Broadcast::STATUS_SCHEDULED)
            ->where('scheduled_at', $broadcast->scheduled_at)
            ->update(['status' => 'draft', 'schedule_error' => mb_substr($why, 0, 500)]);

        if ($updated === 0) {
            return false;
        }

        rescue(fn () => BroadcastNeedsAttention::dispatch($broadcast->refresh(), 'not_sent'));

        return true;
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
                // It stopped itself, and a person has looked and wants it to
                // carry on. Stopping again a minute later for the same reason
                // would only fight them.
                ...($locked->brake_reason ? ['brakes_off' => true] : []),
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
            foreach ($ids->chunk(self::WRITE_CHUNK) as $chunk) {
                $locked->recipients()->whereKey($chunk)->update(['status' => 'queued', 'variant' => $variant, 'winner_send' => true, 'updated_at' => $now]);
            }
            $this->scheduleForBestHour($locked, $ids, $now);
            $locked->update(['status' => 'sending', 'completed_at' => null, 'ab_winner' => $variant, 'ab_winner_sent_at' => $now]);

            return $ids->all();
        });

        $this->dispatch($recipientIds, $afterResponse);

        return count($recipientIds);
    }

    /**
     * For broadcasts set to pick their own winner: once the wait is over and
     * the test group has finished, send the winning version to the rest. Only
     * a clear win counts (the report's own verdict, 95% confidence). A version
     * that is a couple of opens ahead is as likely to be the worse one, so the
     * choice is left to a person and the report says so. Called from
     * engage:tick.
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
            ->filter(fn (Broadcast $broadcast) => ! $broadcast->isSteered() && $broadcast->winnerDueAt()?->lte(now()))
            ->each(function (Broadcast $broadcast) use ($variants, &$sent, &$skipped): void {
                try {
                    $results = $variants->results($broadcast);
                    $leading = ($results['verdict'] ?? null) === 'clear' ? $results['leading'] : null;
                    if ($leading === null) {
                        $broadcast->update(['ab_winner_auto_skipped_at' => now()]);
                        BroadcastNeedsAttention::dispatch($broadcast, 'no_clear_winner');
                        $skipped++;

                        return;
                    }

                    $this->sendWinner($broadcast, $leading);
                    $sent++;
                } catch (ValidationException) {
                    // A person sent it, or paused the broadcast, between the
                    // query and here; or email is on hold and the next run
                    // tries again.
                } catch (\Throwable $exception) {
                    report($exception); // And the others still get theirs.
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
                // People whose own hour hasn't come yet are not stalled, and
                // the clock for them starts at that hour.
                $queued = $broadcast->recipients()->where('status', 'queued');
                $scheduled = (bool) $broadcast->best_hour;
                if ($scheduled) {
                    $queued->where(fn ($query) => $query->whereNull('send_after')->orWhere('send_after', '<=', now()));
                    $due = (clone $queued)->max('send_after');
                    if ($due && (! $lastMoved || Carbon::parse($due)->gt($lastMoved))) {
                        $lastMoved = Carbon::parse($due);
                    }
                }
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
                } elseif ($resumed < $perTick && microtime(true) < $deadline && ($inline || $scheduled || ! $lastMoved || $lastMoved->lte($idleSince))) {
                    // On a worker queue, someone whose hour just came has no
                    // job: the one from the start of the send found it too
                    // early. Anyone else waits until the send looks stalled.
                    if ($scheduled && ! $inline && $lastMoved?->gt($idleSince)) {
                        $queued->whereNotNull('send_after')->whereColumn('updated_at', '<', 'send_after');
                    }
                    // Whoever's hour came last goes first. When more people share
                    // an hour than can be sent to in it, the wait is theirs
                    // and not everybody else's.
                    $ids = $queued->when($scheduled, fn ($query) => $query->orderByDesc('send_after'))->orderBy('id')->limit($perTick - $resumed)->pluck('id');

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
     * Give people who were held back their own hour too, once they are let go.
     *
     * @param  Collection<int, int>  $recipientIds
     */
    public function scheduleForBestHour(Broadcast $broadcast, Collection $recipientIds, CarbonInterface $now): void
    {
        if (! $broadcast->best_hour) {
            return;
        }

        $people = $recipientIds->chunk(self::WRITE_CHUNK)
            ->flatMap(fn (Collection $chunk) => $broadcast->recipients()->whereKey($chunk->values())->toBase()->get(['id', 'person_id']))
            ->pluck('id', 'person_id');
        $schedule = app(BestHours::class)->schedule($broadcast, $people->keys()->map(fn ($id) => (int) $id)->all(), $now);

        // One statement per hour, not per person.
        $people->groupBy(fn ($id, $personId) => (string) ($schedule[$personId] ?? ''))
            ->each(fn (Collection $ids, string $at) => $ids->chunk(self::WRITE_CHUNK)
                ->each(fn (Collection $chunk) => $broadcast->recipients()->whereKey($chunk->values())->update(['send_after' => $at === '' ? null : $at])));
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

    /** People engage:tick can send to in an hour, or null when a worker queue does the sending. */
    public function perHour(): ?int
    {
        return $this->runsInline() ? max(1, (int) config('trigger-engage-server.broadcasts.per_tick', 100)) * 60 : null;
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

    /**
     * Send to recipients that were just queued, as a send does.
     *
     * @param  array<int, int>  $recipientIds
     */
    public function sendNow(array $recipientIds): void
    {
        $this->dispatch($recipientIds, false);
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
