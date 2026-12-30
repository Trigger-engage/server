<?php

namespace TriggerEngage\Server\Mcp\Tools\Drafts\Concerns;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Event;
use TriggerEngage\Server\Services\BroadcastSettings;

/** A draft's goal, deadline and who it leaves out, for the drafting tools. */
trait DraftsGoals
{
    /** @return array<string, array<string, mixed>> */
    protected function goalProperties(): array
    {
        return [
            'goal_event' => ['type' => 'string', 'description' => 'Name of a tracked event that counts as success (see list_events). Empty string removes the goal. A broadcast can\'t be sent until it has a goal or no_goal is true.'],
            'goal_window_days' => ['type' => 'integer', 'enum' => Broadcast::GOAL_WINDOWS, 'description' => 'Days after a person\'s own message that the goal still counts (default 7).'],
            'no_goal' => ['type' => 'boolean', 'description' => 'Say on purpose that this broadcast isn\'t meant to get people to do anything we track.'],
            'holdout_percent' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => BroadcastSettings::HOLDOUT_MAX, 'description' => 'Leave this share of the people it could reach out at random, and compare them with the ones who got it. The only way to know what the message caused. Needs a goal. 5 to 10 is usual. null leaves nobody out.'],
            'deadline_at' => ['type' => ['string', 'null'], 'description' => 'When the news in it stops mattering, in the workspace\'s timezone, e.g. 2027-01-03 23:59. The report counts who opened before it.'],
            'rest_tired' => ['type' => 'boolean', 'description' => 'Skip people who got several messages this week or ignored the last few.'],
            'best_hour' => ['type' => 'boolean', 'description' => 'Send to each person at the hour they usually open, over the next 24 hours.'],
        ];
    }

    /** @return array<string, mixed> */
    protected function goalRules(): array
    {
        return [
            'goal_event' => ['nullable', 'string', 'max:255'],
            'goal_window_days' => ['nullable', 'integer', Rule::in(Broadcast::GOAL_WINDOWS)],
            ...BroadcastSettings::rules(),
        ];
    }

    /**
     * The columns to store. Absent keeps what the draft has.
     *
     * @return array<string, mixed>
     */
    protected function plannedGoal(array $arguments, ?Broadcast $broadcast, Context $context): array
    {
        $goal = $this->goal($arguments, $broadcast, $context);

        try {
            return [...$goal, ...app(BroadcastSettings::class)->changes([...$arguments, ...$goal], $broadcast, $context->workspace->timezone ?: config('app.timezone'))];
        } catch (ValidationException $exception) {
            throw new ToolError(collect($exception->errors())->flatten()->first());
        }
    }

    /** @return array<string, mixed> */
    protected function goal(array $arguments, ?Broadcast $broadcast, Context $context): array
    {
        if (! array_key_exists('goal_event', $arguments)) {
            return array_key_exists('goal_window_days', $arguments) && $broadcast?->goal_event_id
                ? ['goal_window_days' => $arguments['goal_window_days']]
                : [];
        }

        if (blank($arguments['goal_event'])) {
            return ['goal_event_id' => null, 'goal_window_days' => null];
        }

        $event = Event::query()->where('workspace_id', $context->workspace->id)->where('name', $arguments['goal_event'])->first();
        if (! $event) {
            throw new ToolError("No tracked event called \"{$arguments['goal_event']}\". See list_events.");
        }

        return ['goal_event_id' => $event->id, 'goal_window_days' => $arguments['goal_window_days'] ?? $broadcast?->goal_window_days ?? 7];
    }

    /** @return array<string, mixed> */
    protected function goalSummary(Broadcast $broadcast, Context $context): array
    {
        return [
            'goal' => $broadcast->hasGoal() ? ['event' => $broadcast->goalEvent?->name, 'window_days' => $broadcast->goal_window_days] : null,
            'ready_to_send' => $broadcast->goalIsSettled() ? true : 'Not yet: pass goal_event, or no_goal true. Ask the person which.',
            'left_out' => [
                'holdout_percent' => $broadcast->holdout_percent,
                'rest_tired' => (bool) $broadcast->rest_tired,
            ],
            'deadline_at' => $context->time($broadcast->deadline_at),
            'best_hour' => (bool) $broadcast->best_hour,
        ];
    }
}
