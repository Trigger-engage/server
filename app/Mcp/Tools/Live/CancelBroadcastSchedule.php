<?php

namespace TriggerEngage\Server\Mcp\Tools\Live;

use Illuminate\Database\Eloquent\Model;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Mcp\Tools\Live\Concerns\ConfirmsLiveAction;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Services\BroadcastSender;

class CancelBroadcastSchedule extends Tool
{
    use ConfirmsLiveAction;

    public function __construct(protected BroadcastSender $sender) {}

    public function name(): string
    {
        return 'cancel_broadcast_schedule';
    }

    public function title(): string
    {
        return 'Cancel a scheduled broadcast';
    }

    public function description(): string
    {
        return 'Stop a scheduled broadcast from going out. It becomes a draft again, with its content kept, and can be '
            .'edited, scheduled again or sent. To move it to another time, use schedule_broadcast. One that has already '
            .'started going out can\'t be cancelled; pause_broadcast stops it for the people it hasn\'t reached. Two '
            .'calls: a preview and a confirmation, then the call with that confirmation cancels.';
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
        return $this->findOwned(Broadcast::class, $arguments['broadcast_id'], $context, 'broadcast');
    }

    protected function guard(Model $subject, Context $context): void
    {
        /** @var Broadcast $subject */
        if (! $subject->isScheduled()) {
            throw new ToolError("Broadcast \"{$subject->name}\" is {$subject->status}, not scheduled, so there is nothing to cancel."
                .($subject->status === 'sending' ? ' pause_broadcast stops it for the people it hasn\'t reached.' : ''));
        }
    }

    protected function fingerprint(Model $subject): string
    {
        /** @var Broadcast $subject */
        return md5(json_encode([$subject->status, $subject->scheduled_at?->getTimestamp()]));
    }

    protected function preview(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        return [
            'broadcast' => $subject->only('id', 'name', 'channel', 'status'),
            'scheduled_for' => $context->time($subject->scheduled_at),
            'what_happens' => 'It won\'t go out. It becomes a draft again and keeps its content.',
            'url' => $context->url('broadcasts.edit', $subject),
        ];
    }

    protected function perform(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $was = $context->time($subject->scheduled_at);
        $this->sender->cancelSchedule($subject);

        return [
            'summary' => "Cancelled broadcast \"{$subject->name}\", which was scheduled for {$was}.",
            'result' => [
                'broadcast' => $subject->fresh()->only('id', 'name', 'status'),
                'url' => $context->url('broadcasts.edit', $subject),
            ],
        ];
    }
}
