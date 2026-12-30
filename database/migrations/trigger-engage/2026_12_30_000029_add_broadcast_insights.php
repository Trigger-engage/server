<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything a broadcast's report needs beyond the first open and the first
 * click: each click and the link it was on, opens by a person apart from the
 * ones a mail app makes, replies, complaints, the people left out to compare
 * against, and what the broadcast was set up, forecast and stopped to do.
 *
 * And for taking dead addresses off the list: which address it was about, and
 * when someone said an address is fine after all.
 *
 * Each column is added only where it is missing, so a run that was cut off
 * can be repeated.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const COLUMNS = [
        'messages' => ['human_opened_at', 'replied_at', 'complained_at'],
        'broadcast_recipients' => ['traits', 'send_after'],
        'events' => ['carries_money'],
        'suppressions' => ['address'],
        'people' => ['email_ok_at'],
        'broadcasts' => [
            'no_goal', 'holdout_percent', 'deadline_at', 'rest_tired', 'best_hour',
            'steer_every_hours', 'steer_waves',
            'brake_reason', 'braked_at', 'brakes_off',
            'forecast', 'debrief', 'debriefed_at', 'stats', 'stats_at',
        ],
    ];

    public function up(): void
    {
        $this->add('messages', [
            // opened_at counts every open, including the ones Apple Mail and
            // link scanners make on their own. This one is a person's.
            'human_opened_at' => fn (Blueprint $table) => $table->timestamp('human_opened_at')->nullable(),
            'replied_at' => fn (Blueprint $table) => $table->timestamp('replied_at')->nullable(),
            'complained_at' => fn (Blueprint $table) => $table->timestamp('complained_at')->nullable(),
        ]);

        $this->add('broadcast_recipients', [
            // The groups this person was in when it was sent, so results by
            // group don't move when someone books a session afterwards.
            'traits' => fn (Blueprint $table) => $table->json('traits')->nullable(),
            'send_after' => fn (Blueprint $table) => $table->timestamp('send_after')->nullable(),
        ]);

        $this->add('events', [
            'carries_money' => fn (Blueprint $table) => $table->boolean('carries_money')->default(false),
        ]);

        $this->add('suppressions', [
            'address' => fn (Blueprint $table) => $table->string('address')->nullable(),
        ]);

        $this->add('people', [
            'email_ok_at' => fn (Blueprint $table) => $table->timestamp('email_ok_at')->nullable(),
        ]);

        $this->add('broadcasts', [
            'no_goal' => fn (Blueprint $table) => $table->boolean('no_goal')->default(false),
            'holdout_percent' => fn (Blueprint $table) => $table->unsignedTinyInteger('holdout_percent')->nullable(),
            'deadline_at' => fn (Blueprint $table) => $table->timestamp('deadline_at')->nullable(),
            'rest_tired' => fn (Blueprint $table) => $table->boolean('rest_tired')->default(false),
            'best_hour' => fn (Blueprint $table) => $table->boolean('best_hour')->default(false),
            'steer_every_hours' => fn (Blueprint $table) => $table->unsignedSmallInteger('steer_every_hours')->nullable(),
            'steer_waves' => fn (Blueprint $table) => $table->json('steer_waves')->nullable(),
            'brake_reason' => fn (Blueprint $table) => $table->string('brake_reason', 40)->nullable(),
            'braked_at' => fn (Blueprint $table) => $table->timestamp('braked_at')->nullable(),
            'brakes_off' => fn (Blueprint $table) => $table->boolean('brakes_off')->default(false),
            'forecast' => fn (Blueprint $table) => $table->json('forecast')->nullable(),
            'debrief' => fn (Blueprint $table) => $table->json('debrief')->nullable(),
            'debriefed_at' => fn (Blueprint $table) => $table->timestamp('debriefed_at')->nullable(),
            'stats' => fn (Blueprint $table) => $table->json('stats')->nullable(),
            'stats_at' => fn (Blueprint $table) => $table->timestamp('stats_at')->nullable(),
        ]);

        $this->markMoneyEvents();

        if (! Schema::hasTable('message_clicks')) {
            Schema::create('message_clicks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('message_id')->constrained()->cascadeOnDelete();
                $table->foreignId('broadcast_id')->nullable()->constrained()->cascadeOnDelete();
                // The link with anything personal in it blanked out, and a
                // hash of that to group by.
                $table->text('url');
                $table->char('url_key', 40);
                $table->boolean('automatic')->default(false);
                $table->timestamp('clicked_at');
                $table->index(['broadcast_id', 'url_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('message_clicks');

        foreach (self::COLUMNS as $table => $columns) {
            $present = array_values(array_filter($columns, fn (string $column) => Schema::hasColumn($table, $column)));
            if ($present !== []) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($present));
            }
        }
    }

    /**
     * Events are marked as carrying an amount when one arrives. Mark the ones
     * that already do from their latest few, so broadcasts sent before today
     * show what they brought in too. Not only the last one: a free session
     * comes in as the same event as a paid one, with no amount.
     */
    private function markMoneyEvents(): void
    {
        foreach (DB::table('events')->where('carries_money', false)->pluck('id') as $eventId) {
            $latest = DB::table('event_occurrences')->where('event_id', $eventId)->orderByDesc('id')->limit(50)->pluck('payload');
            if ($latest->contains(fn ($payload) => is_numeric(json_decode((string) $payload, true)['amount_minor'] ?? null))) {
                DB::table('events')->where('id', $eventId)->update(['carries_money' => true]);
            }
        }
    }

    /** @param  array<string, callable(Blueprint): mixed>  $columns */
    private function add(string $table, array $columns): void
    {
        $missing = array_filter($columns, fn (string $column) => ! Schema::hasColumn($table, $column), ARRAY_FILTER_USE_KEY);

        if ($missing !== []) {
            Schema::table($table, function (Blueprint $blueprint) use ($missing): void {
                foreach ($missing as $define) {
                    $define($blueprint);
                }
            });
        }
    }
};
