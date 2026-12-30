<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Broadcast;

/**
 * How much of an audience has had enough of us lately: people who got several
 * messages in the past week, or whose last few all went unopened. The next
 * email to them is the one they unsubscribe from or mark as spam.
 */
class AudienceFatigue
{
    /** This many messages in seven days, from anything Trigger Engage sends. */
    public const A_WEEK = 3;

    /** This many in LOOK_BACK_DAYS without opening or clicking a single one. */
    public const IGNORED = 5;

    protected const LOOK_BACK_DAYS = 60;

    /** The reason on a recipient who was left out for this. */
    public const SKIP_REASON = 'Skipped because they may be tired of our messages.';

    /**
     * @return array{people: int, crowded: int, ignoring: int, tired: int, score: int, level: 'low'|'medium'|'high'}
     */
    public function of(Broadcast $broadcast): array
    {
        $row = $this->members($broadcast)->selectRaw(
            'count(*) as people'
            .', coalesce(sum(case when '.$this->crowded().' then 1 else 0 end), 0) as crowded'
            .', coalesce(sum(case when '.$this->ignoring().' then 1 else 0 end), 0) as ignoring'
            .', coalesce(sum(case when '.$this->crowded().' or '.$this->ignoring().' then 1 else 0 end), 0) as tired'
        )->first();

        $people = (int) ($row->people ?? 0);
        $tired = (int) ($row->tired ?? 0);
        $score = $people > 0 ? (int) round($tired / $people * 100) : 0;

        return [
            'people' => $people,
            'crowded' => (int) ($row->crowded ?? 0),
            'ignoring' => (int) ($row->ignoring ?? 0),
            'tired' => $tired,
            'score' => $score,
            'level' => match (true) {
                $score >= 35 => 'high',
                $score >= 15 => 'medium',
                default => 'low',
            },
        ];
    }

    /** @return array<int, int> ids of the tired people in the broadcast's segment */
    public function tiredIds(Broadcast $broadcast): array
    {
        return $this->members($broadcast)
            ->whereRaw('('.$this->crowded().' or '.$this->ignoring().')')
            ->pluck('segment_person.person_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    protected function crowded(): string
    {
        return 'coalesce(lately.week, 0) >= '.self::A_WEEK;
    }

    protected function ignoring(): string
    {
        return '(coalesce(lately.messages, 0) >= '.self::IGNORED.' and coalesce(lately.engaged, 0) = 0)';
    }

    protected function members(Broadcast $broadcast): Builder
    {
        $lately = DB::table('messages')
            ->where('workspace_id', $broadcast->workspace_id)
            ->where('created_at', '>=', now()->subDays(self::LOOK_BACK_DAYS))
            ->whereNotNull('sent_at')
            ->groupBy('person_id')
            ->select('person_id')
            ->selectRaw('sum(case when sent_at >= ? then 1 else 0 end) as week', [now()->subDays(7)])
            ->selectRaw('count(*) as messages')
            ->selectRaw('count(coalesce(opened_at, clicked_at)) as engaged');

        return DB::table('segment_person')
            ->leftJoinSub($lately, 'lately', 'lately.person_id', '=', 'segment_person.person_id')
            ->where('segment_person.segment_id', $broadcast->segment_id);
    }
}
