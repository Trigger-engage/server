<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastVariant;

/**
 * A/B tests on broadcasts: storing the versions, splitting the audience
 * between them, and reading back how each one did.
 */
class BroadcastVariants
{
    public const METRICS = ['opened', 'clicked'];

    /**
     * Replace a draft's versions. Keys are given in order (A, B, C, D), so the
     * editor never has to manage them. An empty list turns the test off.
     *
     * @param  array<int, array{weight?: int|null, subject?: string|null, preheader?: string|null, body?: string|null}>  $variants
     */
    public function sync(Broadcast $broadcast, array $variants, ?string $metric = null, ?int $testPercent = null, ?int $winnerAfterHours = null): void
    {
        $variants = array_values($variants);

        if (count($variants) === 1) {
            throw ValidationException::withMessages(['variants' => 'An A/B test needs at least two versions. Add one, or turn the test off.']);
        }

        if (count($variants) > count(BroadcastVariant::KEYS)) {
            throw ValidationException::withMessages(['variants' => 'An A/B test can have at most four versions.']);
        }

        DB::transaction(function () use ($broadcast, $variants, $metric, $testPercent, $winnerAfterHours): void {
            $broadcast->variants()->delete();

            foreach ($variants as $index => $variant) {
                $isA = $index === 0;
                $broadcast->variants()->create([
                    'key' => BroadcastVariant::KEYS[$index],
                    'weight' => max(1, (int) ($variant['weight'] ?? 50)),
                    // Version A is the broadcast's own content; storing a copy
                    // here would let the two drift apart.
                    'subject' => $isA ? null : $this->blankToNull($variant['subject'] ?? null),
                    'preheader' => $isA ? null : $this->blankToNull($variant['preheader'] ?? null),
                    'body' => $isA ? null : $this->blankToNull($variant['body'] ?? null),
                ]);
            }

            $testing = $variants !== [];
            // A test group only means something under a test, and an automatic
            // winner only means something with people held back for it.
            $testPercent = $testing && $testPercent !== null && $testPercent >= 1 && $testPercent <= 99 ? $testPercent : null;
            $broadcast->update([
                'ab_metric' => $testing ? (in_array($metric, self::METRICS, true) ? $metric : null) : null,
                'ab_test_percent' => $testPercent,
                'ab_winner_after_hours' => $testPercent !== null && $winnerAfterHours ? $winnerAfterHours : null,
            ]);
        });

        $broadcast->unsetRelation('variants');
    }

    /**
     * Split an audience between the versions in proportion to their weights.
     *
     * The shares are exact (largest remainder), not a per-person coin toss: a
     * broadcast goes out once to a known list, and a 50/50 test on 9 people
     * should be 5 and 4, not whatever a hash happens to give. Who lands where is
     * still fixed for the broadcast — people are ordered by a hash of their id
     * and the broadcast's — so it never depends on the order the segment
     * returned them in.
     *
     * @param  Collection<int, int>  $personIds
     * @param  Collection<int, BroadcastVariant>  $variants
     * @return array<int, string> person id => variant key
     */
    public function assign(Broadcast $broadcast, Collection $personIds, Collection $variants): array
    {
        if ($variants->count() < 2) {
            return [];
        }

        $ordered = $personIds
            ->sortBy(fn (int $id) => sprintf('%010u|%010d', crc32($id.'|broadcast:'.$broadcast->id), $id))
            ->values();

        $total = $ordered->count();
        $weightSum = max(1, $variants->sum('weight'));
        $shares = $variants->map(fn (BroadcastVariant $variant) => $total * $variant->weight / $weightSum)->values();
        $counts = $shares->map(fn (float $share) => (int) floor($share))->all();

        $remaining = $total - array_sum($counts);
        $byRemainder = $shares->map(fn (float $share, int $index) => [$index, $share - floor($share)])
            ->sortBy([[1, 'desc'], [0, 'asc']])
            ->values();
        for ($i = 0; $i < $remaining; $i++) {
            $counts[$byRemainder[$i % $byRemainder->count()][0]]++;
        }

        $assignment = [];
        $offset = 0;
        foreach ($variants->values() as $index => $variant) {
            foreach ($ordered->slice($offset, $counts[$index]) as $personId) {
                $assignment[$personId] = $variant->key;
            }
            $offset += $counts[$index];
        }

        return $assignment;
    }

    /**
     * Split an audience for the send. Without a test group everyone gets a
     * version. With one, only that share does; the rest are held for the
     * winner.
     *
     * The test group is drawn in a different hash order from the one assign()
     * uses, so who is tested and which version they get are independent. It
     * holds at least one person per version where the audience allows, and a
     * group that would cover everyone holds no one back.
     *
     * @param  Collection<int, int>  $personIds
     * @return array{0: array<int, string>, 1: array<int, int>} person id => variant key, held person ids
     */
    public function split(Broadcast $broadcast, Collection $personIds): array
    {
        $variants = $broadcast->variants;
        $percent = $broadcast->ab_test_percent;
        if ($variants->count() < 2 || ! $percent) {
            return [$this->assign($broadcast, $personIds, $variants), []];
        }

        $ordered = $personIds
            ->sortBy(fn (int $id) => sprintf('%010u|%010d', crc32($id.'|test-group:'.$broadcast->id), $id))
            ->values();
        $size = $this->testGroupSize($broadcast, $ordered->count());

        return [
            $this->assign($broadcast, $ordered->take($size)->values(), $variants),
            $ordered->slice($size)->values()->all(),
        ];
    }

