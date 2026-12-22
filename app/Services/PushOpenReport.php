<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Automation;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Template;
use TriggerEngage\Server\Models\Workspace;

/**
 * How pushes get opened: the numbers behind the Push opens page and the
 * get_push_opens MCP tool.
 *
 * An open is a tap the app reported, or a click on a browser notification
 * the page reported (see PushOpens), so rates are out of pushes sent: a push
 * that never reached a phone or a browser had no chance to be opened. One
 * push that reached both counts once.
 * Pushes are grouped by where they came from, a broadcast or a journey step,
 * and A/B tests are compared version by version on their open rate.
 */
class PushOpenReport
{
    public const RANGES = Analytics::RANGES;

    /** How long after the send people opened, in minutes (upper bounds). */
    public const TIMING = [
        'Within 5 minutes' => 5,
        '5 to 60 minutes' => 60,
        '1 to 6 hours' => 360,
        '6 to 24 hours' => 1440,
        '1 to 3 days' => 4320,
        'Later' => null,
    ];

    /** Opened pushes read for timing; beyond this the newest are a fair sample. */
    public const TIMING_SAMPLE = 20000;

    /** A journey step generated for an A/B split: "{split node}__v_{key}". */
    protected const SPLIT_NODE = '/^(.+)__v_([A-Za-z0-9]+)$/';

    public function __construct(protected BroadcastVariants $variants) {}

    /**
     * The first push open the workspace ever recorded: when its apps started
     * reporting taps. Pushes sent before it can't show opens.
     */
    public static function trackingSince(int $workspaceId): ?Carbon
    {
        $first = DB::table('messages')
            ->where('workspace_id', $workspaceId)
            ->where('channel', 'push')
            ->min('opened_at');

        return $first ? Carbon::parse($first) : null;
    }

    /** @return array<string, mixed> */
    public function report(Workspace $workspace, int $days): array
    {
        $days = in_array($days, self::RANGES, true) ? $days : 30;
        $now = Carbon::now();
        $from = $now->copy()->subDays($days);
        $groups = $this->groups($workspace, $from, $now);
        $timings = $this->openTimings($workspace, $from, $now);
        $trackingSince = self::trackingSince($workspace->id);

        return [
            'days' => $days,
            'tracking_since' => $trackingSince?->toIso8601String(),
            'tracking_started_in_window' => $trackingSince !== null && $trackingSince->greaterThan($from),
            'totals' => $this->totals($workspace, $from, $now, $timings),
            'series' => [
                'sent' => $this->dailySeries($workspace, 'sent_at', $days),
                'opened' => $this->dailySeries($workspace, 'opened_at', $days),
            ],
            'timing' => $this->timingBuckets($timings->pluck('minutes')),
            'ab_tests' => $this->abTests($workspace, $groups, $timings),
            'pushes' => $this->pushes($groups, $timings),
        ];
    }

    /**
     * Pushes sent in the window, counted per source: a broadcast version or a
     * journey step. One row per (broadcast, version, winner send, journey, step).
     *
     * @return Collection<int, object>
     */
    protected function groups(Workspace $workspace, CarbonInterface $from, CarbonInterface $until): Collection
    {
        return DB::table('messages')
            ->leftJoin('broadcast_recipients', 'broadcast_recipients.message_id', '=', 'messages.id')
            ->leftJoin('run_steps', 'run_steps.id', '=', 'messages.run_step_id')
            ->leftJoin('automation_runs', 'automation_runs.id', '=', 'run_steps.automation_run_id')
            ->where('messages.workspace_id', $workspace->id)
            ->where('messages.channel', 'push')
            ->whereBetween('messages.sent_at', [$from, $until])
            ->groupBy('broadcast_recipients.broadcast_id', 'broadcast_recipients.variant', 'broadcast_recipients.winner_send', 'automation_runs.automation_id', 'run_steps.node_id')
            ->select('broadcast_recipients.broadcast_id', 'broadcast_recipients.variant', 'broadcast_recipients.winner_send', 'automation_runs.automation_id', 'run_steps.node_id')
            ->selectRaw('count(*) as sent, count(messages.opened_at) as opened, max(messages.sent_at) as last_sent_at, max(messages.template_id) as template_id')
            ->get()
            ->map(function (object $row): object {
                $row->sent = (int) $row->sent;
                $row->opened = (int) $row->opened;
                $row->winner_send = (bool) $row->winner_send;
                $row->key = $this->sourceKey($row->broadcast_id, $row->automation_id, $row->node_id);

                return $row;
            });
    }

