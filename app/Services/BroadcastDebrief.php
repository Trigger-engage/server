<?php

namespace TriggerEngage\Server\Services;

use TriggerEngage\Server\Events\BroadcastDebriefed;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;

/**
 * Two days after a broadcast finishes, says what it did and what to do next,
 * in a few plain sentences. Kept on the report, and handed to the host to post
 * where the team reads.
 */
class BroadcastDebrief
{
    public const AFTER_HOURS = 48;

    /** Older than this is history, and news of it would only confuse. */
    protected const WITHIN_DAYS = 14;

    protected const PER_TICK = 3;

    public function __construct(
        protected BroadcastInsights $insights,
        protected BroadcastVariants $variants,
        protected BroadcastStats $stats,
    ) {}

    /** Write the debriefs that are due. Called from engage:tick. */
    public function writeDue(): int
    {
        $due = Broadcast::query()
            ->where('status', 'completed')
            ->whereNull('debriefed_at')
            ->where('completed_at', '<=', now()->subHours(self::AFTER_HOURS))
            ->where('completed_at', '>=', now()->subDays(self::WITHIN_DAYS))
            // Still waiting to go to most of its people: too soon to say.
            ->whereDoesntHave('recipients', fn ($query) => $query->where('status', BroadcastRecipient::STATUS_HELD))
            ->whereHas('recipients', fn ($query) => $query->where('status', 'sent'))
            ->with('goalEvent', 'variants', 'template')
            ->orderBy('id')
            ->limit(self::PER_TICK)
            ->get();

        return $due->filter(function (Broadcast $broadcast): bool {
            // Claimed first, so two ticks can't both post it.
            $claimed = Broadcast::query()->whereKey($broadcast->id)->whereNull('debriefed_at')->toBase()->update(['debriefed_at' => now()]);
            if (! $claimed) {
                return false;
            }

            $debrief = $this->write($broadcast);
            $this->stats->refresh($broadcast);
            Broadcast::withoutTimestamps(fn () => $broadcast->forceFill(['debrief' => $debrief])->save());
            rescue(fn () => BroadcastDebriefed::dispatch($broadcast, $debrief));

            return true;
        })->count();
    }

