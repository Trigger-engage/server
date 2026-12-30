<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use TriggerEngage\Server\Models\Broadcast;

/**
 * Each sent broadcast's results in one stored row, so lists, forecasts and the
 * league table don't count every recipient of every broadcast each time.
 *
 * Results move for a couple of weeks and then stop, so a snapshot is refreshed
 * often at first and hardly ever later.
 */
class BroadcastStats
{
    /** Refreshed per page load at most. engage:tick does the rest, so few are left for a page to do. */
    protected const PER_REQUEST = 3;

    protected const PER_TICK = 3;

    public function __construct(protected BroadcastOutcomes $outcomes, protected BroadcastInsights $insights) {}

    /**
     * Bring the stale ones up to date, newest first.
     *
     * @param  Collection<int, Broadcast>  $broadcasts
     */
    public function freshen(Collection $broadcasts, int $limit = self::PER_REQUEST): void
    {
        $broadcasts
            ->filter(fn (Broadcast $broadcast) => $broadcast->hasInsightColumns() && $this->isStale($broadcast))
            ->sortByDesc('started_at')
            ->take($limit)
            ->each(fn (Broadcast $broadcast) => rescue(fn () => $this->refresh($broadcast)));
    }

    /** Keep them up to date in the background, uncounted ones first. Called from engage:tick. */
    public function refreshDue(): void
    {
        $stale = Broadcast::query()
            ->whereIn('status', ['completed', 'sending', 'paused'])
            ->whereNotNull('started_at')
            ->latest('started_at')
            ->limit(200)
            ->get(['id', 'no_goal', 'started_at', 'stats_at'])
            ->filter(fn (Broadcast $broadcast) => $this->isStale($broadcast))
            ->sortBy(fn (Broadcast $broadcast) => $broadcast->stats_at !== null)
            ->take(self::PER_TICK);

        Broadcast::query()->with('workspace', 'template', 'goalEvent')->findMany($stale->pluck('id'))
            ->each(function (Broadcast $broadcast): void {
                try {
                    $this->refresh($broadcast);
                } catch (\Throwable $exception) {
                    // Looked at, or the same one would hold up the rest every minute.
                    report($exception);
                    Broadcast::query()->whereKey($broadcast->id)->toBase()->update(['stats_at' => now()]);
                }
            });
    }

    public function refresh(Broadcast $broadcast): void
    {
        $content = $broadcast->messageTemplate();
        // One currency, since they don't add up: the one most people paid in.
        $money = collect($this->insights->money($broadcast));
        $currency = $money->groupBy('currency')->map(fn (Collection $rows) => $rows->sum('times'))->sortDesc()->keys()->first();
        $money = $money->where('currency', $currency);

        $startedAt = $broadcast->started_at->copy()->setTimezone($broadcast->workspace->timezone ?: config('app.timezone'));

        // Quietly: reading a report is not an edit, so it must not look like one.
        Broadcast::withoutTimestamps(fn () => $broadcast->forceFill([
            'stats' => [
                ...$this->outcomes->totals($broadcast),
                // The biggest one, not the sum: see BroadcastInsights::money().
                'money' => $money->max('amount'),
                'money_currency' => $currency,
                'money_event' => $money->sortByDesc('amount')->first()['event'] ?? null,
                'subject' => $content->subject,
                'sender' => $content->from_name ?: $content->from_address,
                'hour' => (int) $startedAt->format('G'),
                'weekday' => (int) $startedAt->format('N'),
            ],
            'stats_at' => now(),
        ])->save());
    }

    protected function isStale(Broadcast $broadcast): bool
    {
        if (! $broadcast->started_at) {
            return false;
        }
        if (! $broadcast->stats_at) {
            return true;
        }

        $age = $broadcast->started_at->diffInDays(now(), true);
        $keep = match (true) {
            $age < 3 => 10,
            $age < 14 => 60,
            $age < 45 => 24 * 60,
            default => 30 * 24 * 60,
        };

        return $broadcast->stats_at->lt(now()->subMinutes($keep));
    }

    /**
     * What stands out about a subject line, to compare broadcasts by.
     *
     * @return array<string, bool>
     */
    public static function subjectTraits(?string $subject): array
    {
        $text = trim((string) preg_replace('/\{[{%].*?[%}]\}/s', '', (string) $subject));

        return [
            'question' => Str::contains($text, '?'),
            'name' => (bool) preg_match('/\{\{[^}]*(first_name|\bname)\b/i', (string) $subject),
            'number' => (bool) preg_match('/\d/', $text),
            'short' => mb_strlen($text) > 0 && mb_strlen($text) <= 40,
        ];
    }
}
