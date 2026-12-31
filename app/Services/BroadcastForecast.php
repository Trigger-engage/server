<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Collection;
use TriggerEngage\Server\Models\Broadcast;

/**
 * What a broadcast will probably do, before it goes out: who it reaches, how
 * many are likely to open and click, how long it takes to go out, and whether
 * an A/B test on this many people can tell the versions apart at all.
 */
class BroadcastForecast
{
    /** The rates worth forecasting, as BroadcastOutcomes names them. */
    protected const RATES = ['opened' => 'open_rate', 'clicked' => 'click_rate', 'unsubscribed' => 'unsubscribe_rate'];

    protected const LOOK_BACK_DAYS = 270;

    /** A smaller send says little about the next one. */
    protected const MIN_SENT = 50;

    public function __construct(
        protected BroadcastAudience $audience,
        protected AudienceFatigue $fatigue,
        protected BroadcastVariants $variants,
    ) {}

    /** @return array<string, mixed> */
    public function for(Broadcast $broadcast): array
    {
        $broadcast->loadMissing('segment', 'variants');
        $sendable = $this->audience->sendable($broadcast)->pluck('people.id');
        $fatigue = $this->fatigue->of($broadcast);

        $resting = $broadcast->rest_tired ? $sendable->intersect($this->fatigue->tiredIds($broadcast))->count() : 0;
        $holdout = (int) round(($sendable->count() - $resting) * ($broadcast->holdout_percent ?? 0) / 100);
        $reach = $sendable->count() - $resting - $holdout;

        [$history, $source] = $this->history($broadcast);
        $expected = collect(self::RATES)->map(fn (string $rate, string $key) => $this->expect($broadcast, $history, $key, $rate, $reach))->filter()->all();
        $minutes = $this->minutes($reach);
        if ($broadcast->best_hour) {
            $minutes = max($minutes ?? 0, 24 * 60);
        }
        // A scheduled one has less time before its deadline than one sent now.
        $starts = $broadcast->isScheduled() && $broadcast->scheduled_at?->isFuture() ? $broadcast->scheduled_at : now();

        return [
            'reach' => $reach,
            'resting' => $resting,
            'holdout' => $holdout,
            'expected' => $expected,
            'based_on' => $source,
            'broadcasts' => $history->count(),
            'minutes' => $minutes,
            'misses_deadline' => $broadcast->deadline_at !== null
                && $broadcast->deadline_at->lte($starts->copy()->addMinutes($minutes ?? 0)),
            'fatigue' => $fatigue,
            'ab_test' => $this->abTest($broadcast, $reach),
        ];
    }

    /**
     * How the finished broadcast did against its forecast.
     *
     * @param  array<string, mixed>  $totals
     * @return array<int, array{key: string, low: int, high: int, actual: int, verdict: 'below'|'as_expected'|'above'}>
     */
    public function against(Broadcast $broadcast, array $totals): array
    {
        $expected = $broadcast->forecast['expected'] ?? [];
        // It was for everyone it could reach. Judge a broadcast that is still
        // going out, or was stopped, on the share it has got to.
        $share = ($broadcast->forecast['reach'] ?? 0) > 0 ? min(1, $totals['sent'] / $broadcast->forecast['reach']) : 0;
        if ($share === 0) {
            return [];
        }

        return collect($expected)->map(function (array $range, string $key) use ($totals, $share): array {
            $low = (int) floor($range['low'] * $share);
            $high = (int) ceil($range['high'] * $share);
            $actual = (int) ($totals[$key] ?? 0);

            return [
                'key' => $key, 'low' => $low, 'high' => $high, 'actual' => $actual,
                'verdict' => $actual < $low ? 'below' : ($actual > $high ? 'above' : 'as_expected'),
            ];
        })->values()->all();
    }

