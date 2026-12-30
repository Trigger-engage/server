<?php

namespace TriggerEngage\Server\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use TriggerEngage\Server\Models\WebhookEvent;
use TriggerEngage\Server\Services\ZeptoMailEvents;

/**
 * Read the stored ZeptoMail webhooks again and put each one on the right
 * email. For receipts that were matched wrongly or not at all: they are all
 * still in `webhook_events`, so nothing has to be asked for again.
 *
 * Safe to run more than once. It works in small batches, so it can run while
 * emails are going out.
 */
class ReplayReceipts extends Command
{
    protected $signature = 'engage:replay-receipts
        {--since= : Only webhooks received from this date on (default: all of them)}
        {--dry-run : Count what is stored and change nothing}';

    protected $description = 'Match stored ZeptoMail delivery, bounce and complaint webhooks to their emails again';

    protected const CHUNK = 200;

    public function handle(ZeptoMailEvents $events): int
    {
        $stored = fn () => WebhookEvent::query()
            ->where('provider', 'zeptomail')
            ->when($this->option('since'), fn ($query, $since) => $query->where('created_at', '>=', Carbon::parse($since)));

        $total = $stored()->count();
        if ($total === 0) {
            $this->info('No ZeptoMail webhooks are stored for that time.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $unmatched = $stored()->whereNotNull('error')->count();
            $this->info("{$total} webhooks are stored, {$unmatched} of them matched no email. Nothing was changed.");

            return self::SUCCESS;
        }

        // First let go of every email a stored webhook was tied to, then match
        // them all again in the order they arrived. In one pass, a webhook
        // could find its email still taken by one that belongs elsewhere.
        $affected = [];
        $stored()->chunkById(self::CHUNK, function ($chunk) use ($events, &$affected): void {
            $ids = $chunk->flatMap(fn (WebhookEvent $event) => $events->requestIds($event))->unique()->values()->all();
            $events->forget($ids);
            $affected += array_fill_keys($ids, true);
        });

        // Letting go of an email drops what older webhooks said about it too,
        // so those are read again as well, whatever --since says.
        $since = $this->option('since') ? Carbon::parse($this->option('since')) : null;
        $matched = $total = 0;
        WebhookEvent::query()->where('provider', 'zeptomail')->chunkById(self::CHUNK, function ($chunk) use ($events, $affected, $since, &$matched, &$total): void {
            foreach ($chunk as $event) {
                if ($since && $event->created_at->lt($since) && ! array_intersect_key($affected, array_flip($events->requestIds($event)))) {
                    continue;
                }

                $total++;
                $handled = $event->processed_at !== null && $event->error === null;
                $counts = rescue(fn () => $events->apply($event, block: ! $handled), ['matched' => 0, 'unmatched' => 0]);
                $matched += $counts['matched'] > 0 ? 1 : 0;
                $event->update([
                    'processed_at' => now(),
                    'error' => $counts['matched'] === 0 ? 'No Trigger Engage message matched this event.' : null,
                ]);
            }
        });

        $this->info("Read {$total} webhooks again. {$matched} matched an email.");

        return self::SUCCESS;
    }
}
