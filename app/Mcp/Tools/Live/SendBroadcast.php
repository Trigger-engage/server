<?php

namespace TriggerEngage\Server\Mcp\Tools\Live;

use Illuminate\Database\Eloquent\Model;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Support\HtmlText;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Mcp\Tools\Live\Concerns\ConfirmsLiveAction;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Services\BroadcastAudience;
use TriggerEngage\Server\Services\BroadcastForecast;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\BroadcastVariants;
use TriggerEngage\Server\Services\EmailLinks;

class SendBroadcast extends Tool
{
    use ConfirmsLiveAction;

    public function __construct(
        protected BroadcastAudience $audience,
        protected BroadcastSender $sender,
    ) {}

    public function name(): string
    {
        return 'send_broadcast';
    }

    public function title(): string
    {
        return 'Send a broadcast';
    }

    public function description(): string
    {
        return 'Send a draft broadcast to its segment now, as Send now in the dashboard does (a scheduled one goes out now '
            .'instead of at its time; schedule_broadcast sets a time). This reaches real people and can\'t be undone. Two calls: the first returns a preview (who receives it and who is skipped and why, the channel, the '
            .'subject and the start of the message) and a confirmation; only the second call, with that confirmation, '
            .'sends. If the content or the audience changes in between, the confirmation stops working. Show the person the '
            .'preview and send only if they say yes. Follow progress with get_broadcast.';
    }

    public function properties(): array
    {
        return ['broadcast_id' => ['type' => 'integer'], ...$this->confirmationProperty()];
    }

    public function required(): array
    {
        return ['broadcast_id'];
    }

    public function rules(): array
    {
        return ['broadcast_id' => ['required', 'integer'], 'confirmation' => ['nullable', 'string', 'max:200']];
    }

    protected function subject(array $arguments, Context $context): Model
    {
        return $this->findOwned(Broadcast::class, $arguments['broadcast_id'], $context, 'broadcast')
            ->load('segment', 'channelConfiguration', 'subscriptionTopic', 'template', 'variants');
    }

    protected function guard(Model $subject, Context $context): void
    {
        $this->guardReady($subject);

        /** @var Broadcast $subject */
        if ($this->audience->estimate($subject)['sendable'] === 0) {
            throw new ToolError("Nobody in segment \"{$subject->segment->name}\" can receive this {$subject->channel}: everyone would be skipped. See get_broadcast for why.");
        }

        if ($subject->channel === 'email' && ($root = app(EmailLinks::class)->unusableSendingRoot()) !== null) {
            throw new ToolError(app(EmailLinks::class)->sendRefusal($root));
        }
    }

    /** Written, with a goal, and not sent to anyone yet. */
    protected function guardReady(Broadcast $subject): void
    {
        if (! $subject->isUnsent()) {
            throw new ToolError("Broadcast \"{$subject->name}\" is {$subject->status}; only a draft can be sent. Use get_broadcast for its report.");
        }

        if (! $subject->segment || ! $subject->channelConfiguration) {
            throw new ToolError('This broadcast has lost its segment or its delivery channel. Fix it in the dashboard.');
        }

        if ($subject->hasInsightColumns() && ! $subject->goalIsSettled()) {
            throw new ToolError("Broadcast \"{$subject->name}\" has no goal yet. Ask the person what it should get people to do, then set goal_event with update_broadcast_draft, or no_goal true if there is nothing to count.");
        }
    }

    protected function fingerprint(Model $subject): string
    {
        /** @var Broadcast $subject */
        return md5(json_encode([
            $subject->status,
            $subject->only('name', 'subject', 'body', 'preheader', 'settings', 'from_name', 'from_address', 'segment_id', 'channel_id', 'subscription_topic_id'),
            // Versions live in their own rows, so editing one doesn't touch the
            // broadcast's updated_at: they have to be in here themselves.
            $subject->only('ab_metric', 'ab_test_percent', 'ab_winner_after_hours', 'steer_every_hours'),
            $subject->only('goal_event_id', 'goal_window_days', 'no_goal', 'holdout_percent', 'rest_tired', 'best_hour'),
            $subject->deadline_at?->getTimestamp(),
            $subject->scheduled_at?->getTimestamp(),
            $subject->variants->map->only('key', 'weight', 'subject', 'preheader', 'body')->values()->all(),
            $subject->updated_at?->getTimestamp(),
            $subject->segment->people()->count(),
        ]));
    }

