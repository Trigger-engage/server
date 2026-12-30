<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Models\Broadcast;

/**
 * What a draft is for and who it leaves alone: its goal, its deadline, who is
 * left out to compare with, tired people, and each person's own hour. One set
 * of rules for the composer and the drafting tools.
 */
class BroadcastSettings
{
    public const HOLDOUT_MAX = 50;

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'no_goal' => ['sometimes', 'boolean'],
            'holdout_percent' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.self::HOLDOUT_MAX],
            'deadline_at' => ['sometimes', 'nullable', 'date'],
            'rest_tired' => ['sometimes', 'boolean'],
            'best_hour' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The columns to store, checked against each other and against what the
     * draft already has. Only what was passed is returned.
     *
     * @param  array<string, mixed>  $data  validated input, with goal_event_id where the goal changes
     * @return array<string, mixed>
     */
    public function changes(array $data, ?Broadcast $broadcast, string $timezone): array
    {
        // A host that has this code but not the migration yet has nowhere to
        // keep these. Its drafts still have to save.
        if (! ($broadcast ? $broadcast->hasInsightColumns() : Schema::hasColumn('broadcasts', 'no_goal'))) {
            return [];
        }

        $changes = array_intersect_key($data, self::rules());
        $hasGoal = array_key_exists('goal_event_id', $data) ? filled($data['goal_event_id']) : (bool) $broadcast?->hasGoal();
        $holdout = array_key_exists('holdout_percent', $changes) ? $changes['holdout_percent'] : $broadcast?->holdout_percent;

        // A goal and "no goal" can't both be true; the goal is the newer word.
        if ($hasGoal) {
            $changes = [...$changes, ...($broadcast === null || ($data['no_goal'] ?? false) || $broadcast->no_goal ? ['no_goal' => false] : [])];
        } elseif ($holdout) {
            throw ValidationException::withMessages(['holdout_percent' => 'Choose a goal first. Without one, there is nothing to compare.']);
        }

        if (filled($changes['deadline_at'] ?? null)) {
            $deadline = Carbon::parse($changes['deadline_at'], $timezone)->setTimezone(config('app.timezone'));
            if ($deadline->isPast()) {
                throw ValidationException::withMessages(['deadline_at' => 'This deadline has already passed. Choose a later one, or clear it.']);
            }
            $changes['deadline_at'] = $deadline;
        }

        return $changes;
    }
}
