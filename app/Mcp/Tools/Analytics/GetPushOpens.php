<?php

namespace TriggerEngage\Server\Mcp\Tools\Analytics;

use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\Tool;
use TriggerEngage\Server\Services\PushOpenReport;

class GetPushOpens extends Tool
{
    public function __construct(protected PushOpenReport $report) {}

    public function name(): string
    {
        return 'get_push_opens';
    }

    public function title(): string
    {
        return 'Push open report';
    }

    public function description(): string
    {
        return 'How pushes sent in the last 7, 14, 30 or 90 days were opened: pushes sent, opened and the open rate '
            .'against the preceding window (rate delta in percentage points), the median minutes from send to open, '
            .'how soon opens came, every push source (a broadcast or a journey step) with its own numbers, and every '
            .'A/B test compared version by version on open rate with a leader, a verdict (clear, not_clear, too_early) '
            .'and a confidence. An open is a tap the app reported or a click on a browser notification the web page '
            .'reported, counted once per push even when it reached a phone and a browser (opened_in splits the opens '
            .'between app and browser); tracking_since is the first '
            .'open ever recorded, and pushes sent before it cannot show opens. Rates are out of pushes sent. A '
            .'broadcast test is read over its whole send (its test group only, when it has one); a journey test over '
            .'the window. On request, the daily series of pushes sent and opened (by the day of the tap, server dates).';
    }

    public function properties(): array
    {
        return [
            'days' => ['type' => 'integer', 'enum' => PushOpenReport::RANGES, 'description' => 'Window length (default 30).'],
            'include_series' => ['type' => 'boolean', 'description' => 'Include the daily series (default false).'],
        ];
    }

    public function rules(): array
    {
        return [
            'days' => ['nullable', 'integer', 'in:'.implode(',', PushOpenReport::RANGES)],
            'include_series' => ['nullable', 'boolean'],
        ];
    }

    public function handle(array $arguments, Context $context): array
    {
        $report = $this->report->report($context->workspace, (int) ($arguments['days'] ?? 30));

        if (! ($arguments['include_series'] ?? false)) {
            unset($report['series']);
        }

        return [...$report, 'url' => $context->url('analytics.push-opens', ['days' => $report['days']])];
    }
}
