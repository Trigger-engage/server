<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\BroadcastVariant;
use TriggerEngage\Server\Support\Sql;

/**
 * A broadcast that steers itself. The test group gets every version equally;
 * after that the rest go out in waves, each twice the size of the last, with
 * more and more people getting the version that is doing better. Once one has
 * clearly won, everyone left gets it.
 *
 * A version's share of a wave is the chance that it is the best one given what
 * has happened so far (Thompson sampling), so an early lead that could be luck
 * moves few people and a real one moves most of them.
 */
class BroadcastSteering
{
    /** Every version keeps this share, so a slow starter can still catch up. */
    protected const MIN_SHARE = 0.1;

    protected const DRAWS = 2000;

    /**
     * Surer than a single test asks for. This looks again before every wave,
     * and with enough looks a lucky streak passes 95% by itself.
     */
    protected const SURE = 99;

    protected const WRITE_CHUNK = 1000;

    public function __construct(
        protected BroadcastSender $sender,
        protected BroadcastVariants $variants,
        protected BroadcastLift $lift,
        protected BroadcastBrakes $brakes,
    ) {}

    /** Send the next wave of every broadcast that is due one. Called from engage:tick. */
    public function steer(): int
    {
        $waves = 0;

        Broadcast::query()
            ->whereNotNull('steer_every_hours')
            ->whereNotNull('ab_test_percent')
            ->whereNull('ab_winner')
            ->where('status', 'completed')
            ->with('variants', 'goalEvent')
            ->whereHas('recipients', fn ($query) => $query->where('status', BroadcastRecipient::STATUS_HELD))
            ->get()
            ->filter(fn (Broadcast $broadcast) => $broadcast->waveDueAt()?->lte(now()))
            ->each(function (Broadcast $broadcast) use (&$waves): void {
                try {
                    $waves += $this->next($broadcast) ? 1 : 0;
                } catch (ValidationException) {
                    // Paused or sent by a person since the list was read, or
                    // email is on hold: the next run looks again.
                } catch (\Throwable $exception) {
                    report($exception); // And the others still get theirs.
                }
            });

        return $waves;
    }

    protected function next(Broadcast $broadcast): bool
    {
        // The people left out are doing better than the ones who got it.
        // Sending it to more people would make that worse.
        if (! $broadcast->brakes_off && ($this->lift->for($broadcast)['goal']['verdict'] ?? null) === 'worse') {
            $this->brakes->stop($broadcast, BroadcastBrakes::HURTING);

            return false;
        }

        $results = $this->results($broadcast);
        $metric = $broadcast->abMetric();
        $verdict = $this->variants->compare($results, $metric);

        if ($verdict['verdict'] === 'clear' && $verdict['confidence'] >= self::SURE) {
            $this->sender->sendWinner($broadcast, $verdict['leading']);

            return true;
        }

        $this->release($broadcast, $this->shares($broadcast, $results, $metric));

        return true;
    }

    /**
     * How each version has done, giving everyone the same time to act. Someone
     * in the latest wave has had hours where the first had days, and the
     * version doing better has more people in the latest wave.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function results(Broadcast $broadcast): Collection
    {
        $hours = max(1, (int) $broadcast->steer_every_hours);
        $within = fn (string $column) => "sum(case when {$column} is not null and ".Sql::secondsBetween('broadcast_recipients.sent_at', $column).' <= '.($hours * 3600).' then 1 else 0 end)';
        $opened = $broadcast->channel === 'email' && $broadcast->tellsRealOpensApart() ? 'messages.human_opened_at' : 'messages.opened_at';

        $query = DB::table('broadcast_recipients')
            ->leftJoin('messages', 'messages.id', '=', 'broadcast_recipients.message_id')
            ->where('broadcast_recipients.broadcast_id', $broadcast->id)
            ->where('broadcast_recipients.status', 'sent')
            ->where('broadcast_recipients.winner_send', false)
            ->groupBy('broadcast_recipients.variant')
            ->selectRaw('broadcast_recipients.variant as variant, count(*) as sent')
            ->selectRaw($within($opened).' as opened')
            ->selectRaw($within('messages.clicked_at').' as clicked');

        if ($broadcast->hasGoal()) {
            $goal = DB::table('event_occurrences')->selectRaw('1')
                ->whereColumn('event_occurrences.person_id', 'broadcast_recipients.person_id')
                ->where('event_occurrences.event_id', $broadcast->goal_event_id)
                ->whereColumn('event_occurrences.occurred_at', '>=', 'broadcast_recipients.sent_at')
                ->whereRaw(Sql::secondsBetween('broadcast_recipients.sent_at', 'event_occurrences.occurred_at').' <= '.($hours * 3600));
            $query->selectRaw("sum(case when exists ({$goal->toSql()}) then 1 else 0 end) as converted", $goal->getBindings());
        } else {
            $query->selectRaw('0 as converted');
        }

        $rows = $query->get()->keyBy('variant');

        return $broadcast->variants->map(function (BroadcastVariant $variant) use ($rows): array {
            $row = $rows->get($variant->key);
            $sent = (int) ($row->sent ?? 0);
            $numbers = ['key' => $variant->key, 'sent' => $sent];
            foreach (BroadcastVariants::RATE_KEYS as $metric => $rate) {
                $numbers[$metric] = (int) ($row->{$metric} ?? 0);
                $numbers[$rate] = $sent > 0 ? round($numbers[$metric] / $sent * 100, 2) : null;
            }

            return $numbers;
        })->values();
    }

    /**
     * Each version's share of the next wave: how often it comes out best when
     * its rate is drawn from what we know of it.
     *
     * @param  Collection<int, array<string, mixed>>  $results
     * @return array<string, float> version => share, adding up to 1
     */
    public function shares(Broadcast $broadcast, Collection $results, string $metric): array
    {
        // Seeded, so the same results always give the same shares.
        $random = new Randomizer(new Mt19937($broadcast->id * 1000 + count($broadcast->steer_waves ?? [])));
        $wins = $results->mapWithKeys(fn (array $variant) => [$variant['key'] => 0])->all();

        for ($draw = 0; $draw < self::DRAWS; $draw++) {
            $best = null;
            $highest = -INF;
            foreach ($results as $variant) {
                $rate = $this->draw($random, $variant[$metric], $variant['sent']);
                if ($rate > $highest) {
                    [$best, $highest] = [$variant['key'], $rate];
                }
            }
            $wins[$best]++;
        }

        $floor = min(self::MIN_SHARE, 1 / max(1, count($wins)));
        $spare = 1 - $floor * count($wins);

        return array_map(fn (int $won) => $floor + $spare * $won / self::DRAWS, $wins);
    }

