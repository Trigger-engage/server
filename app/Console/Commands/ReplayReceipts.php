<?php

namespace TriggerEngage\Server\Console\Commands;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\WebhookEvent;
use TriggerEngage\Server\Services\DeadAddresses;
use TriggerEngage\Server\Services\ZeptoMailEvents;

/**
 * Read the stored ZeptoMail webhooks again and put each one on the right
 * email. For receipts that were matched wrongly or not at all: they are all
 * still in `webhook_events`, so nothing has to be asked for again.
 *
 * Then take the addresses that turned out dead off the email list: the ones a
 * stored webhook says bounced for good, and the ones the provider refused as
 * not a real address when we tried to send.
 *
 * Safe to run more than once. It works in small batches, so it can run while
 * emails are going out.
 */
class ReplayReceipts extends Command
{
    protected $signature = 'engage:replay-receipts
        {--since= : Only webhooks and emails from this date on (default: all of them)}
        {--dry-run : Count what is stored and change nothing}';

    protected $description = 'Match stored ZeptoMail webhooks to their emails again, and stop emailing the addresses that are dead';

    protected const CHUNK = 200;

    /** @var array<string, array{workspace_id: int, address: string, reason: 'bounce'|'invalid', at: CarbonInterface}> */
    protected array $dead = [];

    /** @var array<int, int|null> */
    protected array $workspaces = [];

    public function handle(ZeptoMailEvents $events, DeadAddresses $addresses): int
    {
        $this->dead = $this->workspaces = [];
        $since = $this->option('since') ? Carbon::parse($this->option('since')) : null;
        $stored = fn () => WebhookEvent::query()
            ->where('provider', 'zeptomail')
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since));

        if ($this->option('dry-run')) {
            $this->preview($stored(), $events, $addresses, $since);

            return self::SUCCESS;
        }

        $stored()->exists() ? $this->replay($stored, $events, $since) : $this->info('No ZeptoMail webhooks are stored for that time.');
        $this->collectRefused($since);

        // Last, when every delivery and open is back on its email: an address
        // that bounced in October and took an email in December is not dead.
        $removed = 0;
        foreach ($this->dead as $dead) {
            $removed += rescue(fn () => $addresses->remove($dead['workspace_id'], $dead['address'], $dead['reason'], $dead['at']), 0);
        }
        $this->info($removed === 1 ? '1 person came off the email list because their address is dead.' : "{$removed} people came off the email list because their address is dead.");

        return self::SUCCESS;
    }

    protected function replay(callable $stored, ZeptoMailEvents $events, ?Carbon $since): void
    {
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
        $matched = $total = 0;
        WebhookEvent::query()->where('provider', 'zeptomail')->chunkById(self::CHUNK, function ($chunk) use ($events, $affected, $since, &$matched, &$total): void {
            foreach ($chunk as $event) {
                if ($since && $event->created_at->lt($since) && ! array_intersect_key($affected, array_flip($events->requestIds($event)))) {
                    continue;
                }

                $total++;
                $handled = $event->processed_at !== null && $event->error === null;
                $counts = rescue(fn () => $events->apply($event, block: ! $handled, remove: false), ['matched' => 0, 'unmatched' => 0]);
                $matched += $counts['matched'] > 0 ? 1 : 0;
                if (! $handled) {
                    $this->collectBounces($event, $events);
                }
                $event->update([
                    'processed_at' => now(),
                    'error' => $counts['matched'] === 0 ? 'No Trigger Engage message matched this event.' : null,
                ]);
            }
        });

        $this->info("Read {$total} webhooks again. {$matched} matched an email.");
    }

    /** @param  Builder<WebhookEvent>  $stored */
    protected function preview(Builder $stored, ZeptoMailEvents $events, DeadAddresses $addresses, ?Carbon $since): void
    {
        $total = $unmatched = $bounces = 0;
        $stored->chunkById(self::CHUNK, function ($chunk) use ($events, &$total, &$unmatched, &$bounces): void {
            foreach ($chunk as $event) {
                $total++;
                $unmatched += $event->error !== null ? 1 : 0;
                $bounces += $events->isHardBounce($event) ? 1 : 0;
                if ($event->processed_at === null || $event->error !== null) {
                    $this->collectBounces($event, $events);
                }
            }
        });
        $this->collectRefused($since);

        $people = collect($this->dead)
            ->flatMap(fn (array $dead) => $addresses->reachableAt($dead['workspace_id'], $dead['address'], $dead['at'])->modelKeys())
            ->unique()->count();

        $this->info($total === 0
            ? 'No ZeptoMail webhooks are stored for that time.'
            : "{$total} webhooks are stored, {$unmatched} of them matched no email. {$bounces} are hard bounces.");
        if ($total > 0 && $bounces === 0) {
            $this->warn('ZeptoMail has not told us about a single hard bounce. Check that hard bounces are ticked on this webhook in ZeptoMail.');
        }
        $this->info(($people === 1 ? '1 person' : "{$people} people").' would come off the email list because their address is dead. Nothing was changed.');
    }

    protected function collectBounces(WebhookEvent $event, ZeptoMailEvents $events): void
    {
        $workspaceId = $this->workspaces[$event->channel_id] ??= Channel::query()->whereKey($event->channel_id)->value('workspace_id');

        foreach ($workspaceId ? rescue(fn () => $events->deadAddresses($event), []) : [] as $dead) {
            $this->collect($workspaceId, $dead['address'], 'bounce', $dead['at']);
        }
    }

    /** Emails the provider would not take, because the address isn't one. */
    protected function collectRefused(?Carbon $since): void
    {
        Message::query()
            ->select(['id', 'workspace_id', 'to_address', 'error', 'created_at', 'updated_at'])
            ->where('channel', 'email')
            ->where('status', 'failed')
            ->when($since, fn ($query) => $query->where('created_at', '>=', $since))
            ->chunkById(self::CHUNK, function ($chunk): void {
                foreach ($chunk as $message) {
                    if (DeadAddresses::refused($message->error, $message->to_address)) {
                        $this->collect($message->workspace_id, $message->to_address, 'invalid', $message->updated_at ?? $message->created_at);
                    }
                }
            });
    }

    /** One entry an address, with the last time it was found to be dead. */
    protected function collect(int $workspaceId, string $address, string $reason, CarbonInterface $at): void
    {
        $key = $workspaceId.'|'.mb_strtolower(trim($address));

        if (! isset($this->dead[$key]) || $at->gt($this->dead[$key]['at'])) {
            $this->dead[$key] = ['workspace_id' => $workspaceId, 'address' => $address, 'reason' => $reason, 'at' => $at];
        }
    }
}
