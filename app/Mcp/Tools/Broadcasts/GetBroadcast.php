<?php

namespace TriggerEngage\Server\Mcp\Tools\Broadcasts;

use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Support\HtmlText;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Services\BroadcastAudience;
use TriggerEngage\Server\Services\BroadcastInsights;
use TriggerEngage\Server\Services\BroadcastOutcomes;
use TriggerEngage\Server\Services\BroadcastVariants;

class GetBroadcast extends Tool
{
    public function __construct(protected BroadcastAudience $audience, protected BroadcastVariants $variants) {}

    public function name(): string
    {
        return 'get_broadcast';
    }

    public function title(): string
    {
        return 'Get a broadcast';
    }

    public function description(): string
    {
        return 'One broadcast\'s delivery report: its content, audience, outcome counts (sent, skipped, failed, still '
            .'pending), every distinct skip or failure reason with how many people it hit, and a sample of the people '
            .'who were skipped or failed. A draft shows its pre-send audience estimate instead. Under an A/B test, '
            .'ab_test lists each version with its sends, opens, clicks, unsubscribes, goal conversions and rates, which '
            .'version leads, and a verdict: too_early, not_clear or clear (95%+ confidence); with a test group, '
            .'ab_test.test_group says how many are held for the winner and which version went to them. goal counts '
            .'the people who did the goal event within its window, each from their own message. report has the rest: totals '
            .'(real_opened is people; opened also counts opens a mail app made on its own, and real_opened null means it went '
            .'out before the two were told apart), lift (against the people left out on purpose: extra is how many did the '
            .'goal because of the message), money that came in afterwards per event (in the currency\'s smallest unit; never '
            .'add the rows, since a wallet top-up spent on a purchase is in both), links with people per link, after_click, '
            .'cost (unsubscribes, spam complaints, bounces, support chats before and after), timing, groups, and forecast '
            .'against what was expected. brake says why it paused itself. debrief is the summary written two days after.';
    }

    public function properties(): array
    {
        return [
            'broadcast_id' => ['type' => 'integer'],
            'sample' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 50, 'description' => 'How many skipped or failed recipients to list (default 10).'],
        ];
    }

    public function required(): array
    {
        return ['broadcast_id'];
    }

    public function rules(): array
    {
        return ['broadcast_id' => ['required', 'integer'], 'sample' => ['nullable', 'integer', 'min:0', 'max:50']];
    }

    public function handle(array $arguments, Context $context): array
    {
        /** @var Broadcast $broadcast */
        $broadcast = $this->findOwned(Broadcast::class, $arguments['broadcast_id'], $context, 'broadcast');
        $broadcast->load('segment:id,name', 'template:id,name', 'channelConfiguration:id,name,driver', 'subscriptionTopic:id,key,name');

        $counts = $broadcast->recipients()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $content = $broadcast->messageTemplate();
        [$body, $truncated] = HtmlText::cap($broadcast->channel === 'email' ? HtmlText::from($content->body) : (string) $content->body, 5000);

        return [
            'broadcast' => [
                ...$broadcast->only('id', 'name', 'channel', 'status'),
                'segment' => $broadcast->segment?->only('id', 'name'),
                'template' => $broadcast->template?->only('id', 'name'),
                'delivery_channel' => $broadcast->channelConfiguration?->only('id', 'name', 'driver'),
                'topic' => $broadcast->subscriptionTopic?->only('key', 'name'),
                'subject' => $context->redactor->text($content->subject),
                'body' => $context->redactor->text($body),
                'body_truncated' => $truncated,
                'created_at' => $context->time($broadcast->created_at),
                'scheduled_for' => $broadcast->isScheduled() ? $context->time($broadcast->scheduled_at) : null,
                // A scheduled send that didn't happen, back to being a draft.
                'missed_schedule' => $broadcast->status === 'draft' && $broadcast->schedule_error
                    ? ['at' => $context->time($broadcast->scheduled_at), 'why' => $broadcast->schedule_error]
                    : null,
                'started_at' => $context->time($broadcast->started_at),
                'paused_at' => $context->time($broadcast->paused_at),
                'completed_at' => $context->time($broadcast->completed_at),
                'url' => $context->url($broadcast->isUnsent() ? 'broadcasts.edit' : 'broadcasts.show', $broadcast),
            ],
            'audience_estimate' => $broadcast->isUnsent() && $broadcast->segment ? $this->audience->estimate($broadcast) : null,
            'counts' => [
                'sent' => (int) ($counts['sent'] ?? 0),
                'skipped' => (int) ($counts['skipped'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
                'pending' => (int) (($counts['queued'] ?? 0) + ($counts['sending'] ?? 0)),
                // Held back by an A/B test group, waiting for the winner.
                'held' => (int) ($counts['held'] ?? 0),
                // Left out on purpose, to compare with. Never sent to.
                'holdout' => (int) ($counts['holdout'] ?? 0),
                'total' => (int) $counts->sum(),
            ],
            'ab_test' => $this->abTest($broadcast, $context),
            'goal' => $broadcast->isUnsent()
                ? ($broadcast->hasGoal() ? ['event' => $broadcast->goalEvent?->name, 'window_days' => $broadcast->goal_window_days] : null)
                : $this->variants->goal($broadcast),
            'report' => $broadcast->isUnsent() || ! $broadcast->hasInsightColumns() ? null : app(BroadcastInsights::class)->for($broadcast),
            'brake' => $broadcast->brake_reason ? ['reason' => $broadcast->brake_reason, 'at' => $context->time($broadcast->braked_at), 'turned_off' => $broadcast->brakes_off] : null,
            'debrief' => $broadcast->debrief,
            'reasons' => app(BroadcastOutcomes::class)->reasons($broadcast)
                ->take(20)
                ->map(fn (array $reason) => [
                    'status' => $reason['status'],
                    'reason' => $context->redactor->text($reason['plain'] ?? $reason['error']),
                    'people' => $reason['total'],
                ])->values()->all(),
            'problem_recipients' => $broadcast->recipients()
                ->whereIn('status', ['skipped', 'failed'])
                ->with('person:id,external_id,anonymous_id,email,phone')
                ->orderByDesc('id')
                ->limit((int) ($arguments['sample'] ?? 10))
                ->get()
                ->map(fn (BroadcastRecipient $recipient) => [
                    'person' => $context->person($recipient->person),
                    'status' => $recipient->status,
                    'reason' => $context->redactor->text($recipient->error),
                    'message_id' => $recipient->message_id,
                ])->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    protected function abTest(Broadcast $broadcast, Context $context): ?array
    {
        $results = $this->variants->results($broadcast);
        if ($results === null) {
            return null;
        }

        $results['variants'] = array_map(fn (array $variant) => [...$variant, 'subject' => $context->redactor->text($variant['subject'])], $results['variants']);

        return $results;
    }
}
