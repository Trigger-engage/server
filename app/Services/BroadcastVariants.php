<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Query\Builder;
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
    public const METRICS = ['opened', 'clicked', 'converted'];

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
     * person never had a chance to open anything. Opens, clicks and
     * provider-reported unsubscribes come from the delivery webhooks, so a
     * channel that reports none of them shows zero. Conversions count people
     * who did the broadcast's goal event within its window.
     *
     * @return array<string, mixed>|null
     */
    public function results(Broadcast $broadcast): ?array
    {
        $broadcast->loadMissing('variants', 'goalEvent');
        if (! $broadcast->isAbTest()) {
            return null;
        }

        $rows = $this->outcomeQuery($broadcast)
            // The test's own numbers: the winner's send to everyone else would
            // swamp its version's rates and make the comparison meaningless.
            ->where('broadcast_recipients.winner_send', false)
            ->groupBy('broadcast_recipients.variant')
            ->selectRaw('broadcast_recipients.variant as variant')
            ->get()
            ->keyBy('variant');

        $metric = $broadcast->abMetric();

        $variants = $broadcast->variants->map(function (BroadcastVariant $variant) use ($rows, $broadcast) {
            $row = $rows->get($variant->key);
            $content = $broadcast->messageTemplate($variant->key);

            return [
                'key' => $variant->key,
                'weight' => $variant->weight,
                'subject' => $content->subject,
                ...$this->outcomeNumbers($row),
            ];
        })->values();

        return [
            'metric' => $metric,
            ...$this->compare($variants, $metric),
            'goal' => $this->goalDescription($broadcast),
            'variants' => $variants->all(),
            'test_group' => $this->testGroup($broadcast),
        ];
    }

    /**
     * The goal result for any sent broadcast, tested or not: how many people
     * did the goal event within the window.
     *
     * @return array<string, mixed>|null
     */
    public function goal(Broadcast $broadcast): ?array
    {
        $broadcast->loadMissing('goalEvent');
        if (! $broadcast->hasGoal() || ! $broadcast->started_at) {
            return null;
        }

        $numbers = $this->outcomeNumbers($this->outcomeQuery($broadcast)->first());

        return [
            ...$this->goalDescription($broadcast),
            'sent' => $numbers['sent'],
            'converted' => $numbers['converted'],
            'conversion_rate' => $numbers['conversion_rate'],
        ];
    }

    /**
     * The workspace's own recent rates for a channel, to estimate before a
     * send how big a gap a test can pick up. Falls back to typical rates when
     * there are too few recent sends to go on.
     *
     * @return array{opened: float, clicked: float, source: string}
     */
    public function baselines(Broadcast $broadcast): array
    {
        $typical = $broadcast->channel === 'push'
            ? ['opened' => 0.05, 'clicked' => 0.05, 'source' => 'typical']
            : ['opened' => 0.25, 'clicked' => 0.03, 'source' => 'typical'];
        $since = now()->subDays(90);

        if ($broadcast->channel === 'push') {
            // Push opens exist only since the app started reporting taps;
            // counting the pushes before that would drag the rate to zero.
            $firstOpen = PushOpenReport::trackingSince($broadcast->workspace_id);
            if (! $firstOpen) {
                return $typical;
            }
            $since = $firstOpen->greaterThan($since) ? $firstOpen : $since;
        }

        $row = DB::table('messages')
            ->where('workspace_id', $broadcast->workspace_id)
            ->where('channel', $broadcast->channel)
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', $since)
            ->selectRaw('count(*) as sent, count(opened_at) as opened, count(clicked_at) as clicked')
            ->first();

        $sent = (int) ($row->sent ?? 0);
        if ($sent >= 200) {
            return [
                'opened' => round((int) $row->opened / $sent, 4),
                'clicked' => round((int) $row->clicked / $sent, 4),
                'source' => 'history',
            ];
        }

        return $typical;
    }

    public const RATE_KEYS = ['opened' => 'open_rate', 'clicked' => 'click_rate', 'converted' => 'conversion_rate'];

    /** Below this many sends per version a verdict is noise, so none is given. */
    public const MIN_SENDS_FOR_VERDICT = 30;

    protected function outcomeQuery(Broadcast $broadcast): Builder
    {
        $query = DB::table('broadcast_recipients')
            ->leftJoin('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->where('broadcast_recipients.broadcast_id', $broadcast->id)
            ->selectRaw('count(*) as recipients')
            ->selectRaw("sum(case when broadcast_recipients.status = 'sent' then 1 else 0 end) as sent")
            ->selectRaw("sum(case when broadcast_recipients.status = 'skipped' then 1 else 0 end) as skipped")
            ->selectRaw("sum(case when broadcast_recipients.status = 'failed' then 1 else 0 end) as failed")
            ->selectRaw('count(messages.delivered_at) as delivered')
            ->selectRaw('count(messages.opened_at) as opened')
            ->selectRaw('count(messages.clicked_at) as clicked')
            ->selectRaw('count(messages.unsubscribed_at) as unsubscribed');

        if ($broadcast->hasGoal() && $broadcast->started_at) {
            // The window runs from when the send started, the same moment for
            // every version, so the comparison is fair and the SQL portable.
            $from = $broadcast->started_at;
            $until = $broadcast->started_at->copy()->addDays($broadcast->goal_window_days ?: 7);
            $converted = DB::table('event_occurrences')
                ->selectRaw('1')
                ->whereColumn('event_occurrences.person_id', 'broadcast_recipients.person_id')
                ->where('event_occurrences.event_id', $broadcast->goal_event_id)
                ->whereBetween('event_occurrences.occurred_at', [$from, $until]);
            $query->selectRaw(
                "sum(case when broadcast_recipients.status = 'sent' and exists ({$converted->toSql()}) then 1 else 0 end) as converted",
                $converted->getBindings()
            );
        } else {
            $query->selectRaw('0 as converted');
        }

        return $query;
    }

    /** @return array<string, int|float|null> */
    protected function outcomeNumbers(?object $row): array
    {
        $count = fn (string $key) => (int) ($row->{$key} ?? 0);
        $sent = $count('sent');
        $rate = fn (string $key) => $sent > 0 ? round($count($key) / $sent * 100, 1) : null;

        return [
            'recipients' => $count('recipients'),
            'sent' => $sent,
            'skipped' => $count('skipped'),
            'failed' => $count('failed'),
            'delivered' => $count('delivered'),
            'opened' => $count('opened'),
            'clicked' => $count('clicked'),
            'unsubscribed' => $count('unsubscribed'),
            'converted' => $count('converted'),
            'open_rate' => $rate('opened'),
            'click_rate' => $rate('clicked'),
            'unsubscribe_rate' => $rate('unsubscribed'),
            'conversion_rate' => $rate('converted'),
        ];
    }

    /** @return array<string, mixed>|null */
    protected function goalDescription(Broadcast $broadcast): ?array
    {
        if (! $broadcast->hasGoal()) {
            return null;
        }

        $days = $broadcast->goal_window_days ?: 7;

        return [
            'event' => $broadcast->goalEvent?->name,
            'window_days' => $days,
            'closes_at' => $broadcast->started_at?->copy()->addDays($days)->toIso8601String(),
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
     * Which version is ahead on a metric and how sure we can be of it. Each
     * version needs `sent`, the metric's count and its rate (`open_rate`,
     * `click_rate` or `conversion_rate`). The push open report uses this
     * for journey A/B steps too.
     *
     * @param  Collection<int, array<string, mixed>>  $variants
     * @return array{leading: string|null, verdict: string, confidence: int|null}
     */
    public function compare(Collection $variants, string $metric): array
    {
        return [
            'leading' => $this->leading($variants, self::RATE_KEYS[$metric]),
            ...$this->confidence($variants, $metric),
        ];
    }

    /**
     * How sure we can be that the leader is really ahead of the runner-up: a
     * two-proportion z-test on the chosen metric, as a two-sided confidence.
     * "too_early" until every version has enough sends and something has
     * happened; "clear" at 95% or more; "not_clear" below that.
     *
     * @param  Collection<int, array<string, mixed>>  $variants
     * @return array{verdict: string, confidence: int|null}
     */
    protected function confidence(Collection $variants, string $metric): array
    {
        $countKey = $metric;
        $tooEarly = ['verdict' => 'too_early', 'confidence' => null];

        if ($variants->contains(fn (array $variant) => $variant['sent'] < self::MIN_SENDS_FOR_VERDICT)
            || $variants->sum($countKey) === 0) {
            return $tooEarly;
        }

        $sorted = $variants->sortByDesc(fn (array $variant) => $variant[$countKey] / $variant['sent'])->values();
        [$top, $next] = [$sorted[0], $sorted[1]];
        $p1 = $top[$countKey] / $top['sent'];
        $p2 = $next[$countKey] / $next['sent'];
        $pooled = ($top[$countKey] + $next[$countKey]) / ($top['sent'] + $next['sent']);
        $error = sqrt($pooled * (1 - $pooled) * (1 / $top['sent'] + 1 / $next['sent']));

        if ($error == 0.0) {
            return ['verdict' => 'not_clear', 'confidence' => 0];
        }

        $z = abs($p1 - $p2) / $error;
        $confidence = (int) floor((1 - 2 * (1 - $this->normalCdf($z))) * 100);

        return ['verdict' => $confidence >= 95 ? 'clear' : 'not_clear', 'confidence' => max(0, $confidence)];
    }

    /** Standard normal CDF (Abramowitz and Stegun 7.1.26), accurate to ~1e-7. */
    protected function normalCdf(float $z): float
    {
        $t = 1 / (1 + 0.2316419 * abs($z));
        $density = exp(-$z * $z / 2) / sqrt(2 * M_PI);
        $tail = $density * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));

        return $z >= 0 ? 1 - $tail : $tail;
    }

    /**
     * The version ahead on the chosen rate. No one leads until every version
     * has sends and someone has actually opened, clicked or converted; a tie
     * at the top has no leader either.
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
