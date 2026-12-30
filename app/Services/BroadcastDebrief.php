<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Facades\Cache;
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
            ->limit(50)
            ->get()
            ->reject(fn (Broadcast $broadcast) => Cache::has($this->failedKey($broadcast)))
            ->take(self::PER_TICK);

        return $due->filter(function (Broadcast $broadcast): bool {
            // Claimed first, so two ticks can't both post it.
            $claimed = Broadcast::query()->whereKey($broadcast->id)->whereNull('debriefed_at')->toBase()->update(['debriefed_at' => now()]);
            if (! $claimed) {
                return false;
            }

            try {
                $debrief = $this->write($broadcast);
                $this->stats->refresh($broadcast);
                Broadcast::withoutTimestamps(fn () => $broadcast->forceFill(['debrief' => $debrief])->save());
            } catch (\Throwable $exception) {
                // Let go of it and look again in an hour, not every minute.
                report($exception);
                Cache::put($this->failedKey($broadcast), true, now()->addHour());
                Broadcast::query()->whereKey($broadcast->id)->toBase()->update(['debriefed_at' => null]);

                return false;
            }

            // Sent before this version was installed: its report gets a debrief,
            // but nobody needs a pile of old news the day they upgrade.
            if ($broadcast->forecast !== null) {
                rescue(fn () => BroadcastDebriefed::dispatch($broadcast, $debrief));
            }

            return true;
        })->count();
    }

    protected function failedKey(Broadcast $broadcast): string
    {
        return "trigger-engage:debrief-failed:{$broadcast->id}";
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
            $automatic = max(0, $totals['opened'] - $totals['real_opened']);
            $lines[] = $this->people($totals['real_opened'])." opened it ({$this->rate($totals['real_open_rate'])})."
                .($automatic > 0 ? ' For another '.number_format($automatic).", the mail app opened it by itself, so we can't tell if the person saw it." : '');
        }

        if ($broadcast->hasGoal()) {
            $goal = $this->variants->goal($broadcast);
            $open = $goal['closes_at'] && now()->lt($goal['closes_at']);
            $within = $goal['window_days'] === 1 ? 'a day' : "{$goal['window_days']} days";
            $lines[] = ($goal['converted'] === 0
                ? ($open ? "Nobody has {$goal['words']['done']} yet." : "Nobody {$goal['words']['did']} within {$within} of getting it.")
                : "{$this->people($goal['converted'])} {$goal['words']['did']} within {$within} of getting it ({$this->rate($goal['conversion_rate'])}).")
                .($open ? ' Still counting until '.now()->parse($goal['closes_at'])->format('j M').'.' : '');

            $unfinished = $this->clickedWithoutGoal($broadcast);
            if ($unfinished > 0) {
                $next[] = $this->people($unfinished).' clicked but '.($unfinished === 1 ? "hasn't" : "haven't")." {$goal['words']['done']}. Open the report and save ".($unfinished === 1 ? 'the person' : 'them').' as a segment, so you can message them again.';
            }
        }

        $lift = $report['lift']['goal'] ?? null;
        if ($lift && $lift['verdict'] !== 'too_early') {
            $lines[] = match ($lift['verdict']) {
                'better' => "About {$this->people($lift['extra'])} {$goal['words']['did']} because of this message.",
                'worse' => "People who didn't get it {$goal['words']['did']} more often ({$lift['holdout_rate']}% of them, against {$lift['sent_rate']}% of the people who got it). This message may have discouraged people.",
                default => "{$lift['holdout_rate']}% of the people we left out also {$goal['words']['did']}. The difference could just be luck, so we can't say people {$goal['words']['did']} because of the message.",
            };
            if ($lift['verdict'] === 'worse') {
                $next[] = 'Find out what went wrong before you send this one again.';
            }
        }

        $money = array_slice($report['money'], 0, 3);
        foreach ($money as $index => $row) {
            $lines[] = self::money($row['amount'], $row['currency'])." came from {$this->people($row['people'])} who {$row['words']['did']}."
                // Unless people were left out to compare with, nobody knows how many.
                .($index === count($money) - 1 ? ' Some of them would have paid without this message.' : '');
        }

        $results = $this->variants->results($broadcast);
        if ($results) {
            $leading = collect($results['variants'])->firstWhere('key', $results['leading']);
            if ($results['verdict'] === 'clear' && $leading) {
                $lines[] = "Version {$leading['key']} won".($leading['subject'] ? ": \"{$leading['subject']}\"." : '.');
            } else {
                $lines[] = 'The A/B test had no clear winner.';
                $next[] = 'Next time, test with more people, or make the two versions very different from each other.';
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
            $lines[] = "{$this->people($report['cost']['support_after'])} wrote to support in the 2 days after it. In the 2 days before, it was {$this->people($report['cost']['support_before'])}.";
            $next[] = 'Read what people wrote to support. The message may have confused them.';
        }

        foreach ($report['forecast'] as $check) {
            if ($check['key'] === 'clicked' && $check['verdict'] !== 'as_expected') {
                $lines[] = 'We expected '.number_format($check['low']).' to '.number_format($check['high']).' clicks and got '.number_format($totals['clicked']).', so this did '.($check['verdict'] === 'above' ? 'better' : 'worse').' than usual.';
            }
        }

        if (($totals['bounce_rate'] ?? 0) >= 2) {
            $next[] = "{$this->rate($totals['bounce_rate'])} of the emails bounced, which is too many. Before you send another one, remove the addresses that have never opened any of our emails.";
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
