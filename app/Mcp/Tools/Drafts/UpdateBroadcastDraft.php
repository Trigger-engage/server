<?php

namespace TriggerEngage\Server\Mcp\Tools\Drafts;

use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Engine\EmailLayoutRenderer;
use TriggerEngage\Server\Engine\TemplateRenderer;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Support\Audit;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Mcp\Tools\Drafts\Concerns\DraftsAbTests;
use TriggerEngage\Server\Mcp\Tools\Drafts\Concerns\DraftsContent;
use TriggerEngage\Server\Mcp\Tools\Drafts\Concerns\DraftsGoals;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Services\BroadcastAudience;

class UpdateBroadcastDraft extends Tool
{
    use DraftsAbTests, DraftsContent, DraftsGoals;

    public function __construct(EmailLayoutRenderer $layouts, TemplateRenderer $renderer, protected BroadcastAudience $audience)
    {
        $this->layouts = $layouts;
        $this->renderer = $renderer;
    }

    public function name(): string
    {
        return 'update_broadcast_draft';
    }

    public function title(): string
    {
        return 'Edit a broadcast draft';
    }

    public function description(): string
    {
        return 'Change a draft broadcast\'s name or content (subject, body, preheader, sender, delivery settings, topic) '
            .'or its A/B test (ab_test: versions, test group, automatic winner). '
            .'Name only the fields that change. Only drafts can be edited: once a person sends one it is history. The '
            .'audience and channel stay as created, as in the dashboard\'s composer. '
            .'goal_event names an event that counts as success within goal_window_days (1, 3, 7, 14 or 30); with a '
            .'goal, ab_test.leader_by can be converted and holdout_percent can leave people out to compare with. '
            .'Every broadcast needs a goal, or no_goal true, before it can be sent. See forecast_broadcast for what it will probably do.';
    }

    public function properties(): array
    {
        return [
            'broadcast_id' => ['type' => 'integer'],
            ...$this->contentProperties(creating: false),
            ...$this->abTestProperty(),
            ...$this->goalProperties(),
        ];
    }

    public function required(): array
    {
        return ['broadcast_id'];
    }

    public function rules(): array
    {
        return [
            'broadcast_id' => ['required', 'integer'],
            ...$this->contentRulesFor(creating: false),
            ...$this->abTestRules(),
            ...$this->goalRules(),
        ];
    }

    public function annotations(): array
    {
        return [...parent::annotations(), 'destructiveHint' => true, 'idempotentHint' => true];
    }

    public function handle(array $arguments, Context $context): array
    {
        /** @var Broadcast $broadcast */
        $broadcast = $this->findOwned(Broadcast::class, $arguments['broadcast_id'], $context, 'broadcast');

        if ($broadcast->isScheduled()) {
            throw new ToolError("Broadcast {$broadcast->id} is scheduled for {$context->time($broadcast->scheduled_at)}, so it can't be edited: it goes out as it is. A person cancels the schedule in the dashboard first.");
        }

        if (! $broadcast->isEditable()) {
            throw new ToolError("Broadcast {$broadcast->id} is {$broadcast->status}, not a draft, so it can't be edited.");
        }

        $content = [
            ...$broadcast->only('name', 'subject', 'body', 'layout', 'preheader', 'from_name', 'from_address', 'settings'),
            ...collect($arguments)->except(['broadcast_id', 'subscription_topic', 'ab_test', ...array_keys($this->goalProperties())])->all(),
            'channel' => $broadcast->channel,
        ];

        // Everything is checked before anything is saved, so a version with
        // broken Liquid doesn't leave the content changed and the test not.
        $checked = $this->checkedContent($content, $context);
        $topicId = $this->topicId($arguments, $context, $broadcast->subscription_topic_id);
        $goal = $this->plannedGoal($arguments, $broadcast, $context);
        $abTest = $this->plannedAbTest($arguments, $content, $broadcast->load('variants'), $context);

        $metric = $abTest !== null ? $abTest['metric'] : $broadcast->ab_metric;
        $hasGoal = array_key_exists('goal_event_id', $goal) ? filled($goal['goal_event_id']) : (bool) $broadcast->goal_event_id;
        if ($metric === 'converted' && ! $hasGoal) {
            throw new ToolError('leader_by "converted" needs a goal. Pass goal_event, or pick opened or clicked.');
        }

        DB::transaction(function () use ($broadcast, $checked, $topicId, $goal, $abTest): void {
            $broadcast->update([...$checked, ...$goal, 'subscription_topic_id' => $topicId]);
            if ($abTest !== null) {
                $this->applyAbTest($broadcast, $abTest);
            }
        });

        $fields = array_keys(collect($arguments)->except('broadcast_id')->all());
        Audit::record($context, 'broadcast.updated', $broadcast, "Edited broadcast draft \"{$broadcast->name}\": ".implode(', ', $fields).'.', ['fields' => $fields]);

        return [
            'broadcast' => $broadcast->only('id', 'name', 'channel', 'status', 'subject'),
            ...$this->goalSummary($broadcast->refresh(), $context),
            'changed' => $fields,
            'empty_in_preview' => $this->previewWarnings($content, $context),
            'audience_estimate' => $this->audience->estimate($broadcast->load('segment', 'channelConfiguration', 'subscriptionTopic')),
            'ab_test' => $this->abTestSummary($broadcast, $context),
            'url' => $context->url('broadcasts.edit', $broadcast),
        ];
    }
}
