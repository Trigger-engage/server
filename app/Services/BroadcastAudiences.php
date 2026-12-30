<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Engine\SegmentManager;
use TriggerEngage\Server\Engine\SegmentRuleQuery;
use TriggerEngage\Server\Engine\SegmentRuleValidator;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Support\EventWords;

/**
 * The people behind each number on a broadcast's report, as an audience: the
 * ones who clicked and didn't finish, the ones who never opened. It is a rule
 * like any other, so the audience goes on changing as people act.
 */
class BroadcastAudiences
{
    public const CLICKED_NO_GOAL = 'clicked_no_goal';

    /** Result => how the name of the audience starts. */
    public const RESULTS = [
        'received' => 'Got',
        'opened' => 'Opened',
        'not_opened' => "Didn't open",
        'clicked' => 'Clicked',
        'opened_not_clicked' => "Opened but didn't click",
        self::CLICKED_NO_GOAL => "Clicked but didn't finish",
        'goal' => 'Reached the goal of',
        'no_goal' => "Didn't reach the goal of",
        'replied' => 'Replied to',
        'failed' => 'Never got',
        'holdout' => 'Left out of',
    ];

    public const NEEDS_GOAL = [self::CLICKED_NO_GOAL, 'goal', 'no_goal'];

    public function __construct(
        protected BroadcastOutcomes $outcomes,
        protected SegmentRuleQuery $rules,
        protected SegmentRuleValidator $validator,
        protected SegmentManager $segments,
    ) {}

    /** @return Builder<Person> */
    public function people(Broadcast $broadcast, string $result, ?string $link = null): Builder
    {
        return $this->rules->forWorkspace($broadcast->workspace_id, $this->rule($broadcast, $result, $link));
    }

    /** Save them as a segment that keeps itself up to date. */
    public function save(Broadcast $broadcast, string $result, ?string $link = null, ?string $name = null): Segment
    {
        $rules = $this->validator->validate($this->rule($broadcast, $result, $link), $broadcast->workspace_id);
        $name = $this->freeName($broadcast, $name ?: ($result === 'goal' ? EventWords::title($broadcast->goalEvent?->name).' after' : self::RESULTS[$result]).' "'.$broadcast->name.'"');

        $segment = Segment::query()->create([
            'workspace_id' => $broadcast->workspace_id,
            'name' => $name,
            'type' => Segment::TYPE_RULE,
            'description' => 'Made from the report of "'.$broadcast->name.'".',
            'rules' => $rules,
        ]);
        // Quietly: these people entered an audience someone just made, which
        // is no reason to start them on a journey.
        $this->segments->recompute($segment, quiet: true);

        return $segment;
    }

    /**
     * The recipients a rule means, for SegmentRuleQuery to look people up in.
     *
     * @param  array<string, mixed>  $condition
     */
    public function recipients(array $condition): ?QueryBuilder
    {
        $broadcast = Broadcast::query()->find($condition['broadcast_id'] ?? null);
        $result = $condition['result'] ?? '';
        if (! $broadcast || (in_array($result, self::NEEDS_GOAL, true) && ! $broadcast->hasGoal())) {
            return null;
        }

        $opened = $broadcast->channel === 'email' && $broadcast->tellsRealOpensApart() ? 'messages.human_opened_at' : 'messages.opened_at';
        $query = DB::table('broadcast_recipients')
            ->leftJoin('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->where('broadcast_recipients.broadcast_id', $broadcast->id)
            ->where('broadcast_recipients.status', match ($result) {
                'failed' => 'failed',
                'holdout' => BroadcastRecipient::STATUS_HOLDOUT,
                default => 'sent',
            });
        $goal = fn () => $this->outcomes->didGoal($broadcast);

        match ($result) {
            'opened' => $query->whereNotNull($opened),
            'not_opened' => $query->whereNull($opened),
            'clicked' => $query->whereNotNull('messages.clicked_at'),
            'opened_not_clicked' => $query->whereNotNull($opened)->whereNull('messages.clicked_at'),
            self::CLICKED_NO_GOAL => $query->whereNotNull('messages.clicked_at')->whereNotExists($goal()),
            'goal' => $query->whereExists($goal()),
            'no_goal' => $query->whereNotExists($goal()),
            'replied' => $query->whereNotNull('messages.replied_at'),
            default => $query,
        };

        if (filled($condition['link'] ?? null)) {
            $query->whereExists(fn ($clicks) => $clicks->selectRaw('1')->from('message_clicks')
                ->whereColumn('message_clicks.message_id', 'messages.id')
                ->where('message_clicks.automatic', false)
                ->where('message_clicks.url_key', $condition['link']));
        }

        return $query;
    }

    /** @return array{match: string, conditions: array<int, array<string, mixed>>} */
    protected function rule(Broadcast $broadcast, string $result, ?string $link): array
    {
        if (in_array($result, self::NEEDS_GOAL, true) && ! $broadcast->hasGoal()) {
            throw ValidationException::withMessages(['result' => 'This broadcast had no goal, so nobody can be picked by it.']);
        }

        return ['match' => 'all', 'conditions' => [['kind' => 'broadcast', 'broadcast_id' => $broadcast->id, 'result' => $result, 'link' => $link]]];
    }

    protected function freeName(Broadcast $broadcast, string $wanted): string
    {
        $wanted = mb_substr($wanted, 0, 140);
        $taken = Segment::query()->where('workspace_id', $broadcast->workspace_id)->where('name', 'like', addcslashes($wanted, '%_\\').'%')->pluck('name');
        $name = $wanted;
        for ($copy = 2; $taken->contains($name); $copy++) {
            $name = "{$wanted} ({$copy})";
        }

        return $name;
    }
}
