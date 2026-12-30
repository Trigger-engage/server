<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastSender;

/**
 * A send keeps one recipient row per person. Written as one statement that is
 * six bound values a person, and MySQL refuses a prepared statement with more
 * than 65,535 of them: a broadcast to about 10,900 people or more failed with
 * a 500 and stayed a draft.
 *
 * SQLite stops sooner (32,766 values), so these fail here as well unless the
 * rows go in batches.
 */
class BroadcastLargeAudienceTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    /** More rows than MySQL takes in one six-column insert (65,535 / 6 = 10,922). */
    private const OVER_ONE_INSERT = 11_000;

    public function test_a_send_to_more_people_than_one_insert_can_hold_queues_every_one_of_them(): void
    {
        [$workspace, $key] = $this->makeWorkspace();
        $this->makePeople($workspace, self::OVER_ONE_INSERT);
        $broadcast = $this->makeBroadcast($workspace);

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $this->authHeaders($workspace, $key))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('sending', $broadcast->refresh()->status);
        $this->assertSame(self::OVER_ONE_INSERT, $broadcast->recipients()->where('status', 'queued')->count());
    }

    public function test_a_send_with_a_test_group_holds_the_rest_of_a_large_audience_for_the_winner(): void
    {
        [$workspace] = $this->makeWorkspace();
        $this->makePeople($workspace, self::OVER_ONE_INSERT);
        $broadcast = $this->makeBroadcast($workspace, ['ab_test_percent' => 20]);
        $this->makeVersions($broadcast);

        $queued = app(BroadcastSender::class)->send($broadcast);

        $this->assertSame(2_200, $queued);
        $this->assertSame(2_200, $broadcast->recipients()->where('status', 'queued')->whereNotNull('variant')->count());
        $this->assertSame(8_800, $broadcast->recipients()->where('status', BroadcastRecipient::STATUS_HELD)->whereNull('variant')->count());
    }

    /** Written in bulk: one model at a time would take most of a minute. */
    protected function makePeople(Workspace $workspace, int $count): void
    {
        $now = now();
        foreach (array_chunk(range(1, $count), 1_000) as $numbers) {
            DB::table('people')->insert(array_map(fn (int $n) => [
                'workspace_id' => $workspace->id,
                'external_id' => "person-{$n}",
                'email' => "person-{$n}@example.com",
                'created_at' => $now,
                'updated_at' => $now,
            ], $numbers));
        }
        $this->everyone($workspace)->syncAllPeople();
    }

    /** @param  array<string, mixed>  $extra */
    protected function makeBroadcast(Workspace $workspace, array $extra = []): Broadcast
    {
        return $workspace->broadcasts()->create([
            'no_goal' => true,
            'name' => 'Nominations are open',
            'channel' => 'email',
            'segment_id' => $this->everyone($workspace)->id,
            'template_id' => $this->makeEmailTemplate($workspace)->id,
            'channel_id' => $this->makeLogEmailChannel($workspace)->id,
            'status' => 'draft',
            'body' => '<p>Hello</p>',
            ...$extra,
        ]);
    }

    protected function makeVersions(Broadcast $broadcast): void
    {
        $broadcast->variants()->create(['key' => 'A', 'weight' => 50]);
        $broadcast->variants()->create(['key' => 'B', 'weight' => 50, 'subject' => 'Other']);
    }

    protected function everyone(Workspace $workspace): Segment
    {
        return $workspace->segments()->where('type', Segment::TYPE_ALL)->sole();
    }
}
