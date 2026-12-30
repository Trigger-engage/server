<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Events\BroadcastNeedsAttention;
use TriggerEngage\Server\Models\Broadcast;

/**
 * Stops a broadcast that is going wrong while there are still people to spare:
 * a list full of dead addresses, a message people report as spam, or links
 * nobody can click. It pauses, says why and tells the host. When a person
 * unpauses it, it carries on and doesn't stop itself again.
 */
class BroadcastBrakes
{
    public const BOUNCES = 'bounces';

    public const COMPLAINTS = 'complaints';

    public const NO_CLICKS = 'no_clicks';

    /** The people who got it are doing the goal less than the ones left out. */
    public const HURTING = 'worse_than_nothing';

    protected const LIMITS = [
        'bounce_percent' => 2.0,
        // Gmail starts refusing senders at 0.3%.
        'complaint_percent' => 0.25,
        'min_sent' => 100,
    ];

    /**
     * Clicks expected in the end, going by the worst of our recent broadcasts.
     * About a third of them come in the first hour, so with ten expected, none
     * by then is rarely chance.
     */
    protected const EXPECTED_CLICKS = 10;

    /** Broadcasts to go by before no clicks at all says anything. */
    protected const MIN_HISTORY = 3;

    public function __construct(protected BroadcastSender $sender) {}

    /** Check everything still going out. Called from engage:tick. */
    public function check(): int
    {
        $braked = 0;

        Broadcast::query()
            ->where(fn ($query) => $query
                ->where('status', 'sending')
                ->orWhere(fn ($query) => $query->where('status', 'completed')->whereNull('ab_winner')->whereNotNull('ab_test_percent')->where('started_at', '>=', now()->subDays(14))))
            ->where('brakes_off', false)
            ->with('template')
            ->get()
            ->filter(fn (Broadcast $broadcast) => $broadcast->canBePaused())
            ->each(function (Broadcast $broadcast) use (&$braked): void {
                try {
                    $reason = $this->reason($broadcast);
                    $braked += $reason !== null && $this->stop($broadcast, $reason) ? 1 : 0;
                } catch (\Throwable $exception) {
                    report($exception); // And the others are still checked.
                }
            });

        return $braked;
    }

    public function stop(Broadcast $broadcast, string $reason): bool
    {
        try {
            $this->sender->pause($broadcast);
        } catch (ValidationException) {
            return false; // It finished, or a person paused it, just now.
        }

        $broadcast->refresh()->update(['brake_reason' => $reason, 'braked_at' => now()]);
        BroadcastNeedsAttention::dispatch($broadcast, $reason);

        return true;
    }

    protected function reason(Broadcast $broadcast): ?string
    {
        $limits = [...self::LIMITS, ...array_filter((array) config('trigger-engage-server.insights.brakes', []), 'is_numeric')];

        $row = DB::table('broadcast_recipients')
            ->join('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->where('broadcast_recipients.broadcast_id', $broadcast->id)
            ->where('broadcast_recipients.status', 'sent')
            ->selectRaw('count(*) as sent, count(messages.bounced_at) as bounced, count(messages.complained_at) as complained, count(messages.clicked_at) as clicked')
            // Give people an hour before an unclicked message counts as one.
            ->selectRaw('coalesce(sum(case when broadcast_recipients.sent_at <= ? then 1 else 0 end), 0) as settled', [now()->subHour()])
            ->first();

        $sent = (int) ($row->sent ?? 0);
        if ($sent < $limits['min_sent']) {
            return null;
        }

        // A handful as well as a rate: one bounce in fifty is bad luck.
        return match (true) {
            $row->bounced >= 5 && $row->bounced / $sent * 100 >= $limits['bounce_percent'] => self::BOUNCES,
            $row->complained >= 3 && $row->complained / $sent * 100 >= $limits['complaint_percent'] => self::COMPLAINTS,
            (int) $row->clicked === 0 && $this->expectedClicks($broadcast, (int) $row->settled) >= self::EXPECTED_CLICKS => self::NO_CLICKS,
            default => null,
        };
    }

    /**
     * Clicks this many people would make even if this were our worst recent
     * broadcast. Zero when we can't say: nothing to click, clicks not tracked,
     * or too few broadcasts to go by. Journeys don't count, since a reminder
     * gets far more clicks than a newsletter, and neither do broadcasts from
     * before a scanner's clicks were left out. Those have no forecast.
     */
    protected function expectedClicks(Broadcast $broadcast, int $settled): float
    {
        if ($settled === 0 || $broadcast->channel !== 'email' || ! config('trigger-engage-server.tracking.clicks', true)
            || ! preg_match('/href\s*=\s*["\']\s*(https?:|\{\{)/i', (string) $broadcast->messageTemplate()->body)) {
            return 0;
        }

        $rates = Broadcast::query()
            ->where('workspace_id', $broadcast->workspace_id)
            ->where('channel', 'email')
            ->where('status', 'completed')
            ->whereNotNull('forecast')
            ->whereNotNull('stats')
            ->latest('started_at')
            ->limit(10)
            ->get(['id', 'stats'])
            ->filter(fn (Broadcast $sent) => ($sent->stats['sent'] ?? 0) >= 100)
            ->map(fn (Broadcast $sent) => (float) ($sent->stats['click_rate'] ?? 0));

        return $rates->count() >= self::MIN_HISTORY ? $settled * $rates->min() / 100 : 0;
    }
}
