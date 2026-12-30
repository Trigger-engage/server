<?php

namespace TriggerEngage\Server\Mcp\Tools\Broadcasts;

use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Services\AudienceFatigue;
use TriggerEngage\Server\Services\BroadcastForecast;

class ForecastBroadcast extends Tool
{
    public function __construct(protected BroadcastForecast $forecast) {}

    public function name(): string
    {
        return 'forecast_broadcast';
    }

    public function title(): string
    {
        return 'Forecast a broadcast';
    }

    public function description(): string
    {
        return 'What a draft broadcast will probably do if it is sent now: how many people it reaches, the likely range of '
            .'opens, clicks and unsubscribes (based_on says whether from past broadcasts to the same segment, the same '
            .'channel, or recent messages), minutes until the last one is out, and whether it would miss its deadline. '
            .'fatigue says how many of these people had '.AudienceFatigue::A_WEEK.' or more messages this week (crowded) or ignored their last few '
            .'(ignoring). ab_test says whether the test is big enough: needed_lift is how much better, in percent, one '
            .'version must do before the test could show it, and needed_per_version how many people each version needs.';
    }

    public function properties(): array
    {
        return ['broadcast_id' => ['type' => 'integer']];
    }

    public function required(): array
    {
        return ['broadcast_id'];
    }

    public function rules(): array
    {
        return ['broadcast_id' => ['required', 'integer']];
    }

    public function handle(array $arguments, Context $context): array
    {
        /** @var Broadcast $broadcast */
        $broadcast = $this->findOwned(Broadcast::class, $arguments['broadcast_id'], $context, 'broadcast');
        if (! $broadcast->isEditable()) {
            throw new ToolError("Broadcast {$broadcast->id} has already been sent. get_broadcast shows what it did, and how that compares with its forecast.");
        }
        if (! $broadcast->segment) {
            throw new ToolError('This broadcast has lost its segment. Fix it in the dashboard.');
        }

        return [
            'broadcast' => $broadcast->only('id', 'name', 'channel'),
            'forecast' => $this->forecast->for($broadcast),
            'url' => $context->url('broadcasts.edit', $broadcast),
        ];
    }
}