    /**
     * Where a push came from, as one key: a broadcast, a journey step (an A/B
     * split's versions share their split's key), or neither.
     */
    protected function sourceKey(mixed $broadcastId, mixed $automationId, ?string $nodeId): string
    {
        if ($broadcastId) {
            return 'broadcast:'.$broadcastId;
        }

        if ($automationId) {
            $step = preg_match(self::SPLIT_NODE, (string) $nodeId, $match) ? $match[1] : $nodeId;

            return 'journey:'.$automationId.':'.$step;
        }

        return 'other';
    }

    /**
     * Minutes from send to open for pushes sent in the window and opened,
     * with the source each belongs to.
     *
     * @return Collection<int, array{key: string, minutes: float}>
     */
    protected function openTimings(Workspace $workspace, CarbonInterface $from, CarbonInterface $until): Collection
    {
        return DB::table('messages')
            ->leftJoin('broadcast_recipients', 'broadcast_recipients.message_id', '=', 'messages.id')
            ->leftJoin('run_steps', 'run_steps.id', '=', 'messages.run_step_id')
            ->leftJoin('automation_runs', 'automation_runs.id', '=', 'run_steps.automation_run_id')
            ->where('messages.workspace_id', $workspace->id)
            ->where('messages.channel', 'push')
            ->whereBetween('messages.sent_at', [$from, $until])
            ->whereNotNull('messages.opened_at')
            ->orderByDesc('messages.id')
            ->limit(self::TIMING_SAMPLE)
            ->get(['messages.sent_at', 'messages.opened_at', 'broadcast_recipients.broadcast_id', 'automation_runs.automation_id', 'run_steps.node_id'])
            ->map(fn (object $row): array => [
                'key' => $this->sourceKey($row->broadcast_id, $row->automation_id, $row->node_id),
                'minutes' => max(0, Carbon::parse($row->sent_at)->diffInSeconds(Carbon::parse($row->opened_at), false) / 60),
            ]);
    }

    /** @return array<string, mixed> */
    protected function totals(Workspace $workspace, CarbonInterface $from, CarbonInterface $until, Collection $timings): array
    {
        $count = function (CarbonInterface $start, CarbonInterface $end) use ($workspace): array {
            $row = DB::table('messages')
                ->where('workspace_id', $workspace->id)
                ->where('channel', 'push')
                ->whereBetween('sent_at', [$start, $end])
                ->selectRaw('count(*) as sent, count(opened_at) as opened')
                ->first();

            return [(int) ($row->sent ?? 0), (int) ($row->opened ?? 0)];
        };

        $length = (int) abs($from->diffInSeconds($until));
        [$sent, $opened] = $count($from, $until);
        [$previousSent, $previousOpened] = $count($from->copy()->subSeconds($length), $from);
        $rate = $this->rate($opened, $sent);
        $previousRate = $this->rate($previousOpened, $previousSent);

        return [
            'sent' => $this->withDelta($sent, $previousSent),
            'opened' => $this->withDelta($opened, $previousOpened),
            'open_rate' => [
                'current' => $rate,
                'previous' => $previousRate,
                // In percentage points: a rate going from 4% to 6% is +2, not +50%.
                'delta' => $rate !== null && $previousRate !== null ? round($rate - $previousRate, 1) : null,
            ],
            'median_minutes_to_open' => $this->median($timings->pluck('minutes')),
            'opened_in' => $this->openedIn($workspace, $from, $until),
        ];
    }

    /**
     * Where the window's opens happened: a tap in a phone app, or a click on
     * a browser notification. Opens recorded before browsers could report
     * came from the apps, so anything not marked `browser` counts as the app.
     *
     * @return array{app: int, browser: int}
     */
    protected function openedIn(Workspace $workspace, CarbonInterface $from, CarbonInterface $until): array
    {
        $row = DB::table('messages')
            ->where('workspace_id', $workspace->id)
            ->where('channel', 'push')
            ->whereBetween('sent_at', [$from, $until])
            ->whereNotNull('opened_at')
            ->selectRaw("count(*) as opened, coalesce(sum(case when opened_via = 'browser' then 1 else 0 end), 0) as browser")
            ->first();

        $browser = (int) ($row->browser ?? 0);

        return ['app' => (int) ($row->opened ?? 0) - $browser, 'browser' => $browser];
    }

    /** @return array{current: int, previous: int, delta: int} */
    protected function withDelta(int $current, int $previous): array
    {
        return [
            'current' => $current,
            'previous' => $previous,
            'delta' => $previous > 0 ? (int) round(($current - $previous) / $previous * 100) : ($current > 0 ? 100 : 0),
        ];
    }

