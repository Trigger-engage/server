<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Broadcast;

/**
 * How much of an audience has had enough of us lately: people who got several
 * messages in the past week, or who left the last few emails unopened. The next
 * one is the one they unsubscribe from or mark as spam.
 */
class AudienceFatigue
{
    /** This many messages in seven days, from anything Trigger Engage sends. */
    public const A_WEEK = 3;

    /**
     * This many emails in LOOK_BACK_DAYS without opening or clicking a single
     * one. Emails only: nobody can open an SMS, and a push that was read on the
     * lock screen looks just like one that was ignored.
     */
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
        return '(coalesce(lately.emails, 0) >= '.self::IGNORED.' and coalesce(lately.engaged, 0) = 0)';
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
            ->selectRaw("sum(case when channel = 'email' then 1 else 0 end) as emails")
            ->selectRaw("sum(case when channel = 'email' and coalesce(opened_at, clicked_at) is not null then 1 else 0 end) as engaged");

        return DB::table('segment_person')
            ->leftJoinSub($lately, 'lately', 'lately.person_id', '=', 'segment_person.person_id')
            ->where('segment_person.segment_id', $broadcast->segment_id);
    }
}
