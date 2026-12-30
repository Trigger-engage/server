<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use TriggerEngage\Server\Models\Broadcast;

/**
 * Who in a segment gets a broadcast, which version, when, and who is left out
 * on purpose. Decided once, as the send starts, and written to the recipient
 * rows, so a retry or a second job never decides differently.
 */
class BroadcastPlan
{
    public function __construct(
        protected BroadcastVariants $variants,
        protected BroadcastAudience $audience,
        protected AudienceFatigue $fatigue,
        protected BestHours $hours,
    ) {}

    /**
     * @param  Collection<int, int>  $personIds
     * @return array{variants: array<int, string>, held: array<int, int>, holdout: array<int, int>, resting: array<int, int>, send_after: array<int, CarbonInterface|null>}
     */
    public function for(Broadcast $broadcast, Collection $personIds, CarbonInterface $now): array
    {
        $resting = $broadcast->rest_tired
            ? $personIds->intersect($this->fatigue->tiredIds($broadcast))->values()
            : collect();
        $personIds = $resting->isEmpty() ? $personIds : $personIds->diff($resting)->values();

        $holdout = $this->holdout($broadcast, $personIds);
        $personIds = $holdout->isEmpty() ? $personIds : $personIds->diff($holdout)->values();

        [$variants, $held] = $this->variants->split($broadcast, $personIds);

        return [
            'variants' => $variants,
            'held' => array_flip($held),
            'holdout' => $holdout->flip()->all(),
            'resting' => $resting->flip()->all(),
            'send_after' => $broadcast->best_hour ? $this->hours->schedule($broadcast, $personIds->diff($held)->values()->all(), $now) : [],
        ];
    }

    /**
     * The people left out to compare with. Drawn only from people the message
     * could reach: someone with no address was never going to get it, and
     * would make "what happens without it" look worse than it is.
     *
     * @param  Collection<int, int>  $personIds
     * @return Collection<int, int>
     */
    protected function holdout(Broadcast $broadcast, Collection $personIds): Collection
    {
        if (! $broadcast->holdout_percent) {
            return collect();
        }

        $reachable = $personIds->intersect($this->audience->sendable($broadcast)->pluck('people.id'));

        return $reachable
            ->sortBy(fn (int $id) => sprintf('%010u|%010d', crc32($id.'|holdout:'.$broadcast->id), $id))
            ->take((int) round($reachable->count() * $broadcast->holdout_percent / 100))
            ->values();
    }
}
