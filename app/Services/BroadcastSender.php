<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Jobs\SendBroadcastRecipient;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;

class BroadcastSender
{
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

            $now = now();
            $locked->recipients()->insertOrIgnore($personIds->map(fn ($id) => [
                'broadcast_id' => $locked->id,
                'person_id' => $id,
                'variant' => $variants[$id] ?? null,
                'status' => isset($held[$id]) ? BroadcastRecipient::STATUS_HELD : 'queued',
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
            $locked->update(['status' => 'sending', 'started_at' => $now]);

            return $locked->recipients()->where('status', 'queued')->pluck('id')->all();
        });

        $this->dispatch($recipientIds, $afterResponse);

        return count($recipientIds);
    }

    /** Queue a finished broadcast's failed recipients again. */
    public function retryFailed(Broadcast $broadcast, bool $afterResponse = false): int
    {
        $recipientIds = DB::transaction(function () use ($broadcast): array {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);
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
     * Send one version to everyone an A/B test group held back. It runs once:
     * the held rows take the version, are marked as the winner's send (so the
     * test's own results stay as they were) and go out like any other send.
     *
     * The broadcast completed when the test group finished; this puts it back
     * to sending until the rest are through.
     */
    public function sendWinner(Broadcast $broadcast, string $variant, bool $afterResponse = false): int
    {
        $recipientIds = DB::transaction(function () use ($broadcast, $variant): array {
            $locked = Broadcast::query()->with('variants')->lockForUpdate()->findOrFail($broadcast->id);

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
            ->filter(fn (Broadcast $broadcast) => $broadcast->started_at?->copy()->addHours($broadcast->ab_winner_after_hours)->lte(now()))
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
                    // A person sent it between the query and here.
                }
            });

        return [$sent, $skipped];
    }

    /** @param  array<int, int>  $recipientIds */
    protected function dispatch(array $recipientIds, bool $afterResponse): void
    {
        $send = function () use ($recipientIds): void {
            // On the sync queue a job that throws rethrows here after its
            // failed() handler already recorded the failure — swallow and keep
            // dispatching, or the first bad recipient strands every one after
            // it as 'queued' and the broadcast never leaves 'sending' (retry and
            // send both refuse that state, so there would be no way out).
            foreach ($recipientIds as $id) {
                try {
                    SendBroadcastRecipient::dispatch($id);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            }
        };

        $afterResponse ? app()->terminating($send) : $send();
    }
}
