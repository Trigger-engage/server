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

class PauseBroadcast extends Tool
{
    use ConfirmsLiveAction;

    public function __construct(protected BroadcastSender $sender) {}

    public function name(): string
    {
        return 'pause_broadcast';
    }

    public function title(): string
    {
        return 'Pause a broadcast';
    }

    public function description(): string
    {
        return 'Stop a broadcast that is still sending, as Pause in the dashboard does. People it has not reached yet are '
            .'kept waiting until unpause_broadcast; messages already sent can\'t be called back. It also holds an A/B '
            .'winner that would have gone out on its own. Two calls: a preview (how many got it, how many are waiting) and '
            .'a confirmation, then the call with that confirmation pauses. Sending carries on between the two, so ask the '
            .'person straight away, and pause only if they say yes.';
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
        if ($subject->isPaused()) {
            throw new ToolError("Broadcast \"{$subject->name}\" is already paused. unpause_broadcast carries on with it.");
        }

        if (! $subject->canBePaused()) {
            throw new ToolError("Broadcast \"{$subject->name}\" is {$subject->status}, not sending, so there is nothing to pause.");
        }
    }

    /**
     * Not the counts: they move with every message, and a confirmation that
     * died each time one went out could never be used.
     */
    protected function fingerprint(Model $subject): string
    {
        /** @var Broadcast $subject */
        return md5(json_encode([$subject->status, $subject->ab_winner, $subject->unpaused_at?->getTimestamp()]));
    }

    protected function preview(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $counts = $subject->recipients()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'broadcast' => $subject->only('id', 'name', 'channel', 'status'),
            'what_happens' => 'Nobody else gets it until it is unpaused. A message being sent at that moment still goes, and messages already sent can\'t be called back.',
            'already_sent' => (int) ($counts['sent'] ?? 0),
            'people_who_will_wait' => (int) ($counts['queued'] ?? 0),
            'held_for_the_ab_winner' => (int) ($counts[BroadcastRecipient::STATUS_HELD] ?? 0),
            'url' => $context->url('broadcasts.show', $subject),
        ];
    }

    protected function perform(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $waiting = $this->sender->pause($subject);

        return [
            'summary' => "Paused broadcast \"{$subject->name}\" with {$waiting} people still to send to.",
            'result' => [
                'broadcast' => $subject->fresh()->only('id', 'name', 'status'),
                'people_waiting' => $waiting,
                'url' => $context->url('broadcasts.show', $subject),
            ],
        ];
    }
}
