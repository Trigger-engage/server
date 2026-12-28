<?php

namespace TriggerEngage\Server\Mcp\Tools\Live;

use Illuminate\Database\Eloquent\Model;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Mcp\Tools\Live\Concerns\ConfirmsLiveAction;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\EmailLinks;

class UnpauseBroadcast extends Tool
{
    use ConfirmsLiveAction;

    public function __construct(protected BroadcastSender $sender) {}

    public function name(): string
    {
        return 'unpause_broadcast';
    }

    public function title(): string
    {
        return 'Unpause a broadcast';
    }

    public function description(): string
    {
        return 'Carry on with a paused broadcast from where it stopped, as Unpause in the dashboard does. It goes to the '
            .'people who had not got it yet, and not again to the ones who had. This reaches real people. Two calls: a '
            .'preview (how many got it, how many it goes to now, how long it has been paused) and a confirmation, then the '
            .'call with that confirmation unpauses. Show the person the preview and unpause only if they say yes. Follow '
            .'progress with get_broadcast.';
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
        if (! $subject->isPaused()) {
            throw new ToolError("Broadcast \"{$subject->name}\" is {$subject->status}, not paused.");
        }

        if ($subject->channel === 'email' && ($root = app(EmailLinks::class)->unusableSendingRoot()) !== null) {
            throw new ToolError(app(EmailLinks::class)->sendRefusal($root));
        }
    }

    protected function fingerprint(Model $subject): string
    {
        /** @var Broadcast $subject */
        return md5(json_encode([$subject->status, $subject->paused_at?->getTimestamp(), $this->waiting($subject)]));
    }

    protected function preview(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        return [
            'broadcast' => $subject->only('id', 'name', 'channel', 'status'),
            'paused_since' => $context->time($subject->paused_at),
            'already_sent' => $subject->recipients()->where('status', 'sent')->count(),
            'goes_to_now' => $this->waiting($subject),
            'held_for_the_ab_winner' => $subject->recipients()->where('status', BroadcastRecipient::STATUS_HELD)->count(),
            'subject' => $context->redactor->text($subject->messageTemplate()->subject),
            'cannot_be_undone' => true,
            'url' => $context->url('broadcasts.show', $subject),
        ];
    }

    protected function perform(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $queued = $this->sender->unpause($subject, afterResponse: true);

        return [
            'summary' => "Unpaused broadcast \"{$subject->name}\" for the {$queued} people it had not reached.",
            'result' => [
                'broadcast' => $subject->fresh()->only('id', 'name', 'status'),
                'recipients_queued' => $queued,
                'follow_progress' => 'get_broadcast shows sent, skipped and failed counts as they come in.',
                'url' => $context->url('broadcasts.show', $subject),
            ],
        ];
    }

    protected function waiting(Broadcast $broadcast): int
    {
        return $broadcast->recipients()->where('status', 'queued')->count();
    }
}
