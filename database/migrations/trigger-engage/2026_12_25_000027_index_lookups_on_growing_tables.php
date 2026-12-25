<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Events, messages, runs and steps are never deleted, and these lookups read
 * all of one table to find a few rows, so each got slower as it grew:
 *
 * - starting a run that waits for an event or has a goal finds the newest
 *   event in the workspace;
 * - `engage:tick` looks for unfinished sends and goals every minute;
 * - the dashboard and Analytics count the last few days.
 */
return new class extends Migration
{
    /** @var array<string, array{string, list<string>}> */
    public const INDEXES = [
        // The primary key is part of every InnoDB index, so this one also
        // answers "the highest id in this workspace".
        'event_occurrences_workspace_id_index' => ['event_occurrences', ['workspace_id']],
        // Analytics names this one in its event counts.
        'event_occurrences_workspace_id_created_at_index' => ['event_occurrences', ['workspace_id', 'created_at']],
        'messages_workspace_id_created_at_status_index' => ['messages', ['workspace_id', 'created_at', 'status']],
        'automation_runs_workspace_id_created_at_index' => ['automation_runs', ['workspace_id', 'created_at']],
        'run_steps_status_index' => ['run_steps', ['status']],
        'run_goal_subscriptions_status_index' => ['run_goal_subscriptions', ['status']],
    ];

    /** Skips what is there already, so a run that was cut off can be repeated. */
    public function up(): void
    {
        foreach (self::INDEXES as $name => [$table, $columns]) {
            if (! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        // MySQL dropped the index it had made for this foreign key once the
        // new one covered it, and won't drop the new one until it has another.
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            && ! Schema::hasIndex('automation_runs', ['workspace_id'])) {
            Schema::table('automation_runs', fn (Blueprint $blueprint) => $blueprint->index('workspace_id', 'automation_runs_workspace_id_foreign'));
        }

        foreach (self::INDEXES as $name => [$table]) {
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }
};
