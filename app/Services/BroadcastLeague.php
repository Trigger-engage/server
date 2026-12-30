<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Collection;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Workspace;

/**
 * Every broadcast side by side, and what they have in common when they do
 * well: the sender, the time of day, the way the subject is written.
 */
class BroadcastLeague
{
    /** A smaller send says little, so it is listed but teaches nothing. */
    protected const MIN_SENT = 50;

    /** Broadcasts needed on each side before two kinds are compared. */
    protected const MIN_BROADCASTS = 3;

    protected const LIMIT = 200;

    public function __construct(protected BroadcastStats $stats, protected BroadcastVariants $variants) {}

    /** @return array{broadcasts: array<int, array<string, mixed>>, lessons: array<int, array<string, mixed>>, tests: array<int, array<string, mixed>>, compared: int} */
    public function for(Workspace $workspace, ?string $channel = null, ?int $segmentId = null): array
    {
        $broadcasts = Broadcast::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', ['completed', 'sending', 'paused'])
            ->when($channel, fn ($query) => $query->where('channel', $channel))
            ->when($segmentId, fn ($query) => $query->where('segment_id', $segmentId))
            ->with('segment:id,name', 'template', 'goalEvent:id,name', 'variants')
            ->latest('started_at')->latest('id')
            ->limit(self::LIMIT)
            ->get();

        $this->stats->freshen($broadcasts);
        $counted = $broadcasts->filter(fn (Broadcast $broadcast) => $broadcast->stats !== null);

        return [
            'broadcasts' => $counted->map(fn (Broadcast $broadcast) => [
                ...$broadcast->only('id', 'name', 'channel', 'status'),
                'segment' => $broadcast->segment?->only('id', 'name'),
                'goal' => $broadcast->goalEvent?->name,
                'started_at' => $broadcast->started_at?->toIso8601String(),
                'stats' => $broadcast->stats,
            ])->values()->all(),
            'lessons' => $this->lessons($counted),
            'tests' => $this->tests($counted),
            'compared' => $counted->filter(fn (Broadcast $broadcast) => $this->teaches($broadcast))->count(),
        ];
    }

    /**
     * Kinds of broadcast whose click rates really differ. Each is compared
     * with the rest on the same channel, by the middle broadcast of each side
     * and not the pooled rate, or one huge send would speak for all of them.
     * The gap also has to be more than chance would give (a rank test), since
     * with this many kinds some will differ by luck.
     *
     * @param  Collection<int, Broadcast>  $broadcasts
     * @return array<int, array<string, mixed>>
     */
    protected function lessons(Collection $broadcasts): array
    {
        $lessons = [];

        foreach ($broadcasts->filter(fn (Broadcast $broadcast) => $this->teaches($broadcast))->groupBy('channel') as $channel => $group) {
            foreach ($this->kinds($group) as $kind) {
                [$with, $without] = $group->partition(fn (Broadcast $broadcast) => $kind['is']($broadcast))->map(fn (Collection $side) => $side->map(fn (Broadcast $broadcast) => (float) $broadcast->stats['click_rate'])->values())->all();
                if ($with->count() < self::MIN_BROADCASTS || $without->count() < self::MIN_BROADCASTS) {
                    continue;
                }

                $rate = $with->median();
                $rest = $without->median();
                if ($rate == $rest || ! $this->differ($with, $without)) {
                    continue;
                }

                $lessons[] = [
                    'channel' => $channel, 'kind' => $kind['kind'], 'value' => $kind['value'],
                    'broadcasts' => $with->count(), 'rate' => round($rate, 2), 'rest_rate' => round($rest, 2),
                    'better' => $rate > $rest,
                ];
            }
        }

        return collect($lessons)->sortByDesc(fn (array $lesson) => abs($lesson['rate'] - $lesson['rest_rate']))->take(8)->values()->all();
    }

    /**
     * Subject and message A/B tests one version clearly won.
     *
     * @param  Collection<int, Broadcast>  $broadcasts
     * @return array<int, array<string, mixed>>
     */
    protected function tests(Collection $broadcasts): array
    {
        return $broadcasts
            ->filter(fn (Broadcast $broadcast) => $broadcast->isAbTest())
            ->take(20)
            ->map(function (Broadcast $broadcast): ?array {
                $results = $this->variants->results($broadcast);
                if (($results['verdict'] ?? null) !== 'clear') {
                    return null;
                }
                $rate = BroadcastVariants::RATE_KEYS[$results['metric']];
                $ranked = collect($results['variants'])->sortByDesc($rate)->values();

                return [
                    ...$broadcast->only('id', 'name'),
                    'metric' => $results['metric'],
                    'won' => ['key' => $ranked[0]['key'], 'subject' => $ranked[0]['subject'], 'rate' => $ranked[0][$rate]],
                    'lost' => ['key' => $ranked[1]['key'], 'subject' => $ranked[1]['subject'], 'rate' => $ranked[1][$rate]],
                ];
            })
            ->filter()->values()->all();
    }

    protected function teaches(Broadcast $broadcast): bool
    {
        return ($broadcast->stats['sent'] ?? 0) >= self::MIN_SENT && ($broadcast->stats['click_rate'] ?? null) !== null;
    }

    /**
     * @param  Collection<int, Broadcast>  $broadcasts
     * @return array<int, array{kind: string, value: string|null, is: callable(Broadcast): bool}>
     */
    protected function kinds(Collection $broadcasts): array
    {
        $kinds = [];
        foreach ($broadcasts->map(fn (Broadcast $broadcast) => $broadcast->stats['sender'] ?? null)->filter()->unique() as $sender) {
            $kinds[] = ['kind' => 'sender', 'value' => $sender, 'is' => fn (Broadcast $broadcast) => ($broadcast->stats['sender'] ?? null) === $sender];
        }
        foreach (['morning' => [5, 11], 'afternoon' => [12, 16], 'evening' => [17, 22]] as $part => [$from, $to]) {
            $kinds[] = ['kind' => 'time', 'value' => $part, 'is' => fn (Broadcast $broadcast) => $broadcast->stats['hour'] >= $from && $broadcast->stats['hour'] <= $to];
        }
        $kinds[] = ['kind' => 'weekend', 'value' => null, 'is' => fn (Broadcast $broadcast) => $broadcast->stats['weekday'] >= 6];
        foreach (['question', 'name', 'number', 'short'] as $trait) {
            $kinds[] = ['kind' => 'subject', 'value' => $trait, 'is' => fn (Broadcast $broadcast) => BroadcastStats::subjectTraits($broadcast->stats['subject'] ?? null)[$trait]];
        }

        return $kinds;
    }

    /**
     * Mann-Whitney: whether one side's broadcasts really tend to do better,
     * whatever shape their rates take. 95% confidence, with the half step that
     * keeps it honest for a handful: three against three can never pass.
     *
     * @param  Collection<int, float>  $a
     * @param  Collection<int, float>  $b
     */
    protected function differ(Collection $a, Collection $b): bool
    {
        $wins = 0.0;
        foreach ($a as $x) {
            foreach ($b as $y) {
                $wins += $x > $y ? 1 : ($x === $y ? 0.5 : 0);
            }
        }

        $pairs = $a->count() * $b->count();
        $error = sqrt($pairs * ($a->count() + $b->count() + 1) / 12);

        return (abs($wins - $pairs / 2) - 0.5) / $error >= 1.96;
    }
}