    /**
     * A zero-filled daily count of pushes sent, or opened, by the day it
     * happened.
     *
     * @return array<int, array{date: string, value: int}>
     */
    protected function dailySeries(Workspace $workspace, string $column, int $days): array
    {
        $since = Carbon::now()->subDays($days - 1)->startOfDay();
        $expr = $this->dayExpression($column);

        $counts = DB::table('messages')
            ->where('workspace_id', $workspace->id)
            ->where('channel', 'push')
            ->where($column, '>=', $since)
            ->selectRaw("$expr as day, count(*) as total")
            ->groupBy('day')
            ->pluck('total', 'day');

        return collect(range(0, $days - 1))
            ->map(function (int $offset) use ($days, $counts): array {
                $date = Carbon::now()->subDays($days - 1 - $offset)->format('Y-m-d');

                return ['date' => $date, 'value' => (int) ($counts[$date] ?? 0)];
            })
            ->all();
    }

    /**
     * @param  Collection<int, float>  $minutes
     * @return array<int, array{label: string, value: int, share: float}>
     */
    protected function timingBuckets(Collection $minutes): array
    {
        $total = $minutes->count();
        $floor = 0;
        $buckets = [];

        foreach (self::TIMING as $label => $ceiling) {
            $value = $minutes->filter(fn (float $m) => $m >= $floor && ($ceiling === null || $m < $ceiling))->count();
            $buckets[] = ['label' => $label, 'value' => $value, 'share' => $total > 0 ? round($value / $total * 100, 1) : 0.0];
            $floor = $ceiling ?? $floor;
        }

        return $buckets;
    }

    /**
     * One row per source of pushes in the window, most sent first.
     *
     * @param  Collection<int, object>  $groups
     * @param  Collection<int, array{key: string, minutes: float}>  $timings
     * @return array<int, array<string, mixed>>
     */
    protected function pushes(Collection $groups, Collection $timings): array
    {
        $broadcasts = Broadcast::query()->whereIn('id', $groups->pluck('broadcast_id')->filter()->unique())->with('variants', 'template')->get()->keyBy('id');
        $automations = Automation::query()->whereIn('id', $groups->pluck('automation_id')->filter()->unique())->get(['id', 'name'])->keyBy('id');
        $templates = Template::query()->whereIn('id', $groups->pluck('template_id')->filter()->unique())->get(['id', 'name', 'subject'])->keyBy('id');
        $minutesBySource = $timings->groupBy('key');

        return $groups->groupBy('key')
            ->map(function (Collection $rows, string $key) use ($broadcasts, $automations, $templates, $minutesBySource): array {
                $first = $rows->first();
                $sent = (int) $rows->sum('sent');
                $opened = (int) $rows->sum('opened');
                $versions = $rows->pluck('variant')->merge($rows->map(fn ($row) => $this->splitKey($row->node_id)))->filter()->unique();
                $row = [
                    'key' => $key,
                    'source' => str_starts_with($key, 'broadcast:') ? 'broadcast' : (str_starts_with($key, 'journey:') ? 'journey' : 'other'),
                    'name' => null,
                    'detail' => null,
                    'path' => null,
                    'ab_test' => $versions->count() >= 2,
                    'sent' => $sent,
                    'opened' => $opened,
                    'open_rate' => $this->rate($opened, $sent),
                    'median_minutes_to_open' => $this->median(($minutesBySource->get($key) ?? collect())->pluck('minutes')),
                    'last_sent_at' => Carbon::parse($rows->max('last_sent_at'))->toIso8601String(),
                ];

                if ($row['source'] === 'broadcast') {
                    $broadcast = $broadcasts->get($first->broadcast_id);
                    $row['name'] = $broadcast?->name ?? 'Deleted broadcast';
                    $row['detail'] = $broadcast ? $broadcast->messageTemplate()->subject : null;
                    $row['path'] = $broadcast ? 'broadcasts/'.$broadcast->id : null;
                } elseif ($row['source'] === 'journey') {
                    $automation = $automations->get($first->automation_id);
                    $row['name'] = $automation?->name ?? 'Deleted journey';
                    $template = $templates->get($rows->sortBy('node_id')->first()->template_id);
                    $row['detail'] = $row['ab_test'] ? 'A/B test step' : ($template?->name ?? $template?->subject);
                    $row['path'] = $automation ? 'automations/'.$automation->id : null;
                } else {
                    $row['name'] = 'Other pushes';
                    $row['detail'] = 'Not from a broadcast or a journey';
                }

                return $row;
            })
            ->sortByDesc('sent')
            ->values()
            ->all();
    }

