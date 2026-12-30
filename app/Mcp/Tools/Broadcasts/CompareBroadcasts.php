<?php

namespace TriggerEngage\Server\Mcp\Tools\Broadcasts;

use Illuminate\Validation\Rule;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Services\BroadcastLeague;

class CompareBroadcasts extends Tool
{
    protected const SORTS = ['click_rate', 'real_open_rate', 'conversion_rate', 'unsubscribe_rate', 'money', 'sent'];

    public function __construct(protected BroadcastLeague $league) {}

    public function name(): string
    {
        return 'compare_broadcasts';
    }

    public function title(): string
    {
        return 'Compare broadcasts';
    }

    public function description(): string
    {
        return 'Every sent broadcast side by side with its rates, best first, and what the good ones have in common. lessons '
            .'lists kinds of broadcast (a sender, a time of day, a weekend, how the subject is written) whose click rates '
            .'really differ from the rest on that channel, by the middle broadcast of each side; an empty list means there '
            .'are too few broadcasts yet or no real difference, so don\'t invent one. tests lists the A/B tests one version '
            .'clearly won, with both subjects. Use it before writing or timing a new broadcast.';
    }

    public function properties(): array
    {
        return [
            'channel' => ['type' => 'string', 'enum' => ['email', 'sms', 'push']],
            'segment_id' => ['type' => 'integer', 'description' => 'Only broadcasts to this segment.'],
            'sort' => ['type' => 'string', 'enum' => self::SORTS, 'description' => 'Default click_rate. money is in the currency\'s smallest unit.'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default 25.'],
        ];
    }

    public function rules(): array
    {
        return [
            'channel' => ['nullable', Rule::in(['email', 'sms', 'push'])],
            'segment_id' => ['nullable', 'integer'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function handle(array $arguments, Context $context): array
    {
        $league = $this->league->for($context->workspace, $arguments['channel'] ?? null, $arguments['segment_id'] ?? null);
        $sort = $arguments['sort'] ?? 'click_rate';

        return [
            'broadcasts' => collect($league['broadcasts'])
                ->sortByDesc(fn (array $broadcast) => $broadcast['stats'][$sort] ?? -1)
                ->take((int) ($arguments['limit'] ?? 25))
                ->map(fn (array $broadcast) => [...$broadcast, 'stats' => [...$broadcast['stats'], 'subject' => $context->redactor->text($broadcast['stats']['subject'] ?? null)]])
                ->values()->all(),
            'lessons' => $league['lessons'],
            'tests' => $league['tests'],
            'broadcasts_learned_from' => $league['compared'],
        ];
    }
}