    protected function preview(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $content = $subject->messageTemplate();
        [$excerpt, $cut] = HtmlText::cap($subject->channel === 'email' ? HtmlText::from($content->body) : (string) $content->body, 800);

        return [
            'broadcast' => $subject->only('id', 'name', 'channel'),
            ...($subject->isScheduled() ? ['scheduled_for' => $context->time($subject->scheduled_at)] : []),
            'audience' => [
                'segment' => $subject->segment->only('id', 'name'),
                ...$this->audience->estimate($subject),
            ],
            'via' => $subject->channelConfiguration->only('id', 'name', 'driver'),
            'from' => trim(($content->from_name ?? '').' '.($content->from_address ? '<'.$content->from_address.'>' : '')) ?: 'the channel\'s sender',
            'topic' => $subject->subscriptionTopic?->only('key', 'name'),
            'subject' => $context->redactor->text($content->subject),
            'message_start' => $context->redactor->text($excerpt).($cut ? '…' : ''),
            'ab_test' => $this->abTest($subject, $context),
            'goal' => $subject->hasGoal() ? ['event' => $subject->goalEvent?->name, 'window_days' => $subject->goal_window_days] : null,
            // Who it leaves out on purpose, what it will probably do and
            // whether these people have had a lot from us lately.
            'forecast' => $subject->hasInsightColumns() ? rescue(fn () => app(BroadcastForecast::class)->for($subject)) : null,
            'cannot_be_undone' => true,
            'url' => $context->url('broadcasts.edit', $subject),
        ];
    }

    /**
     * Who gets which version, and how many are held for the winner, so the
     * person confirms the split as well as the message.
     *
     * @return array<string, mixed>|null
     */
    protected function abTest(Broadcast $broadcast, Context $context): ?array
    {
        if (! $broadcast->isAbTest()) {
            return null;
        }

        $total = $broadcast->segment->people()->count();
        $weights = max(1, $broadcast->variants->sum('weight'));
        $testing = app(BroadcastVariants::class)->testGroupSize($broadcast, $total);

        return [
            'versions' => $broadcast->variants->map(fn ($variant) => [
                'key' => $variant->key,
                'share_percent' => round($variant->weight / $weights * 100, 1),
                'subject' => $context->redactor->text((string) $broadcast->messageTemplate($variant->key)->subject),
            ])->values()->all(),
            'leader_by' => $broadcast->abMetric(),
            'test_group_percent' => $broadcast->ab_test_percent,
            'tested_now' => $testing,
            'held_for_winner' => $total - $testing,
            'winner' => match (true) {
                ! $broadcast->ab_test_percent => 'No test group: every version goes to its full share now.',
                $broadcast->isSteered() => "The held people get it in growing waves, {$broadcast->steer_every_hours} hours apart, more of them with the version doing better. It pauses itself if it is going wrong.",
                (bool) $broadcast->ab_winner_after_hours => "The winning version goes to the held people {$broadcast->ab_winner_after_hours} hours after sending, if it clearly won. If none did, a person picks on the delivery report.",
                default => 'A person picks the version the held people get, on the delivery report.',
            },
        ];
    }

    protected function perform(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        // After the response: a large audience must not hold the caller's
        // request open on a sync queue until it times out mid-send.
        $queued = $this->sender->send($subject, afterResponse: true);

        return [
            'summary' => "Sent broadcast \"{$subject->name}\" to {$queued} people.",
            'result' => [
                'broadcast' => $subject->fresh()->only('id', 'name', 'status'),
                'recipients_queued' => $queued,
                'follow_progress' => 'get_broadcast shows sent, skipped and failed counts as they come in.',
                'url' => $context->url('broadcasts.show', $subject),
            ],
        ];
    }
}
