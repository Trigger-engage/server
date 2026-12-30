<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\BuildsWorkspaces;
use Tests\Concerns\CallsMcp;
use Tests\TestCase;
use TriggerEngage\Server\Mail\TemplatedMail;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Template;
use TriggerEngage\Server\Models\Workspace;

/**
 * The drafting tools set up broadcast A/B tests the way the composer's A/B
 * panel does, and send_broadcast's preview and confirmation cover them.
 */
class McpBroadcastAbTestTest extends TestCase
{
    use BuildsWorkspaces, CallsMcp, RefreshDatabase;

    protected Workspace $workspace;

    protected string $key;

    protected Template $template;

    protected Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        [$this->workspace, $this->key] = $this->makeWorkspace();
        $this->template = $this->makeEmailTemplate($this->workspace, 'Subject A', '<p>Body A</p>');
        $this->channel = $this->makeLogEmailChannel($this->workspace);
        config(['trigger-engage-server.mcp.writes' => true, 'trigger-engage-server.mcp.live' => true]);

        for ($i = 1; $i <= 10; $i++) {
            $this->putJson("/api/v1/people/p{$i}", ['email' => "p{$i}@example.com"], $this->authHeaders($this->workspace, $this->key))->assertOk();
        }
    }

    /** @param  array<string, mixed>|null  $abTest */
    protected function draft(?array $abTest = null): array
    {
        return $this->tool($this->key, 'create_broadcast_draft', [
            'no_goal' => true,
            'name' => 'December note',
            'segment_id' => $this->workspace->segments()->where('type', Segment::TYPE_ALL)->value('id'),
            'template_id' => $this->template->id,
            ...($abTest === null ? [] : ['ab_test' => $abTest]),
        ]);
    }

    public function test_a_draft_can_start_with_versions_and_a_test_group(): void
    {
        $draft = $this->draft([
            'versions' => [['weight' => 60], ['weight' => 40, 'subject' => 'Subject B']],
            'leader_by' => 'clicked',
            'test_group_percent' => 20,
            'send_winner_after_hours' => 6,
        ]);

        $broadcast = Broadcast::find($draft['broadcast']['id']);
        $this->assertSame([['A', 60, null], ['B', 40, 'Subject B']], $broadcast->variants->map(fn ($v) => [$v->key, $v->weight, $v->subject])->all());
        $this->assertSame(['clicked', 20, 6], [$broadcast->ab_metric, $broadcast->ab_test_percent, $broadcast->ab_winner_after_hours]);

        $this->assertSame(10, $draft['ab_test']['segment_members']);
        $this->assertSame(2, $draft['ab_test']['tested_now']);
        $this->assertSame(8, $draft['ab_test']['held_for_winner']);
        $this->assertSame('Subject B', $draft['ab_test']['versions'][1]['subject']);
        $this->assertSame(['subject'], $draft['ab_test']['versions'][1]['changes']);
        $this->assertSame(60.0, (float) $draft['ab_test']['versions'][0]['share_percent']);

        $this->assertNull($this->draft()['ab_test'], 'No ab_test, no test.');
    }

    public function test_an_update_changes_only_the_parts_of_the_test_it_names(): void
    {
        $id = $this->draft(['versions' => [['weight' => 50], ['weight' => 50, 'subject' => 'Subject B']], 'test_group_percent' => 20])['broadcast']['id'];

        $updated = $this->tool($this->key, 'update_broadcast_draft', ['broadcast_id' => $id, 'ab_test' => ['test_group_percent' => 50, 'send_winner_after_hours' => 3]]);
        $this->assertSame(5, $updated['ab_test']['tested_now']);
        $this->assertSame('Subject B', $updated['ab_test']['versions'][1]['subject'], 'The versions are kept.');
        $this->assertSame(3, Broadcast::find($id)->ab_winner_after_hours);

        // Version A's content is the broadcast's own; it moves with the top-level subject.
        $this->tool($this->key, 'update_broadcast_draft', ['broadcast_id' => $id, 'subject' => 'New A']);
        $this->assertSame('New A', Broadcast::find($id)->messageTemplate('A')->subject);
        $this->assertSame(2, Broadcast::find($id)->variants()->count(), 'Content edits leave the test alone.');

        $off = $this->tool($this->key, 'update_broadcast_draft', ['broadcast_id' => $id, 'ab_test' => null]);
        $this->assertNull($off['ab_test']);
        $broadcast = Broadcast::find($id);
        $this->assertSame(0, $broadcast->variants()->count());
        $this->assertNull($broadcast->ab_test_percent);
        $this->assertNull($broadcast->ab_winner_after_hours);
    }

    public function test_bad_tests_are_refused_and_change_nothing(): void
    {
        $id = $this->draft()['broadcast']['id'];
        $call = fn (array $arguments) => $this->toolError($this->key, 'update_broadcast_draft', ['broadcast_id' => $id, ...$arguments]);

        $this->assertStringContainsString('at least two', $call(['ab_test' => ['test_group_percent' => 20]]));
        $this->assertStringContainsString('ab_test.versions', $call(['ab_test' => ['versions' => [['weight' => 50]]]]));
        $this->assertStringContainsString('Version A is the broadcast', $call(['ab_test' => ['versions' => [['weight' => 50, 'subject' => 'x'], ['weight' => 50]]]]));
        $this->assertStringContainsString('needs a test_group_percent', $call(['ab_test' => ['versions' => [['weight' => 50], ['weight' => 50]], 'send_winner_after_hours' => 4]]));
        $this->assertStringContainsString('ab_test', $call(['ab_test' => ['versions' => [['weight' => 50], ['weight' => 50]], 'winner' => 'B']]));
        $this->assertStringContainsString('ab_test.test_group_percent', $call(['ab_test' => ['versions' => [['weight' => 50], ['weight' => 50]], 'test_group_percent' => 100]]));

        // Broken Liquid in B is pinned on B, and the content edit in the same call is not saved either.
        $this->assertStringContainsString('Version B', $call(['subject' => 'Changed', 'ab_test' => ['versions' => [['weight' => 50], ['weight' => 50, 'body' => '<p>{% if %}</p>']]]]));

        $broadcast = Broadcast::find($id);
        $this->assertSame('Subject A', $broadcast->subject);
        $this->assertSame(0, $broadcast->variants()->count());
    }

    public function test_send_preview_shows_the_split_and_a_changed_version_voids_the_confirmation(): void
    {
        $id = $this->draft(['versions' => [['weight' => 50], ['weight' => 50, 'subject' => 'Subject B']], 'test_group_percent' => 20])['broadcast']['id'];

        $preview = $this->tool($this->key, 'send_broadcast', ['broadcast_id' => $id]);
        $this->assertSame(['A', 'B'], array_column($preview['preview']['ab_test']['versions'], 'key'));
        $this->assertSame('Subject B', $preview['preview']['ab_test']['versions'][1]['subject']);
        $this->assertSame(2, $preview['preview']['ab_test']['tested_now']);
        $this->assertSame(8, $preview['preview']['ab_test']['held_for_winner']);
        $this->assertStringContainsString('A person picks', $preview['preview']['ab_test']['winner']);

        // Only a version row changes, not the broadcast row: the confirmation still dies.
        Broadcast::find($id)->variants()->where('key', 'B')->update(['subject' => 'Sneaky B']);
        $this->assertStringContainsString('does not match what is there now', $this->toolError($this->key, 'send_broadcast', ['broadcast_id' => $id, 'confirmation' => $preview['confirmation']]));
        $this->assertSame('draft', Broadcast::find($id)->status);

        $preview = $this->tool($this->key, 'send_broadcast', ['broadcast_id' => $id]);
        $sent = $this->tool($this->key, 'send_broadcast', ['broadcast_id' => $id, 'confirmation' => $preview['confirmation']]);
        $this->assertTrue($sent['done']);
        $this->assertSame(2, $sent['recipients_queued']);
        $this->assertSame(8, Broadcast::find($id)->recipients()->where('status', 'held')->count());
    }

    /** A sent test: 2 in the test group (one per version), 8 held. */
    protected function sentTest(): Broadcast
    {
        $id = $this->draft(['versions' => [['weight' => 50], ['weight' => 50, 'subject' => 'Subject B']], 'leader_by' => 'opened', 'test_group_percent' => 20])['broadcast']['id'];
        $preview = $this->tool($this->key, 'send_broadcast', ['broadcast_id' => $id]);
        $this->tool($this->key, 'send_broadcast', ['broadcast_id' => $id, 'confirmation' => $preview['confirmation']]);

        return Broadcast::find($id);
    }

    protected function open(Broadcast $broadcast, string $key): void
    {
        $broadcast->recipients()->with('message')->where('variant', $key)->get()
            ->each(fn ($recipient) => $recipient->message->update(['delivered_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()]));
    }

    public function test_the_winner_goes_to_the_held_people_on_the_second_call(): void
    {
        $broadcast = $this->sentTest();
        $this->open($broadcast, 'B');
        Mail::assertSent(TemplatedMail::class, 2);

        $preview = $this->tool($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id]);
        $this->assertFalse($preview['done']);
        $this->assertSame(8, $preview['preview']['people_waiting']);
        $this->assertSame('B', $preview['preview']['version']);
        $this->assertTrue($preview['preview']['is_leader']);
        $this->assertSame('Subject B', $preview['preview']['subject']);
        $this->assertSame(100, (int) $preview['preview']['test_results'][1]['open_rate']);
        $this->assertTrue($preview['preview']['cannot_be_undone']);
        $this->assertSame(8, $broadcast->recipients()->where('status', 'held')->count(), 'A preview sends nothing.');

        $sent = $this->tool($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id, 'confirmation' => $preview['confirmation']]);
        $this->assertTrue($sent['done']);
        $this->assertSame(8, $sent['recipients_queued']);
        $this->assertSame('B', $broadcast->fresh()->ab_winner);
        $this->assertSame(8, $broadcast->recipients()->where('winner_send', true)->where('variant', 'B')->count());
        $this->assertDatabaseHas('engage_audit_events', ['action' => 'send_broadcast_winner', 'subject_id' => $broadcast->id]);

        $this->assertStringContainsString('already went', $this->toolError($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id, 'confirmation' => $preview['confirmation']]));
    }

    public function test_with_no_leader_a_version_must_be_named_and_a_new_leader_voids_the_confirmation(): void
    {
        $broadcast = $this->sentTest();

        $this->assertStringContainsString('No version is ahead', $this->toolError($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id]));
        $this->assertStringContainsString('no version C', $this->toolError($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id, 'version' => 'C']));

        $this->open($broadcast, 'A');
        $preview = $this->tool($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id]);
        $this->assertSame('A', $preview['preview']['version']);

        // B pulls level: no leader now, so the confirmation for "the leader" can't send A.
        $this->open($broadcast, 'B');
        $this->assertStringContainsString('No version is ahead', $this->toolError($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id, 'confirmation' => $preview['confirmation']]));

        // Naming a version works without a leader, and it needn't be the leader.
        $named = $this->tool($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id, 'version' => 'B']);
        $this->assertFalse($named['preview']['is_leader']);
        $this->tool($this->key, 'send_broadcast_winner', ['broadcast_id' => $broadcast->id, 'version' => 'B', 'confirmation' => $named['confirmation']]);
        $this->assertSame('B', $broadcast->fresh()->ab_winner);
    }

    public function test_a_broadcast_without_a_test_group_has_no_winner_to_send(): void
    {
        $id = $this->draft(['versions' => [['weight' => 50], ['weight' => 50, 'subject' => 'Subject B']]])['broadcast']['id'];
        $this->assertStringContainsString('no A/B test group', $this->toolError($this->key, 'send_broadcast_winner', ['broadcast_id' => $id]));

        $draft = $this->draft(['versions' => [['weight' => 50], ['weight' => 50]], 'test_group_percent' => 20])['broadcast']['id'];
        $this->assertStringContainsString('still a draft', $this->toolError($this->key, 'send_broadcast_winner', ['broadcast_id' => $draft]));
    }
}
