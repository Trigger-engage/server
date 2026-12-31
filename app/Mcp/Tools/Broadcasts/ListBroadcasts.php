<?php

namespace TriggerEngage\Server\Mcp\Tools\Broadcasts;

use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Services\BroadcastAudience;
use TriggerEngage\Server\Services\BroadcastStats;

class ListBroadcasts extends Tool
{
    public function __construct(protected BroadcastAudience $audience, protected BroadcastStats $stats) {}

    public function name(): string
    {
        return 'list_broadcasts';
    }

    public function title(): string
    {
        return 'List broadcasts';
    }

    public function description(): string
    {
        return 'One-off sends to a segment, newest first: channel, status, audience segment, template and delivery '
            .'channel, outcome counts (sent, skipped, failed) and, once sent, results: people who opened, clicked, '
            .'unsubscribed and did the goal, with rates. Drafts and scheduled ones carry a pre-send audience estimate: how many '
            .'members would actually receive it and how many would be skipped for no address, suppression or a topic opt-out.';
    }

    public function properties(): array
    {
        return [
            'status' => ['type' => 'string', 'description' => 'draft, scheduled, sending, paused or completed.'],
            'search' => ['type' => 'string', 'description' => 'Only broadcasts whose name contains this text.'],
            ...$this->paginationProperties(),
        ];
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', 'max:30'],
            'search' => ['nullable', 'string', 'max:150'],
            ...$this->paginationRules(),
        ];
    }

    public function handle(array $arguments, Context $context): array
    {
        $query = Broadcast::query()
            ->where('workspace_id', $context->workspace->id)
            ->when($arguments['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($arguments['search'] ?? null, fn ($query, $search) => $query->where('name', 'like', '%'.$search.'%'))
            ->with('segment:id,name', 'template:id,name', 'channelConfiguration:id,name,driver')
            ->withCount([
                'recipients',
                'recipients as sent_count' => fn ($query) => $query->where('status', 'sent'),
                'recipients as skipped_count' => fn ($query) => $query->where('status', 'skipped'),
                'recipients as failed_count' => fn ($query) => $query->where('status', 'failed'),
            ])
            ->orderByDesc('id');

        return $this->page($query, $arguments, fn (Broadcast $broadcast) => [
            ...$broadcast->only('id', 'name', 'channel', 'status'),
            'results' => $this->results($broadcast),
            'segment' => $broadcast->segment?->only('id', 'name'),
            'template' => $broadcast->template?->only('id', 'name'),
            'delivery_channel' => $broadcast->channelConfiguration?->only('id', 'name', 'driver'),
            'recipients' => [
                'total' => (int) $broadcast->recipients_count,
                'sent' => (int) $broadcast->sent_count,
                'skipped' => (int) $broadcast->skipped_count,
                'failed' => (int) $broadcast->failed_count,
            ],
            'audience_estimate' => $broadcast->isUnsent() && $broadcast->segment ? $this->audience->estimate($broadcast) : null,
            'created_at' => $context->time($broadcast->created_at),
            'scheduled_for' => $broadcast->isScheduled() ? $context->time($broadcast->scheduled_at) : null,
            'started_at' => $context->time($broadcast->started_at),
            'completed_at' => $context->time($broadcast->completed_at),
            'url' => $context->url($broadcast->isUnsent() ? 'broadcasts.edit' : 'broadcasts.show', $broadcast),
        ], fn ($broadcasts) => $this->stats->freshen($broadcasts));
    }

    /** @return array<string, mixed>|null */
    protected function results(Broadcast $broadcast): ?array
    {
        if ($broadcast->isUnsent()) {
            return null;
        }

        return $broadcast->stats === null ? null : collect($broadcast->stats)->only(
            'delivered', 'opened', 'real_opened', 'real_open_rate', 'clicked', 'click_rate', 'unsubscribed', 'complained', 'bounced', 'replied', 'converted', 'conversion_rate'
        )->all();
    }
}