    /** @return array{headline: string, lines: array<int, string>, next: array<int, string>} */
    public function write(Broadcast $broadcast): array
    {
        $report = $this->insights->for($broadcast);
        $totals = $report['totals'];
        $clicks = $broadcast->channel === 'push' ? 'tapped it' : 'clicked';
        $lines = $next = [];

        $headline = $this->people($totals['sent']).' got it and '.($totals['clicked'] === 0 ? 'nobody' : number_format($totals['clicked']))." {$clicks}"
            .($totals['clicked'] > 0 ? " ({$this->rate($totals['click_rate'])})." : '.');

        if ($broadcast->channel === 'email' && $totals['real_opened'] !== null) {
            $lines[] = $this->people($totals['real_opened'])." opened it themselves ({$this->rate($totals['real_open_rate'])}). Mail apps opened it for ".number_format(max(0, $totals['opened'] - $totals['real_opened'])).' more.';
        }

        if ($broadcast->hasGoal()) {
            $goal = $this->variants->goal($broadcast);
            $open = $goal['closes_at'] && now()->lt($goal['closes_at']);
            $lines[] = ($goal['converted'] === 0 ? 'Nobody has done ' : $this->people($goal['converted']).' did ')."{$this->event($goal['event'])} within {$goal['window_days']} days of getting it"
                .($goal['converted'] > 0 ? " ({$this->rate($goal['conversion_rate'])})" : '').'.'
                .($open ? ' Still counting until '.now()->parse($goal['closes_at'])->format('j M').'.' : '');

            $unfinished = $this->clickedWithoutGoal($broadcast);
            if ($unfinished > 0) {
                $next[] = $this->people($unfinished)." clicked but didn't do {$this->event($goal['event'])}. Open the report and make them an audience.";
            }
        }

        $lift = $report['lift']['goal'] ?? null;
        if ($lift && $lift['verdict'] !== 'too_early') {
            $lines[] = match ($lift['verdict']) {
                'better' => "About {$this->people($lift['extra'])} did it because of this message. The people who didn't get it did it less.",
                'worse' => "People who didn't get it did it more ({$lift['holdout_rate']}% against {$lift['sent_rate']}%). This message may have put people off.",
                default => "People who didn't get it did it about as much, so we can't say the message made a difference.",
            };
            if ($lift['verdict'] === 'worse') {
                $next[] = "Don't send this one again before finding out why.";
            }
        }

        foreach (array_slice($report['money'], 0, 3) as $money) {
            $lines[] = self::money($money['amount'], $money['currency'])." came in as {$this->event($money['event'])} from {$this->people($money['people'])} who got it.";
        }

        $results = $this->variants->results($broadcast);
        if ($results) {
            $leading = collect($results['variants'])->firstWhere('key', $results['leading']);
            if ($results['verdict'] === 'clear' && $leading) {
                $lines[] = "Version {$leading['key']} won".($leading['subject'] ? ": \"{$leading['subject']}\"." : '.');
            } else {
                $lines[] = 'The A/B test had no clear winner.';
                $next[] = 'Test on more people next time, or test two versions that are more different.';
            }
        }

        $cost = array_filter([
            $totals['unsubscribed'] > 0 ? number_format($totals['unsubscribed']).' unsubscribed' : null,
            $totals['complained'] > 0 ? number_format($totals['complained']).' marked it as spam' : null,
            $totals['bounced'] > 0 ? number_format($totals['bounced']).' bounced' : null,
            $totals['replied'] > 0 ? number_format($totals['replied']).' replied' : null,
        ]);
        if ($cost !== []) {
            $lines[] = ucfirst(implode(', ', $cost)).'.';
        }

        if (($report['cost']['support_after'] ?? 0) > max(4, 2 * $report['cost']['support_before'])) {
            $lines[] = "{$this->people($report['cost']['support_after'])} wrote to support in the 2 days after it. In the 2 days before, {$report['cost']['support_before']} of them did.";
            $next[] = 'Read what they asked support. The message may have confused them.';
        }

        foreach ($report['forecast'] as $check) {
            if ($check['key'] === 'clicked' && $check['verdict'] !== 'as_expected') {
                $lines[] = 'We expected '.number_format($check['low']).' to '.number_format($check['high']).' clicks, so this did '.($check['verdict'] === 'above' ? 'better' : 'worse').' than usual.';
            }
        }

        if (($totals['bounce_rate'] ?? 0) >= 2) {
            $next[] = "{$this->rate($totals['bounce_rate'])} bounced, which is too many. Leave out addresses that have never opened anything before the next send.";
        }

        return ['headline' => $headline, 'lines' => $lines, 'next' => $next];
    }

    protected function clickedWithoutGoal(Broadcast $broadcast): int
    {
        return app(BroadcastAudiences::class)->people($broadcast, BroadcastAudiences::CLICKED_NO_GOAL)->count();
    }

    protected function people(int $count): string
    {
        return $count === 1 ? '1 person' : number_format($count).' people';
    }

    /** An event's name as words: `appointment_booked` is "appointment booked". */
    protected function event(string $name): string
    {
        return '"'.trim(str_replace(['_', '-', '.'], ' ', $name)).'"';
    }

    protected function rate(int|float|null $rate): string
    {
        return ($rate ?? 0).'%';
    }

    /** An amount in the currency's smallest unit, as people write it. */
    public static function money(int $minor, string $currency): string
    {
        $symbol = ['NGN' => '₦', 'USD' => '$', 'GBP' => '£', 'EUR' => '€', 'GHS' => 'GH₵', 'KES' => 'KSh '][strtoupper($currency)] ?? strtoupper($currency).' ';

        return $symbol.number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);
    }
}
