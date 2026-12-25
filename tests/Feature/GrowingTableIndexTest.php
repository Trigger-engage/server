<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Engine\GoalManager;
use TriggerEngage\Server\Models\AutomationRun;

/**
 * Events, messages, runs and steps are never deleted. The lookups that run
 * every minute, for every new run, or on every visit to the dashboard must
 * not read all of them.
 */
class GrowingTableIndexTest extends TestCase
{
    use BuildsWorkspaces, RefreshDatabase;

    public function test_starting_a_run_finds_the_newest_event_through_an_index(): void
    {
        [$workspace] = $this->makeWorkspace();
        $run = (new AutomationRun)->forceFill(['workspace_id' => $workspace->id]);

        $this->assertCanUse(
            'event_occurrences_workspace_id_index',
            fn () => app(GoalManager::class)->register($run, []),
            'from "event_occurrences"',
        );
    }

    public function test_the_minute_tick_finds_unfinished_work_through_an_index(): void
    {
        $tick = fn () => $this->artisan('engage:tick')->assertSuccessful();

        $this->assertCanUse('run_steps_status_index', $tick, 'from "run_steps"');
        $this->assertCanUse('run_goal_subscriptions_status_index', $tick, 'update "run_goal_subscriptions"');
    }

    public function test_the_dashboard_and_analytics_count_recent_days_through_an_index(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $dashboard = fn () => $this->get('/app', $this->authHeaders($workspace, $key))->assertOk();
        $analytics = fn () => $this->get('/app/analytics', $this->authHeaders($workspace, $key))->assertOk();

        $this->assertCanUse('messages_workspace_id_created_at_status_index', $dashboard, 'from "messages"');
        $this->assertCanUse('automation_runs_workspace_id_created_at_index', $dashboard, 'from "automation_runs"');
        $this->assertCanUse('messages_workspace_id_created_at_status_index', $analytics, 'from "messages"');
        $this->assertCanUse('event_occurrences_workspace_id_created_at_index', $analytics, 'from "event_occurrences"');
    }

    public function test_the_migration_can_be_repeated_after_it_was_cut_off(): void
    {
        $migration = require database_path('migrations/trigger-engage/2026_12_25_000027_index_lookups_on_growing_tables.php');
        Schema::table('messages', fn ($table) => $table->dropIndex('messages_workspace_id_created_at_status_index'));

        $migration->up();

        foreach ($migration::INDEXES as $name => [$table]) {
            $this->assertTrue(Schema::hasIndex($table, $name), $name);
        }
    }

    /**
     * Runs $work, then repeats its first query on that table with the index
     * named. SQLite refuses INDEXED BY when the query cannot use that index.
     */
    private function assertCanUse(string $index, callable $work, string $on): void
    {
        $seen = null;
        DB::listen(function ($query) use (&$seen, $on): void {
            if ($seen === null && Str::contains($query->sql, $on)) {
                $seen = [$query->sql, $query->bindings];
            }
        });

        $work();

        $this->assertNotNull($seen, "No query {$on}.");
        [$sql, $bindings] = $seen;
        DB::statement(Str::replaceFirst($on, $on.' indexed by "'.$index.'"', $sql), $bindings);
    }
}
