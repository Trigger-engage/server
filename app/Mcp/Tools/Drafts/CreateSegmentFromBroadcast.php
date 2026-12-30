<?php

namespace TriggerEngage\Server\Mcp\Tools\Drafts;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Support\Audit;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Services\BroadcastAudiences;

class CreateSegmentFromBroadcast extends Tool
{
    public function __construct(protected BroadcastAudiences $audiences) {}

    public function name(): string
    {
        return 'create_segment_from_broadcast';
    }

    public function title(): string
    {
        return 'Make an audience from a broadcast\'s results';
    }

    public function description(): string
    {
        return 'Turn one result of a sent broadcast into a segment, such as the people who clicked but didn\'t do its goal '
            .'(clicked_no_goal). It keeps itself up to date: someone who does the goal later leaves clicked_no_goal. link '
            .'narrows it to people who clicked one link, by the key get_broadcast gives in report.links. clicked_no_goal, '
            .'goal and no_goal need a broadcast with a goal. Making it messages nobody.';
    }

    public function writes(): bool
    {
        return true;
    }

    public function properties(): array
    {
        return [
            'broadcast_id' => ['type' => 'integer'],
            'result' => ['type' => 'string', 'enum' => array_keys(BroadcastAudiences::RESULTS)],
            'link' => ['type' => 'string', 'description' => 'Optional link key from report.links.'],
            'name' => ['type' => 'string', 'description' => 'Optional name for the segment.'],
        ];
    }

    public function required(): array
    {
        return ['broadcast_id', 'result'];
    }

    public function rules(): array
    {
        return [
            'broadcast_id' => ['required', 'integer'],
            'result' => ['required', Rule::in(array_keys(BroadcastAudiences::RESULTS))],
            'link' => ['nullable', 'string', 'size:40'],
            'name' => ['nullable', 'string', 'max:140'],
        ];
    }

    public function handle(array $arguments, Context $context): array
    {
        /** @var Broadcast $broadcast */
        $broadcast = $this->findOwned(Broadcast::class, $arguments['broadcast_id'], $context, 'broadcast');

        try {
            $segment = $this->audiences->save($broadcast, $arguments['result'], $arguments['link'] ?? null, $arguments['name'] ?? null);
        } catch (ValidationException $exception) {
            throw new ToolError(collect($exception->errors())->flatten()->first());
        }
        $people = $segment->people()->count();

        Audit::record($context, 'segment.created', $segment, "Created segment \"{$segment->name}\" with {$people} people from broadcast \"{$broadcast->name}\".", ['rules' => $segment->rules]);

        return [
            'segment' => $segment->only('id', 'public_id', 'name', 'type'),
            'people' => $people,
            'url' => $context->url('segments.show', $segment),
        ];
    }
}
