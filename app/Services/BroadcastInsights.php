<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Event;
use TriggerEngage\Server\Support\EventWords;
use TriggerEngage\Server\Support\Sql;

/**
 * The rest of a broadcast's report, past the counts: which links were clicked,
 * what people did next, what it brought in, what it cost us, who responded and
 * when. Each part is its own query over one broadcast's recipients.
 */
class BroadcastInsights
{
    /** How long after a click something still counts as what they did next. */
    protected const AFTER_CLICK_HOURS = 48;

    protected const SUPPORT_HOURS = 48;

    /** Seconds from the send to the open, and what the report calls them. */
    protected const TIMING = [
        600 => 'In 10 minutes',
        3600 => 'In 1 hour',
        10800 => 'In 3 hours',
        43200 => 'In 12 hours',
        86400 => 'In a day',
        259200 => 'In 3 days',
    ];

    public function __construct(
        protected BroadcastOutcomes $outcomes,
        protected BroadcastLift $lift,
        protected BroadcastForecast $forecast,
        protected PersonTraits $traits,
    ) {}

    /** @return array<string, mixed> */
    public function for(Broadcast $broadcast): array
    {
        $totals = $this->outcomes->totals($broadcast);

        return [
            'totals' => $totals,
            'lift' => $this->lift->for($broadcast),
            'money' => $this->money($broadcast),
            'links' => $this->links($broadcast),
            'after_click' => $this->afterClick($broadcast),
            'cost' => [...$this->support($broadcast), 'unsubscribed' => $totals['unsubscribed'], 'complained' => $totals['complained'], 'bounced' => $totals['bounced']],
            'timing' => $this->timing($broadcast),
            'groups' => $this->groups($broadcast),
            'forecast' => $this->forecast->against($broadcast, $totals),
        ];
    }

    /**
     * Money that arrived from people in the days after their message, a row
     * per event and currency. The rows are not added together: money put in a
     * wallet and then spent on a session is one payment seen twice.
     *
     * @return array<int, array{event: string, words: array<string, string>, currency: string, amount: int, people: int, times: int}>
     */
    public function money(Broadcast $broadcast): array
    {
        $events = Event::query()->where('workspace_id', $broadcast->workspace_id)->where('carries_money', true)->pluck('name', 'id');
        if ($events->isEmpty()) {
            return [];
        }

        return $this->since($broadcast, 'broadcast_recipients.sent_at', ($broadcast->goal_window_days ?: 7) * 24)
            ->whereIn('event_occurrences.event_id', $events->keys())
            // The same event can come without money, like a free session.
            ->whereRaw(Sql::jsonInteger('event_occurrences.payload', 'amount_minor').' > 0')
            ->selectRaw('event_occurrences.event_id as event_id, '.Sql::jsonText('event_occurrences.payload', 'currency').' as currency')
            ->selectRaw('coalesce(sum('.Sql::jsonInteger('event_occurrences.payload', 'amount_minor').'), 0) as amount')
            ->selectRaw('count(distinct broadcast_recipients.person_id) as people, count(*) as times')
            ->groupBy('event_id', 'currency')
            ->get()
            ->map(fn ($row) => ['event' => $events[$row->event_id], 'words' => EventWords::for($events[$row->event_id]), 'currency' => $row->currency ?: 'NGN', 'amount' => (int) $row->amount, 'people' => (int) $row->people, 'times' => (int) $row->times])
            ->sortByDesc('amount')->values()->all();
    }

    /** @return array<int, array{key: string, url: string, people: int, clicks: int, automatic: int}> */
    public function links(Broadcast $broadcast): array
    {
        return DB::table('message_clicks')
            ->where('broadcast_id', $broadcast->id)
            ->groupBy('url_key')
            ->selectRaw('url_key, min(url) as url')
            ->selectRaw('count(distinct case when automatic = ? then message_id end) as people', [false])
            ->selectRaw('sum(case when automatic = ? then 1 else 0 end) as clicks', [false])
            ->selectRaw('sum(case when automatic = ? then 1 else 0 end) as automatic', [true])
            ->orderByDesc('people')->orderByDesc('clicks')->orderBy('url_key')
            ->limit(30)
            ->get()
            ->map(fn ($row) => ['key' => $row->url_key, 'url' => $row->url, 'people' => (int) $row->people, 'clicks' => (int) $row->clicks, 'automatic' => (int) $row->automatic])
            ->all();
    }