    /**
     * How many of an audience of $total get a version when the broadcast
     * sends: everyone without a test group, otherwise the group's share, never
     * fewer than one per version where the audience allows.
     */
    public function testGroupSize(Broadcast $broadcast, int $total): int
    {
        $versions = $broadcast->variants->count();
        if ($versions < 2 || ! $broadcast->ab_test_percent) {
            return $total;
        }

        return min($total, max($versions, (int) round($total * $broadcast->ab_test_percent / 100)));
    }

    /**
     * How each version did. Rates are over messages sent, since a skipped
     * person never had a chance to open anything. Opens and clicks come from
     * the provider's webhooks, so a channel that reports neither shows zero.
     *
     * @return array{metric: string, leading: string|null, variants: array<int, array<string, mixed>>}|null
     */
    public function results(Broadcast $broadcast): ?array
    {
        $broadcast->loadMissing('variants');
        if (! $broadcast->isAbTest()) {
            return null;
        }

        $rows = DB::table('broadcast_recipients')
            ->leftJoin('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->where('broadcast_recipients.broadcast_id', $broadcast->id)
            // The test's own numbers: the winner's send to everyone else would
            // swamp its version's rates and make the comparison meaningless.
            ->where('broadcast_recipients.winner_send', false)
            ->groupBy('broadcast_recipients.variant')
            ->selectRaw('broadcast_recipients.variant as variant')
            ->selectRaw('count(*) as recipients')
            ->selectRaw("sum(case when broadcast_recipients.status = 'sent' then 1 else 0 end) as sent")
            ->selectRaw("sum(case when broadcast_recipients.status = 'skipped' then 1 else 0 end) as skipped")
            ->selectRaw("sum(case when broadcast_recipients.status = 'failed' then 1 else 0 end) as failed")
            ->selectRaw('count(messages.delivered_at) as delivered')
            ->selectRaw('count(messages.opened_at) as opened')
            ->selectRaw('count(messages.clicked_at) as clicked')
            ->get()
            ->keyBy('variant');

        $metric = $broadcast->abMetric();
        $rate = fn (int $count, int $sent) => $sent > 0 ? round($count / $sent * 100, 1) : null;

        $variants = $broadcast->variants->map(function (BroadcastVariant $variant) use ($rows, $rate, $broadcast) {
            $row = $rows->get($variant->key);
            $sent = (int) ($row->sent ?? 0);
            $content = $broadcast->messageTemplate($variant->key);

            return [
                'key' => $variant->key,
                'weight' => $variant->weight,
                'subject' => $content->subject,
                'recipients' => (int) ($row->recipients ?? 0),
                'sent' => $sent,
                'skipped' => (int) ($row->skipped ?? 0),
                'failed' => (int) ($row->failed ?? 0),
                'delivered' => (int) ($row->delivered ?? 0),
                'opened' => (int) ($row->opened ?? 0),
                'clicked' => (int) ($row->clicked ?? 0),
                'open_rate' => $rate((int) ($row->opened ?? 0), $sent),
                'click_rate' => $rate((int) ($row->clicked ?? 0), $sent),
            ];
        })->values();

        return [
            'metric' => $metric,
            'leading' => $this->leading($variants, $metric === 'clicked' ? 'click_rate' : 'open_rate'),
            'variants' => $variants->all(),
            'test_group' => $this->testGroup($broadcast),
        ];
    }

    /**
     * The held-back part of the audience: how many are still waiting, which
     * version went to them, and when it goes (or went) automatically.
     *
     * @return array<string, mixed>|null
     */
    protected function testGroup(Broadcast $broadcast): ?array
    {
        if (! $broadcast->ab_test_percent) {
            return null;
        }

        $winner = DB::table('broadcast_recipients')
            ->where('broadcast_id', $broadcast->id)
            ->where('winner_send', true)
            ->selectRaw('count(*) as recipients')
            ->selectRaw("sum(case when status = 'sent' then 1 else 0 end) as sent")
            ->selectRaw("sum(case when status in ('queued', 'sending') then 1 else 0 end) as pending")
            ->first();
        $hours = $broadcast->ab_winner_after_hours;

        return [
            'percent' => $broadcast->ab_test_percent,
            'held' => $broadcast->recipients()->where('status', 'held')->count(),
            'winner' => $broadcast->ab_winner,
            'winner_sent_at' => $broadcast->ab_winner_sent_at?->toIso8601String(),
            'winner_recipients' => (int) ($winner->recipients ?? 0),
            'winner_sent' => (int) ($winner->sent ?? 0),
            'winner_pending' => (int) ($winner->pending ?? 0),
            'auto_after_hours' => $hours,
            'auto_due_at' => $hours && $broadcast->started_at ? $broadcast->started_at->copy()->addHours($hours)->toIso8601String() : null,
            'auto_skipped_at' => $broadcast->ab_winner_auto_skipped_at?->toIso8601String(),
        ];
    }

    /**
     * The version ahead on the chosen rate. No one leads until every version
     * has sends and someone has actually opened or clicked; a tie at the top
     * has no leader either.
     *
     * @param  Collection<int, array<string, mixed>>  $variants
     */
    protected function leading(Collection $variants, string $rateKey): ?string
    {
        if ($variants->contains(fn (array $variant) => $variant[$rateKey] === null)) {
            return null;
        }

        $sorted = $variants->sortByDesc($rateKey)->values();
        if ($sorted[0][$rateKey] <= 0 || $sorted[0][$rateKey] === ($sorted[1][$rateKey] ?? null)) {
            return null;
        }

        return $sorted[0]['key'];
    }

    protected function blankToNull(?string $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