    /**
     * A rate this version could really have, given its count: a normal draw
     * around the count with one success and one failure added, which stands in
     * for a beta draw closely enough at the sizes a wave has.
     */
    protected function draw(Randomizer $random, int $count, int $sent): float
    {
        $uniform = fn () => $random->getInt(1, 1_000_000) / 1_000_001;
        $mean = ($count + 1) / ($sent + 2);
        $spread = sqrt($mean * (1 - $mean) / ($sent + 3));

        return $mean + $spread * sqrt(-2 * log($uniform())) * cos(2 * M_PI * $uniform());
    }

    /** @param  array<string, float>  $shares */
    protected function release(Broadcast $broadcast, array $shares): void
    {
        $recipientIds = DB::transaction(function () use ($broadcast, $shares): array {
            $locked = Broadcast::query()->lockForUpdate()->findOrFail($broadcast->id);
            if ($locked->status !== 'completed' || $locked->ab_winner !== null) {
                throw ValidationException::withMessages(['broadcast' => 'Somebody just paused this broadcast, or it has finished sending.']);
            }

            $held = $locked->recipients()->where('status', BroadcastRecipient::STATUS_HELD)->pluck('id');
            $waves = $locked->steer_waves ?? [];
            $last = $waves === []
                ? $locked->recipients()->whereNotNull('variant')->count()
                : array_sum(end($waves)['people']);
            $size = min($held->count(), max(count($shares), $last * 2));

            // The next wave would come after the deadline, or leave a handful
            // behind: this is the last one, so nobody misses out.
            // With each person's own hour, a wave takes up to a day to go out.
            $nextAt = now()->addHours((int) $locked->steer_every_hours + ($locked->best_hour ? 24 : 0));
            if (($locked->deadline_at && $nextAt->gte($locked->deadline_at)) || $held->count() - $size < $last / 2) {
                $size = $held->count();
            }

            // A different order from the one that picked the test group.
            $wave = $held->sortBy(fn (int $id) => sprintf('%010u|%010d', crc32($id.'|wave:'.count($waves).':'.$locked->id), $id))->take($size)->values();
            $people = [];
            $offset = 0;
            $keys = array_keys($shares);
            $now = now();
            foreach ($keys as $index => $key) {
                $count = $index === count($keys) - 1 ? $size - $offset : min($size - $offset, (int) round($size * $shares[$key]));
                foreach ($wave->slice($offset, $count)->chunk(self::WRITE_CHUNK) as $chunk) {
                    $locked->recipients()->whereKey($chunk->values())->update(['status' => 'queued', 'variant' => $key, 'updated_at' => $now]);
                }
                $people[$key] = $count;
                $offset += $count;
            }
            $this->sender->scheduleForBestHour($locked, $wave, $now);

            $locked->update([
                'status' => 'sending',
                'completed_at' => null,
                'steer_waves' => [...$waves, ['at' => $now->toIso8601String(), 'people' => $people]],
            ]);

            return $wave->all();
        });

        $this->sender->sendNow($recipientIds);
    }
}