    /** @return array{people: int, hours: int, events: array<int, array{event: string, people: int, rate: float}>} */
    public function afterClick(Broadcast $broadcast): array
    {
        $clicked = $broadcast->recipients()->toBase()
            ->join('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->whereNotNull('messages.clicked_at')->count();
        if ($clicked === 0) {
            return ['people' => 0, 'hours' => self::AFTER_CLICK_HOURS, 'events' => []];
        }

        $rows = $this->since($broadcast, 'messages.clicked_at', self::AFTER_CLICK_HOURS)
            ->join('events', 'events.id', '=', 'event_occurrences.event_id')
            ->whereNotIn('events.name', (array) config('trigger-engage-server.insights.quiet_events', ['segment_entered', 'segment_left']))
            ->groupBy('events.name')
            ->selectRaw('events.name as name, count(distinct broadcast_recipients.person_id) as people')
            ->orderByDesc('people')->orderBy('events.name')
            ->limit(8)
            ->get();

        return [
            'people' => $clicked,
            'hours' => self::AFTER_CLICK_HOURS,
            'events' => $rows->map(fn ($row) => ['event' => $row->name, 'words' => EventWords::for($row->name), 'people' => (int) $row->people, 'rate' => round($row->people / $clicked * 100, 1)])->all(),
        ];
    }

    /**
     * People who contacted support in the two days after their message, beside
     * the same people in the two days before it: some would have anyway.
     *
     * @return array{support_after: int|null, support_before: int|null, support_hours: int}
     */
    protected function support(Broadcast $broadcast): array
    {
        $event = Event::query()->where('workspace_id', $broadcast->workspace_id)
            ->where('name', config('trigger-engage-server.insights.support_event', 'support_conversation_opened'))->value('id');

        $count = fn (Builder $query) => (int) $query->where('event_occurrences.event_id', $event)->distinct()->count('broadcast_recipients.person_id');

        return [
            'support_after' => $event ? $count($this->since($broadcast, 'broadcast_recipients.sent_at', self::SUPPORT_HOURS)) : null,
            'support_before' => $event ? $count($this->since($broadcast, Sql::subDays('broadcast_recipients.sent_at', (int) (self::SUPPORT_HOURS / 24)), self::SUPPORT_HOURS)) : null,
            'support_hours' => self::SUPPORT_HOURS,
        ];
    }

    /**
     * How long people took to open, the hours of the day they did, and who got
     * to it before the deadline.
     *
     * @return array<string, mixed>|null null until somebody has opened
     */
    protected function timing(Broadcast $broadcast): ?array
    {
        $opened = $this->openedColumn($broadcast);
        $took = Sql::secondsBetween('broadcast_recipients.sent_at', $opened);
        $base = fn () => $broadcast->recipients()->toBase()
            ->join('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->where('broadcast_recipients.status', 'sent');
        $opens = fn () => $base()->whereNotNull($opened);

        $total = $opens()->count();
        if ($total === 0) {
            return null;
        }

        $buckets = $opens();
        foreach (array_keys(self::TIMING) as $index => $seconds) {
            $buckets->selectRaw("sum(case when {$took} <= {$seconds} then 1 else 0 end) as within_{$index}");
        }
        $row = $buckets->first();

        $hours = $opens()->selectRaw(Sql::hour($opened).' as open_hour, count(*) as total')->groupBy('open_hour')->pluck('total', 'open_hour');
        $median = (int) $opens()->orderByRaw($took)->orderBy('broadcast_recipients.id')->offset(intdiv($total - 1, 2))->limit(1)->selectRaw("{$took} as took")->value('took');

        $deadline = null;
        if ($broadcast->deadline_at) {
            $before = $base()
                ->selectRaw("count(*) as sent, sum(case when {$opened} <= ? then 1 else 0 end) as opened, sum(case when messages.clicked_at <= ? then 1 else 0 end) as clicked, sum(case when broadcast_recipients.sent_at > ? then 1 else 0 end) as late", array_fill(0, 3, $broadcast->deadline_at))
                ->first();
            $deadline = [
                'at' => $broadcast->deadline_at->toIso8601String(),
                'passed' => $broadcast->deadline_at->isPast(),
                'opened' => (int) $before->opened,
                'clicked' => (int) $before->clicked,
                'opened_rate' => $before->sent > 0 ? round($before->opened / $before->sent * 100, 1) : null,
                // Sent after it had already passed.
                'late' => (int) $before->late,
            ];
        }

        return [
            'opens' => $total,
            'median_seconds' => max(0, $median),
            'within' => collect(array_values(self::TIMING))->map(fn (string $label, int $index) => ['label' => $label, 'people' => (int) $row->{"within_{$index}"}, 'rate' => round($row->{"within_{$index}"} / $total * 100, 1)])->all(),
            'hours' => $this->byLocalHour($broadcast, $hours->all()),
            'deadline' => $deadline,
        ];
    }

    /**
     * Results split by who people were when it went out.
     *
     * @return array<int, array{key: string, label: string, rows: array<int, array<string, mixed>>}>
     */
    protected function groups(Broadcast $broadcast): array
    {
        $groups = [];
        foreach ($this->traits->headings($broadcast->channel) as $key => $label) {
            $rows = $this->outcomes->query($broadcast)
                ->where('broadcast_recipients.status', 'sent')
                ->whereNotNull('broadcast_recipients.traits')
                ->selectRaw(Sql::jsonText('broadcast_recipients.traits', $key).' as trait')
                ->groupBy('trait')
                ->orderByDesc('sent')->orderBy('trait')
                ->limit(8)
                ->get()
                ->filter(fn ($row) => $row->trait !== null)
                ->map(fn ($row) => ['name' => $row->trait, ...$this->outcomes->numbers($row, $broadcast->tellsRealOpensApart())])
                ->values();

            if ($rows->isNotEmpty()) {
                $groups[] = ['key' => $key, 'label' => $label, 'rows' => $rows->all()];
            }
        }

        return $groups;
    }

    /**
     * @param  array<int, int|string>  $hours  opens by hour, in the timezone times are stored in
     * @return array<int, int> 24 of them, in the workspace's own timezone
     */
    protected function byLocalHour(Broadcast $broadcast, array $hours): array
    {
        $local = array_fill(0, 24, 0);
        foreach ($hours as $hour => $total) {
            $local[$broadcast->workspace->localHour((int) $hour)] += (int) $total;
        }

        return $local;
    }

    /** Events by the people it was sent to, within some hours of a moment of their own. */
    protected function since(Broadcast $broadcast, string $from, int $hours): Builder
    {
        $until = Sql::secondsBetween($from, 'event_occurrences.occurred_at').' <= '.($hours * 3600);

        return DB::table('broadcast_recipients')
            ->leftJoin('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->join('event_occurrences', 'event_occurrences.person_id', '=', 'broadcast_recipients.person_id')
            ->where('broadcast_recipients.broadcast_id', $broadcast->id)
            ->where('broadcast_recipients.status', 'sent')
            // The plain range lets the database skip a person's older history.
            ->where('event_occurrences.occurred_at', '>=', $broadcast->started_at?->copy()->subDays(3) ?? $broadcast->created_at)
            ->whereRaw("event_occurrences.occurred_at >= {$from}")
            ->whereRaw($until);
    }

    /** A person's own open where we can tell; see EmailTracking. */
    protected function openedColumn(Broadcast $broadcast): string
    {
        return $broadcast->channel === 'email' && $broadcast->tellsRealOpensApart() ? 'messages.human_opened_at' : 'messages.opened_at';
    }
}
