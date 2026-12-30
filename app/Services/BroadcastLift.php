<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Event;
use TriggerEngage\Server\Support\Sql;

/**
 * What a broadcast caused, as opposed to what happened after it. A few people
 * are left out at random; whatever they do anyway would have happened without
 * the message, and only the difference is the message's doing.
 *
 * Both sides are counted over the same dates, from the start of the send to
 * the end of the last person's window. Counting each person from their own
 * send would leave the people who got none with nothing to count from.
 */
class BroadcastLift
{
    /** Below this many left out, one person more or less swings everything. */
    public const MIN_PEOPLE = 30;

    /** Goals reached on both sides together before a comparison means much. */
    protected const MIN_GOALS = 10;

    /** @return array<string, mixed>|null */
    public function for(Broadcast $broadcast): ?array
    {
        if (! $broadcast->started_at || ! $broadcast->recipients()->where('status', BroadcastRecipient::STATUS_HOLDOUT)->exists()) {
            return null;
        }

        $days = $broadcast->goal_window_days ?: 7;
        $lastSent = $broadcast->recipients()->max('sent_at');
        $until = ($lastSent ? Carbon::parse($lastSent) : Carbon::instance($broadcast->started_at))->addDays($days);
        $window = [$broadcast->started_at, $until];

        $people = $this->arms($broadcast)->selectRaw('count(*) as total')->pluck('total', 'arm')->map(fn ($total) => (int) $total);
        $sent = $people['sent'] ?? 0;
        $held = $people['holdout'] ?? 0;

        return [
            'percent' => $broadcast->holdout_percent,
            'people' => ['sent' => $sent, 'holdout' => $held],
            'window_days' => $days,
            'counting_until' => $until->toIso8601String(),
            'still_counting' => $until->isFuture(),
            'goal' => $broadcast->hasGoal() ? $this->goal($broadcast, $window, $sent, $held) : null,
            'money' => $this->money($broadcast, $window, $sent, $held),
        ];
    }

    /**
     * @param  array{0: mixed, 1: mixed}  $window
     * @return array<string, mixed>
     */
    protected function goal(Broadcast $broadcast, array $window, int $sent, int $held): array
    {
        $did = $this->arms($broadcast)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('event_occurrences')
                ->whereColumn('event_occurrences.person_id', 'broadcast_recipients.person_id')
                ->where('event_occurrences.event_id', $broadcast->goal_event_id)
                ->whereBetween('event_occurrences.occurred_at', $window))
            ->selectRaw('count(*) as total')
            ->pluck('total', 'arm');
        $sentDid = (int) ($did['sent'] ?? 0);
        $heldDid = (int) ($did['holdout'] ?? 0);

        return [
            'sent' => $sentDid,
            'holdout' => $heldDid,
            'sent_rate' => $sent > 0 ? BroadcastOutcomes::percent($sentDid, $sent) : null,
            'holdout_rate' => $held > 0 ? BroadcastOutcomes::percent($heldDid, $held) : null,
            ...self::compare($sentDid, $sent, $heldDid, $held),
        ];
    }

    /**
     * How many more did it because of the message, with the range it could be.
     *
     * @return array{verdict: 'too_early'|'better'|'worse'|'not_clear', extra: int|null, extra_low: int|null, extra_high: int|null}
     */
    public static function compare(int $sentDid, int $sent, int $heldDid, int $held): array
    {
        if ($held < self::MIN_PEOPLE || $sent < self::MIN_PEOPLE || $sentDid + $heldDid < self::MIN_GOALS) {
            return ['verdict' => 'too_early', 'extra' => null, 'extra_low' => null, 'extra_high' => null];
        }

        [$p1, $p2] = [$sentDid / $sent, $heldDid / $held];
        $gap = $p1 - $p2;
        // Newcombe's interval, from each side's own range. The usual formula is
        // far too sure when few people do the goal: with one person out of the
        // 1,390 left out, it takes that rate as good as exact.
        [[$low1, $high1], [$low2, $high2]] = [self::range($p1, $sent), self::range($p2, $held)];
        $low = $gap - sqrt(($p1 - $low1) ** 2 + ($high2 - $p2) ** 2);
        $high = $gap + sqrt(($high1 - $p1) ** 2 + ($p2 - $low2) ** 2);

        return [
            'verdict' => $low > 0 ? 'better' : ($high < 0 ? 'worse' : 'not_clear'),
            'extra' => (int) round($gap * $sent),
            'extra_low' => (int) floor($low * $sent),
            'extra_high' => (int) ceil($high * $sent),
        ];
    }

    /**
     * Money per person on each side, per event and currency. No verdict: a few
     * large payments decide an average, so it is shown and left to the reader.
     *
     * @param  array{0: mixed, 1: mixed}  $window
     * @return array<int, array<string, mixed>>
     */
    protected function money(Broadcast $broadcast, array $window, int $sent, int $held): array
    {
        $events = Event::query()->where('workspace_id', $broadcast->workspace_id)->where('carries_money', true)->pluck('name', 'id');
        if ($events->isEmpty() || $sent === 0 || $held === 0) {
            return [];
        }

        return $this->arms($broadcast)
            ->join('event_occurrences', 'event_occurrences.person_id', '=', 'broadcast_recipients.person_id')
            ->whereIn('event_occurrences.event_id', $events->keys())
            ->whereBetween('event_occurrences.occurred_at', $window)
            ->whereRaw(Sql::jsonInteger('event_occurrences.payload', 'amount_minor').' > 0')
            ->selectRaw('event_occurrences.event_id as event_id, '.Sql::jsonText('event_occurrences.payload', 'currency').' as currency')
            ->selectRaw('coalesce(sum('.Sql::jsonInteger('event_occurrences.payload', 'amount_minor').'), 0) as amount')
            ->groupBy('event_id', 'currency')
            ->get()
            ->groupBy(fn ($row) => $row->event_id.'|'.$row->currency)
            ->map(function (Collection $rows) use ($events, $sent, $held): array {
                $amount = fn (string $arm) => (int) ($rows->firstWhere('arm', $arm)->amount ?? 0);
                $extra = $amount('sent') - $amount('holdout') / $held * $sent;

                return [
                    'event' => $events[$rows[0]->event_id],
                    'currency' => $rows[0]->currency ?: 'NGN',
                    'sent_each' => (int) round($amount('sent') / $sent),
                    'holdout_each' => (int) round($amount('holdout') / $held),
                    'extra' => (int) round($extra),
                ];
            })
            ->sortByDesc('extra')
            ->values()
            ->all();
    }

    /**
     * Where the real rate could be, at 95% confidence (Wilson).
     *
     * @return array{0: float, 1: float}
     */
    protected static function range(float $rate, int $people): array
    {
        $z = 1.96;
        $middle = $rate + $z ** 2 / (2 * $people);
        $spread = $z * sqrt($rate * (1 - $rate) / $people + $z ** 2 / (4 * $people ** 2));
        $scale = 1 + $z ** 2 / $people;

        return [max(0.0, ($middle - $spread) / $scale), min(1.0, ($middle + $spread) / $scale)];
    }

    protected function arms(Broadcast $broadcast): Builder
    {
        return DB::table('broadcast_recipients')
            ->where('broadcast_recipients.broadcast_id', $broadcast->id)
            ->whereIn('broadcast_recipients.status', ['sent', BroadcastRecipient::STATUS_HOLDOUT])
            ->selectRaw("case when broadcast_recipients.status = 'sent' then 'sent' else 'holdout' end as arm")
            ->groupBy('arm');
    }
}
