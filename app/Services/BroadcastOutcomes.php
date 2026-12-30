<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Support\FailureReason;
use TriggerEngage\Server\Support\Sql;

/**
 * What happened to the people a broadcast went to, counted once and in one
 * place: the report, the A/B results, the groups, the league table and the
 * MCP tools all add up the same columns.
 */
class BroadcastOutcomes
{
    /** The counts numbers() turns into a rate out of messages sent. */
    protected const RATES = [
        'delivered' => 'delivery_rate',
        'opened' => 'open_rate',
        'real_opened' => 'real_open_rate',
        'clicked' => 'click_rate',
        'unsubscribed' => 'unsubscribe_rate',
        'complained' => 'complaint_rate',
        'bounced' => 'bounce_rate',
        'replied' => 'reply_rate',
        'converted' => 'conversion_rate',
    ];

    /** Every outcome as one row; group it by a column to split it. */
    public function query(Broadcast $broadcast): Builder
    {
        $query = $this->base($broadcast->hasInsightColumns())->where('broadcast_recipients.broadcast_id', $broadcast->id);

        if ($broadcast->hasGoal() && $broadcast->started_at) {
            // Each person's window opens when their own message went out. A
            // broadcast to thousands takes hours, and one that is paused or
            // waits for a winner takes days: counted from the moment it
            // started, someone who booked before their email arrived would
            // count as booking because of it.
            $converted = $this->didGoal($broadcast);
            $query->selectRaw(
                "sum(case when broadcast_recipients.status = 'sent' and exists ({$converted->toSql()}) then 1 else 0 end) as converted",
                $converted->getBindings()
            );
        } else {
            $query->selectRaw('0 as converted');
        }

        return $query;
    }

    /**
     * The counts without a goal. $migrated is false on a host that has this
     * code but not its columns yet: what they hold counts as none.
     */
    public function base(bool $migrated = true): Builder
    {
        $count = fn (string $column) => $migrated ? "count(messages.{$column})" : '0';
        $realOpen = $migrated ? 'messages.human_opened_at' : 'null';

        return DB::table('broadcast_recipients')
            ->leftJoin('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->selectRaw('count(*) as recipients')
            ->selectRaw("sum(case when broadcast_recipients.status = 'sent' then 1 else 0 end) as sent")
            ->selectRaw("sum(case when broadcast_recipients.status = 'skipped' then 1 else 0 end) as skipped")
            ->selectRaw("sum(case when broadcast_recipients.status = 'failed' then 1 else 0 end) as failed")
            ->selectRaw('count(messages.delivered_at) as delivered')
            ->selectRaw('count(messages.opened_at) as opened')
            // A push open is a tap, so it is always a person's.
            ->selectRaw("count(case when messages.channel = 'email' then {$realOpen} else messages.opened_at end) as real_opened")
            ->selectRaw('count(messages.clicked_at) as clicked')
            ->selectRaw('count(messages.unsubscribed_at) as unsubscribed')
            ->selectRaw($count('complained_at').' as complained')
            ->selectRaw('count(messages.bounced_at) as bounced')
            ->selectRaw($count('replied_at').' as replied');
    }

    /** The recipient's goal event inside their own window, for an `exists`. */
    public function didGoal(Broadcast $broadcast): Builder
    {
        $until = Sql::addDays('broadcast_recipients.sent_at', $broadcast->goal_window_days ?: 7);

        return DB::table('event_occurrences')
            ->selectRaw('1')
            ->whereColumn('event_occurrences.person_id', 'broadcast_recipients.person_id')
            ->where('event_occurrences.event_id', $broadcast->goal_event_id)
            ->whereColumn('event_occurrences.occurred_at', '>=', 'broadcast_recipients.sent_at')
            ->whereRaw("event_occurrences.occurred_at <= {$until}");
    }

    /** @return array<string, int|float|null> */
    public function totals(Broadcast $broadcast): array
    {
        return $this->numbers(
            $this->query($broadcast)->where('broadcast_recipients.status', '!=', BroadcastRecipient::STATUS_HOLDOUT)->first(),
            $broadcast->tellsRealOpensApart()
        );
    }

    /**
     * @param  bool  $realOpensKnown  false for a send from before a person's opens were told apart from a mail app's
     * @return array<string, int|float|null>
     */
    public function numbers(?object $row, bool $realOpensKnown = true): array
    {
        $count = fn (string $key) => (int) ($row->{$key} ?? 0);
        $sent = $count('sent');
        $numbers = [
            'recipients' => $count('recipients'),
            'sent' => $sent,
            'skipped' => $count('skipped'),
            'failed' => $count('failed'),
        ];

        foreach (array_keys(self::RATES) as $key) {
            $numbers[$key] = $count($key);
        }

        if (! $realOpensKnown) {
            $numbers['real_opened'] = null;
        }

        foreach (self::RATES as $key => $rate) {
            $numbers[$rate] = $sent > 0 && $numbers[$key] !== null ? self::percent($numbers[$key], $sent) : null;
        }

        return $numbers;
    }

    /**
     * Complaints are judged in hundredths of a percent, so a rate that would
     * round to nothing keeps a second decimal.
     */
    public static function percent(int $count, int $of): float
    {
        $rate = $count / $of * 100;

        return round($rate, $rate > 0 && $rate < 1 ? 2 : 1);
    }

    /**
     * Why people were skipped or failed, one row per reason.
     *
     * @return Collection<int, array{status: string, error: string|null, plain: string|null, removed: int, total: int}>
     */
    public function reasons(Broadcast $broadcast): Collection
    {
        return FailureReason::group(
            $broadcast->recipients()->toBase()
                ->leftJoin('suppressions', fn (JoinClause $join) => $join
                    ->on('suppressions.person_id', 'broadcast_recipients.person_id')
                    ->where('suppressions.workspace_id', $broadcast->workspace_id)
                    ->where('suppressions.channel', 'email')
                    ->where('suppressions.reason', 'invalid')
                    ->where('broadcast_recipients.status', 'failed'))
                ->whereIn('broadcast_recipients.status', ['skipped', 'failed'])
                ->selectRaw('broadcast_recipients.status, broadcast_recipients.error, count(*) as total, count(suppressions.person_id) as removed')
                ->groupBy('broadcast_recipients.status', 'broadcast_recipients.error')
                ->cursor()
        );
    }
}