    /**
     * Every A/B test that sent pushes in the window, compared on open rate.
     * A broadcast's test is read whole (its test group, not the winner's send
     * to everyone else), since it goes out once. A journey keeps sending, so
     * its versions are compared over the window.
     *
     * @param  Collection<int, object>  $groups
     * @param  Collection<int, array{key: string, minutes: float}>  $timings
     * @return array<int, array<string, mixed>>
     */
    protected function abTests(Workspace $workspace, Collection $groups, Collection $timings): array
    {
        $tests = [];

        $broadcastIds = $groups->whereNotNull('broadcast_id')->whereNotNull('variant')->pluck('broadcast_id')->unique();
        foreach (Broadcast::query()->whereIn('id', $broadcastIds)->where('workspace_id', $workspace->id)->with('variants', 'template')->get() as $broadcast) {
            if (! $broadcast->isAbTest()) {
                continue;
            }

            $rows = DB::table('broadcast_recipients')
                ->leftJoin('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
                ->where('broadcast_recipients.broadcast_id', $broadcast->id)
                ->where('broadcast_recipients.winner_send', false)
                ->whereNotNull('messages.sent_at')
                ->groupBy('broadcast_recipients.variant')
                ->select('broadcast_recipients.variant')
                ->selectRaw('count(*) as sent, count(messages.opened_at) as opened')
                ->get()
                ->keyBy('variant');

            $versions = $broadcast->variants->map(fn ($variant) => $this->versionNumbers(
                $variant->key,
                $broadcast->messageTemplate($variant->key)->subject,
                (int) ($rows->get($variant->key)->sent ?? 0),
                (int) ($rows->get($variant->key)->opened ?? 0),
            ))->values();

            $tests[] = [
                'key' => 'broadcast:'.$broadcast->id,
                'source' => 'broadcast',
                'name' => $broadcast->name,
                'path' => 'broadcasts/'.$broadcast->id,
                'scope' => $broadcast->ab_test_percent ? 'test_group' : 'whole_send',
                'started_at' => $broadcast->started_at?->toIso8601String(),
                ...$this->variants->compare($versions, 'opened'),
                'versions' => $versions->all(),
            ];
        }

        $journeyRows = $groups->filter(fn (object $row) => $row->automation_id && $this->splitKey($row->node_id) !== null);
        $automations = Automation::query()->whereIn('id', $journeyRows->pluck('automation_id')->unique())->get(['id', 'name'])->keyBy('id');
        $templates = Template::query()->whereIn('id', $journeyRows->pluck('template_id')->filter()->unique())->get(['id', 'name', 'subject'])->keyBy('id');

        foreach ($journeyRows->groupBy('key') as $key => $rows) {
            if ($rows->count() < 2) {
                // Only one version of this split was a push: nothing to compare.
                continue;
            }

            $versions = $rows->sortBy(fn (object $row) => $this->splitKey($row->node_id))
                ->map(function (object $row) use ($templates) {
                    $template = $templates->get($row->template_id);

                    return $this->versionNumbers($this->splitKey($row->node_id), $template?->subject ?: $template?->name, $row->sent, $row->opened);
                })
                ->values();
            $automation = $automations->get($rows->first()->automation_id);

            $tests[] = [
                'key' => $key,
                'source' => 'journey',
                'name' => $automation?->name ?? 'Deleted journey',
                'path' => $automation ? 'automations/'.$automation->id : null,
                'scope' => 'window',
                'started_at' => null,
                ...$this->variants->compare($versions, 'opened'),
                'versions' => $versions->all(),
            ];
        }

        return collect($tests)->sortByDesc(fn (array $test) => collect($test['versions'])->sum('sent'))->values()->all();
    }

    /** @return array<string, mixed> */
    protected function versionNumbers(string $key, ?string $title, int $sent, int $opened): array
    {
        return [
            'key' => $key,
            'title' => $title,
            'sent' => $sent,
            'opened' => $opened,
            'open_rate' => $this->rate($opened, $sent),
        ];
    }

    protected function splitKey(?string $nodeId): ?string
    {
        return preg_match(self::SPLIT_NODE, (string) $nodeId, $match) ? $match[2] : null;
    }

    protected function rate(int $count, int $sent): ?float
    {
        return $sent > 0 ? round($count / $sent * 100, 1) : null;
    }

    /** @param  Collection<int, float>  $values */
    protected function median(Collection $values): ?int
    {
        if ($values->isEmpty()) {
            return null;
        }

        return (int) round($values->median());
    }

    protected function dayExpression(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => "DATE($column)",
            'pgsql' => "to_char($column, 'YYYY-MM-DD')",
            default => "strftime('%Y-%m-%d', $column)",
        };
    }
}
