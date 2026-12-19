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
    public function sync(Broadcast $broadcast, array $variants, ?string $metric = null): void
    {
        $variants = array_values($variants);

        if (count($variants) === 1) {
            throw ValidationException::withMessages(['variants' => 'An A/B test needs at least two versions. Add one, or turn the test off.']);
        }

        if (count($variants) > count(BroadcastVariant::KEYS)) {
            throw ValidationException::withMessages(['variants' => 'An A/B test can have at most four versions.']);
        }

        DB::transaction(function () use ($broadcast, $variants, $metric): void {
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

            $broadcast->update(['ab_metric' => $variants === [] ? null : (in_array($metric, self::METRICS, true) ? $metric : null)]);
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
