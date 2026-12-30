<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Support\Sql;

/**
 * The hour of the day each person tends to open what we send, learned from
 * their own opens and clicks. Hours are in the app's timezone, the one its
 * times are stored in.
 */
class BestHours
{
    /** Fewer opens than this say nothing about someone's habits. */
    public const MIN_OPENS = 3;

    protected const LOOK_BACK_DAYS = 180;

    protected const CHUNK = 1000;

    /**
     * @param  array<int, int>  $personIds
     * @return array<int, int> person id => hour, only for people with enough opens to tell
     */
    public function forPeople(int $workspaceId, array $personIds): array
    {
        $best = [];
        foreach (array_chunk($personIds, self::CHUNK) as $chunk) {
            $rows = $this->opens($workspaceId)
                ->whereIn('person_id', $chunk)
                ->selectRaw('person_id, '.Sql::hour($this->openedAt()).' as open_hour, count(*) as total')
                ->groupBy('person_id', 'open_hour')
                ->get()
                ->groupBy('person_id');

            foreach ($rows as $personId => $hours) {
                if ($hours->sum('total') >= self::MIN_OPENS) {
                    $best[(int) $personId] = $this->peak($hours->mapWithKeys(fn ($row) => [(int) $row->open_hour => (int) $row->total])->all());
                }
            }
        }

        return $best;
    }

    /** @return array{hour: int, opens: int}|null the hour as it is in the workspace's own timezone */
    public function forPerson(Person $person): ?array
    {
        $hour = $this->forPeople($person->workspace_id, [$person->id])[$person->id] ?? null;

        return $hour === null ? null : [
            'hour' => $person->workspace->localHour($hour),
            'opens' => $this->opens($person->workspace_id)->where('person_id', $person->id)->count(),
        ];
    }

    /** The hour most of the workspace opens at, for people we know too little about. */
    public function forWorkspace(int $workspaceId): ?int
    {
        $hours = $this->opens($workspaceId)
            ->selectRaw(Sql::hour($this->openedAt()).' as open_hour, count(*) as total')
            ->groupBy('open_hour')
            ->pluck('total', 'open_hour')
            ->map(fn ($total) => (int) $total);

        return $hours->sum() >= 100 ? $this->peak($hours->all()) : null;
    }

    /**
     * When to send to each person so it arrives at their hour, within a day.
     * Null means now: it is already their hour, nothing is known about them or
     * the workspace, or waiting would pass the broadcast's deadline.
     *
     * @param  array<int, int>  $personIds
     * @return array<int, CarbonInterface|null>
     */
    public function schedule(Broadcast $broadcast, array $personIds, CarbonInterface $now): array
    {
        $own = $this->forPeople($broadcast->workspace_id, $personIds);
        $usual = $this->forWorkspace($broadcast->workspace_id);

        // Everyone we know too little about shares the usual hour, and that can
        // be more people than an hour is enough for. Spread them over the hours
        // around it, or an 8pm send would still be going out after midnight.
        $perHour = app(BroadcastSender::class)->perHour();
        $hoursNeeded = $perHour ? (int) ceil((count($personIds) - count($own)) / $perHour) : 1;
        $unknown = 0;

        $schedule = [];
        foreach ($personIds as $personId) {
            $hour = $own[$personId] ?? $usual;
            $shift = isset($own[$personId]) || $hoursNeeded < 2 ? 0 : intdiv($unknown++, $perHour) - intdiv($hoursNeeded, 2);
            $at = $hour === null || ($hour === (int) $now->format('G') && $shift <= 0) ? null : Carbon::instance($now)->setTime($hour, 0);
            if ($at && $at->lt($now) && $hour !== (int) $now->format('G')) {
                $at = $at->addDay();
            }
            $at = $at?->addHours($shift);
            if ($at && $at->lte($now)) {
                $at = null;
            }
            $schedule[$personId] = $at && $broadcast->deadline_at && $at->gte($broadcast->deadline_at) ? null : $at;
        }

        return $schedule;
    }

    /**
     * The hour with the most opens, counting half of the hours either side, so
     * someone who opens at 19:50 and 20:10 is an evening person and not two
     * different ones.
     *
     * @param  array<int, int>  $hours
     */
    protected function peak(array $hours): int
    {
        $best = 0;
        $most = -1.0;
        for ($hour = 0; $hour < 24; $hour++) {
            $weight = ($hours[$hour] ?? 0) + (($hours[($hour + 23) % 24] ?? 0) + ($hours[($hour + 1) % 24] ?? 0)) / 2;
            if ($weight > $most) {
                [$best, $most] = [$hour, $weight];
            }
        }

        return $best;
    }

    /** An email's opened_at may be a mail app's doing; a tap on a push never is. */
    protected function openedAt(): string
    {
        return "(case when channel = 'push' then opened_at else coalesce(human_opened_at, clicked_at) end)";
    }

    protected function opens(int $workspaceId): Builder
    {
        return DB::table('messages')
            ->where('workspace_id', $workspaceId)
            ->where('created_at', '>=', now()->subDays(self::LOOK_BACK_DAYS))
            ->whereRaw($this->openedAt().' is not null');
    }
}