    /**
     * Past broadcasts to go by: ones to the same segment when there are a few,
     * else every one on this channel.
     *
     * @return array{Collection<int, array<string, mixed>>, string}
     */
    protected function history(Broadcast $broadcast): array
    {
        $past = Broadcast::query()
            ->where('workspace_id', $broadcast->workspace_id)
            ->where('channel', $broadcast->channel)
            ->where('status', 'completed')
            ->where('started_at', '>=', now()->subDays(self::LOOK_BACK_DAYS))
            ->with('workspace', 'template')
            ->latest('started_at')
            ->limit(40)
            ->get()
            // After an upgrade nobody has counted the old ones yet.
            ->tap(fn (Collection $sent) => app(BroadcastStats::class)->freshen($sent))
            ->filter(fn (Broadcast $sent) => ($sent->stats['sent'] ?? 0) >= self::MIN_SENT);

        $same = $past->where('segment_id', $broadcast->segment_id);
        if ($same->count() >= 2) {
            return [$same->pluck('stats')->values(), 'same_segment'];
        }

        return $past->count() >= 2 ? [$past->pluck('stats')->values(), 'same_channel'] : [collect(), 'recent_messages'];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $history
     * @return array{low: int, high: int}|null
     */
    protected function expect(Broadcast $broadcast, Collection $history, string $key, string $rate, int $reach): ?array
    {
        $rates = $history->pluck($rate)->filter(fn ($value) => $value !== null)->map(fn ($value) => $value / 100)->sort()->values();

        if ($rates->isEmpty()) {
            $baseline = $this->variants->baselines($broadcast)[$key] ?? null;
            if ($baseline === null) {
                return null;
            }
            [$low, $high] = [$baseline * 0.7, $baseline * 1.3];
        } else {
            // One freak result shouldn't stretch the range when there are
            // others to go by.
            $trimmed = $rates->count() >= 5 ? $rates->slice(1, -1)->values() : $rates;
            [$low, $high] = [$trimmed->first(), $trimmed->last()];
        }

        // Even with the same rate twice, chance alone moves the count.
        $spread = fn (float $p) => 1.28 * sqrt($reach * $p * (1 - $p));

        return [
            'low' => (int) max(0, floor($reach * $low - $spread($low))),
            'high' => (int) min($reach, ceil($reach * $high + $spread($high))),
        ];
    }

    /**
     * Minutes until the last one is out. Only known when engage:tick does the
     * sending, a fixed number a minute; a worker queue's pace isn't ours.
     */
    protected function minutes(int $reach): ?int
    {
        $settings = (array) config('trigger-engage-server.broadcasts', []);

        if (! app(BroadcastSender::class)->runsInline()) {
            return null;
        }

        return $reach <= (int) ($settings['sync_inline_max'] ?? 20) ? 1 : (int) ceil($reach / max(1, (int) ($settings['per_tick'] ?? 100)));
    }

    /**
     * The smallest gap between two versions this test would notice four times
     * out of five, at 95% confidence. Null when it isn't an A/B test, or its
     * metric has no known rate to start from.
     *
     * @return array<string, mixed>|null
     */
    protected function abTest(Broadcast $broadcast, int $reach): ?array
    {
        if (! $broadcast->isAbTest()) {
            return null;
        }

        $metric = $broadcast->abMetric();
        // A send that steers itself keeps learning from every wave, so in the end
        // everyone is part of the test.
        $tested = $broadcast->isSteered() ? $reach : $this->variants->testGroupSize($broadcast, $reach);
        $smallest = (int) floor($tested * $broadcast->variants->min('weight') / max(1, $broadcast->variants->sum('weight')));
        $base = $this->variants->baselines($broadcast)[$metric] ?? null;

        if (! $base || $smallest < 1) {
            return ['metric' => $metric, 'per_version' => $smallest, 'needed_lift' => null, 'big_enough' => $smallest >= BroadcastVariants::MIN_SENDS_FOR_VERDICT ? null : false, 'needed_per_version' => null];
        }

        $gap = (1.96 + 0.84) * sqrt(2 * $base * (1 - $base) / $smallest);

        return [
            'metric' => $metric,
            'per_version' => $smallest,
            // How much better, in percent, one version must do to show.
            'needed_lift' => (int) ceil($gap / $base * 100),
            'big_enough' => $gap <= $base * 0.5,
            // People per version to notice one doing half as well again.
            'needed_per_version' => (int) ceil(2 * $base * (1 - $base) * ((1.96 + 0.84) / ($base * 0.5)) ** 2),
        ];
    }
}
