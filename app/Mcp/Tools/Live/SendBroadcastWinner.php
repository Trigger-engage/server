<?php

namespace TriggerEngage\Server\Mcp\Tools\Live;

use Illuminate\Database\Eloquent\Model;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Support\HtmlText;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Mcp\Tools\Live\Concerns\ConfirmsLiveAction;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\BroadcastVariant;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\BroadcastVariants;
use TriggerEngage\Server\Services\EmailLinks;

class SendBroadcastWinner extends Tool
{
    use ConfirmsLiveAction;

    /** The version this call asked for; null means the leader. */
    protected ?string $requested = null;

    /** @var array<string, mixed>|null the A/B results, read once per call */
    protected ?array $results = null;

    public function __construct(protected BroadcastSender $sender, protected BroadcastVariants $variants) {}

    public function name(): string
    {
        return 'send_broadcast_winner';
    }

    public function title(): string
    {
        return 'Send an A/B test\'s winner to the rest';
    }

    public function description(): string
    {
        return 'Under a broadcast A/B test with a test group, send one version to everyone held back for the winner, as '
            .'"Send version X to the remaining N" on the delivery report does. version defaults to the leading one; name '
            .'another to send it instead. This reaches real people, runs once and can\'t be undone. Two calls: the first '
            .'returns a preview (how many are waiting, how each version did in the test, the chosen version\'s subject and '
            .'the start of its message) and a confirmation; only the second call, with the same arguments and that '
            .'confirmation, sends. If the results change the leader, or anything else in the preview changes, the '
            .'confirmation stops working. Show the person the preview and send only if they say yes. get_broadcast shows '
            .'the test\'s results and how many are waiting (counts.held).';
    }

    public function properties(): array
    {
        return [
            'broadcast_id' => ['type' => 'integer'],
            'version' => ['type' => 'string', 'enum' => BroadcastVariant::KEYS, 'description' => 'The version to send. Leave out to send the one leading on the test\'s metric.'],
            ...$this->confirmationProperty(),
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
            'version' => ['nullable', 'string', 'in:'.implode(',', BroadcastVariant::KEYS)],
            'confirmation' => ['nullable', 'string', 'max:200'],
        ];
    }

    protected function subject(array $arguments, Context $context): Model
    {
        $this->requested = $arguments['version'] ?? null;
        $this->results = null;

        return $this->findOwned(Broadcast::class, $arguments['broadcast_id'], $context, 'broadcast')
            ->load('segment', 'channelConfiguration', 'template', 'variants');
    }

    protected function guard(Model $subject, Context $context): void
    {
        /** @var Broadcast $subject */
        if (! $subject->isAbTest() || ! $subject->ab_test_percent) {
            throw new ToolError("Broadcast \"{$subject->name}\" has no A/B test group, so no one is waiting for a winner.");
        }

        if ($subject->ab_winner) {
            throw new ToolError("Version {$subject->ab_winner} of \"{$subject->name}\" already went to the people waiting for the winner. It can only be sent once.");
        }

        if ($subject->status === 'draft') {
            throw new ToolError("Broadcast \"{$subject->name}\" is still a draft. Send it with send_broadcast first; the winner goes out after the test.");
        }

        if ($subject->isPaused()) {
            throw new ToolError("Broadcast \"{$subject->name}\" is paused. Unpause it with unpause_broadcast before sending the winner.");
        }

        if ($this->held($subject) === 0) {
            throw new ToolError("No one in \"{$subject->name}\" is waiting for the winner.");
        }

        if ($this->requested !== null && ! $subject->variants->contains('key', $this->requested)) {
            throw new ToolError("Broadcast \"{$subject->name}\" has no version {$this->requested}. It has ".$subject->variants->pluck('key')->implode(', ').'.');
        }

        if ($this->chosen($subject) === null) {
            throw new ToolError('No version is ahead on '.($subject->abMetric() === 'clicked' ? 'click' : 'open')
                .' rate yet, so there is no leader to send. Wait for more results, or name the version to send.');
        }

        if ($subject->channel === 'email' && ($root = app(EmailLinks::class)->unusableSendingRoot()) !== null) {
            throw new ToolError(app(EmailLinks::class)->sendRefusal($root));
        }
    }

    protected function fingerprint(Model $subject): string
    {
        /** @var Broadcast $subject */
        $chosen = $this->chosen($subject);

        return md5(json_encode([
            $subject->ab_winner,
            $chosen,
            $subject->variants->firstWhere('key', $chosen)?->only('weight', 'subject', 'preheader', 'body'),
            $subject->only('subject', 'body', 'preheader', 'settings', 'from_name', 'from_address', 'channel_id', 'subscription_topic_id'),
            $subject->updated_at?->getTimestamp(),
            $this->held($subject),
        ]));
    }

    protected function preview(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $chosen = $this->chosen($subject);
        $results = $this->results($subject);
        $content = $subject->messageTemplate($chosen);
        [$excerpt, $cut] = HtmlText::cap($subject->channel === 'email' ? HtmlText::from($content->body) : (string) $content->body, 800);

        return [
            'broadcast' => $subject->only('id', 'name', 'channel'),
            'people_waiting' => $this->held($subject),
            'version' => $chosen,
            'is_leader' => $chosen === $results['leading'],
            'leading' => $results['leading'],
            'leader_by' => $results['metric'],
            'test_results' => array_map(fn (array $variant) => [
                'version' => $variant['key'],
                'sent' => $variant['sent'],
                'opened' => $variant['opened'],
                'clicked' => $variant['clicked'],
                'open_rate' => $variant['open_rate'],
                'click_rate' => $variant['click_rate'],
            ], $results['variants']),
            'via' => $subject->channelConfiguration?->only('id', 'name', 'driver'),
            'subject' => $context->redactor->text((string) $content->subject),
            'message_start' => $context->redactor->text($excerpt).($cut ? '…' : ''),
            'test_results_stay_as_they_are' => true,
            'cannot_be_undone' => true,
            'url' => $context->url('broadcasts.show', $subject),
        ];
    }

    protected function perform(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $chosen = $this->chosen($subject);
        $queued = $this->sender->sendWinner($subject, $chosen, afterResponse: true);

        return [
            'summary' => "Sent version {$chosen} of broadcast \"{$subject->name}\" to the {$queued} people waiting for the winner.",
            'result' => [
                'broadcast' => $subject->fresh()->only('id', 'name', 'status', 'ab_winner'),
                'version' => $chosen,
                'recipients_queued' => $queued,
                'follow_progress' => 'get_broadcast shows sent, skipped and failed counts as they come in.',
                'url' => $context->url('broadcasts.show', $subject),
            ],
        ];
    }

    protected function chosen(Broadcast $broadcast): ?string
    {
        return $this->requested ?? $this->results($broadcast)['leading'];
    }

    /** @return array<string, mixed> */
    protected function results(Broadcast $broadcast): array
    {
        return $this->results ??= $this->variants->results($broadcast);
    }

    protected function held(Broadcast $broadcast): int
    {
        return $broadcast->recipients()->where('status', BroadcastRecipient::STATUS_HELD)->count();
    }
}
