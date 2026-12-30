<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastVariants;

class BroadcastAbTestTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    /** @return array{0: Workspace, 1: array<string, string>, 2: Broadcast} */
    protected function makeDraft(int $people = 10): array
    {
        [$workspace, $key] = $this->makeWorkspace();
        $headers = $this->authHeaders($workspace, $key);
        $segment = $workspace->segments()->create(['name' => 'Newsletter', 'type' => Segment::TYPE_MANUAL]);
        for ($i = 1; $i <= $people; $i++) {
            $person = Person::create(['workspace_id' => $workspace->id, 'external_id' => "p{$i}", 'email' => "p{$i}@example.com", 'attributes' => ['first_name' => "P{$i}"]]);
            $segment->people()->attach($person->id, ['source' => 'api', 'added_at' => now()]);
        }
        $template = $this->makeEmailTemplate($workspace, 'Subject A for {{ person.first_name }}', '<p>Body A</p>');
        $channel = $this->makeLogEmailChannel($workspace);
        $this->post('/app/broadcasts', ['name' => 'December', 'channel' => 'email', 'segment_id' => $segment->id, 'template_id' => $template->id, 'channel_id' => $channel->id], $headers);

        $broadcast = $workspace->broadcasts()->sole();
        $broadcast->update(['no_goal' => true]);

        return [$workspace, $headers, $broadcast];
    }

    /** @param  array<int, array<string, mixed>>  $variants */
    protected function saveVariants(Broadcast $broadcast, array $headers, array $variants, ?string $metric = null, array $extra = [])
    {
        return $this->put("/app/broadcasts/{$broadcast->id}", [
            'channel' => 'email',
            'name' => $broadcast->name,
            'subject' => $broadcast->subject,
            'body' => $broadcast->body,
            'layout' => 'mytherapist',
            'variants' => $variants,
            'ab_metric' => $metric,
            ...$extra,
        ], $headers);
    }

    /** @return array<string, int> status => count */
    protected function statusCounts(Broadcast $broadcast): array
    {
        return $broadcast->recipients()->selectRaw('status, count(*) as total')->groupBy('status')->orderBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n)->all();
    }

    protected function openVersion(Broadcast $broadcast, string $key): void
    {
        $broadcast->recipients()->with('message')->where('variant', $key)->where('winner_send', false)->get()
            ->each(fn ($recipient) => $recipient->message->update(['delivered_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()]));
    }

    public function test_each_recipient_gets_one_version_in_proportion_to_the_weights(): void
    {
        [$workspace, $headers, $broadcast] = $this->makeDraft(10);
        $this->saveVariants($broadcast, $headers, [
            ['weight' => 70],
            ['weight' => 30, 'subject' => 'Subject B for {{ person.first_name }}', 'body' => null],
        ])->assertSessionHasNoErrors();

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers)->assertRedirect();

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(['A' => 7, 'B' => 3], $broadcast->recipients()->selectRaw('variant, count(*) as total')->groupBy('variant')->orderBy('variant')->pluck('total', 'variant')->map(fn ($n) => (int) $n)->all());

        $broadcast->recipients()->with('message', 'person')->get()->each(function ($recipient) {
            $name = $recipient->person->attributes['first_name'];
            $this->assertSame("Subject {$recipient->variant} for {$name}", $recipient->message->subject);
            // B left its body blank, so both versions send A's.
            $this->assertStringContainsString('Body A', $recipient->message->body);
        });
    }

    public function test_assignment_is_exact_and_does_not_depend_on_segment_order(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(9);
        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50]]);
        $broadcast->load('variants');
        $ids = $broadcast->segment->people()->pluck('people.id');

        $service = app(BroadcastVariants::class);
        $forward = $service->assign($broadcast, $ids, $broadcast->variants);
        $reversed = $service->assign($broadcast, $ids->reverse()->values(), $broadcast->variants);

        $this->assertEquals($forward, $reversed);
        $counts = array_count_values($forward);
        ksort($counts);
        $this->assertSame([5, 4], array_values($counts));
    }

    public function test_results_count_opens_and_clicks_per_version_and_name_the_leader(): void
    {
        [$workspace, $headers, $broadcast] = $this->makeDraft(4);
        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50, 'subject' => 'Other']], 'opened');
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers);

        $broadcast->recipients()->with('message')->where('variant', 'B')->get()
            ->each(fn ($recipient) => $recipient->message->update(['delivered_at' => now(), 'opened_at' => now(), 'human_opened_at' => now()]));
        $broadcast->recipients()->with('message')->where('variant', 'A')->first()
            ->message->update(['delivered_at' => now(), 'clicked_at' => now()]);

        $this->get("/app/broadcasts/{$broadcast->id}", $headers)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Broadcasts/Show')
                ->where('abTest.metric', 'opened')
                ->where('abTest.leading', 'B')
                ->where('abTest.variants.0.key', 'A')
                ->where('abTest.variants.0.clicked', 1)
                ->where('abTest.variants.0.click_rate', 50)
                ->where('abTest.variants.1.opened', 2)
                ->where('abTest.variants.1.open_rate', 100)
                ->where('abTest.variants.1.subject', 'Other')
                ->has('recipients.data.0.variant')
            );

        $broadcast->update(['ab_metric' => 'clicked']);
        $this->assertSame('A', app(BroadcastVariants::class)->results($broadcast->fresh())['leading']);
    }

    public function test_a_single_version_is_refused_and_an_empty_list_turns_the_test_off(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(2);

        $this->saveVariants($broadcast, $headers, [['weight' => 50]])->assertSessionHasErrors('variants');
        $this->assertSame(0, $broadcast->variants()->count());

        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50, 'subject' => 'B']]);
        $this->assertSame(['A', 'B'], $broadcast->variants()->pluck('key')->all());
        // Version A never stores content of its own: it is the broadcast's.
        $this->assertNull($broadcast->variants()->where('key', 'A')->value('subject'));

        $this->saveVariants($broadcast, $headers, []);
        $this->assertSame(0, $broadcast->variants()->count());
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers);
        $this->assertSame(0, $broadcast->recipients()->whereNotNull('variant')->count());
    }

    public function test_a_version_with_broken_liquid_is_refused_on_that_version(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(1);

        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50, 'body' => '<p>{% if %}</p>']])
            ->assertSessionHasErrors('variants.1.body');
    }

    public function test_composer_hands_the_versions_to_the_editor_and_saving_without_variants_keeps_them(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(1);
        $this->saveVariants($broadcast, $headers, [['weight' => 60], ['weight' => 40, 'subject' => 'B subject']], 'clicked');

        $this->get("/app/broadcasts/{$broadcast->id}/edit", $headers)
            ->assertInertia(fn (Assert $page) => $page
                ->where('broadcast.ab_metric', 'clicked')
                ->where('broadcast.variants.1.key', 'B')
                ->where('broadcast.variants.1.weight', 40)
                ->where('broadcast.variants.1.subject', 'B subject')
            );

        // An older client that never sends `variants` leaves the test alone.
        $this->put("/app/broadcasts/{$broadcast->id}", ['channel' => 'email', 'name' => 'December', 'body' => '<p>New A</p>', 'layout' => 'mytherapist'], $headers)->assertSessionHasNoErrors();
        $this->assertSame(2, $broadcast->variants()->count());
    }

    public function test_a_test_group_sends_versions_to_its_share_and_holds_everyone_else(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(10);
        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50, 'subject' => 'Other']], 'opened', ['ab_test_percent' => 20])
            ->assertSessionHasNoErrors();
        $this->assertSame(20, $broadcast->refresh()->ab_test_percent);

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers)->assertRedirect();

        // The test group finishing completes the broadcast; the held people
        // wait on the report, not in the send queue.
        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(['held' => 8, 'sent' => 2], $this->statusCounts($broadcast));
        $this->assertSame(['A' => 1, 'B' => 1], $broadcast->recipients()->where('status', 'sent')->orderBy('variant')->pluck('variant')->countBy()->all());
        $this->assertSame(0, $broadcast->recipients()->where('status', 'held')->whereNotNull('variant')->count());
        $this->assertSame(0, $broadcast->recipients()->where('status', 'held')->whereNotNull('message_id')->count());

        $this->get("/app/broadcasts/{$broadcast->id}", $headers)
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.held', 8)
                ->where('abTest.test_group.percent', 20)
                ->where('abTest.test_group.held', 8)
                ->where('abTest.test_group.winner', null)
            );
    }

    public function test_the_test_group_keeps_one_person_per_version_and_never_holds_back_everyone(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(3);
        $this->saveVariants($broadcast, $headers, [['weight' => 34], ['weight' => 33, 'subject' => 'B'], ['weight' => 33, 'subject' => 'C']], null, ['ab_test_percent' => 10]);

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers);

        // 10% of 3 rounds to nobody; each version still gets one person.
        $this->assertSame(['sent' => 3], $this->statusCounts($broadcast));
    }

    public function test_sending_the_winner_sends_that_version_to_the_held_people_once(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(10);
        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50, 'subject' => 'Subject B for {{ person.first_name }}']], 'opened', ['ab_test_percent' => 20]);
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers);
        $this->openVersion($broadcast, 'B');

        $this->post("/app/broadcasts/{$broadcast->id}/send-winner", ['variant' => 'B'], $headers)
            ->assertSessionHasNoErrors()->assertRedirect();

        $broadcast->refresh();
        $this->assertSame('completed', $broadcast->status);
        $this->assertSame('B', $broadcast->ab_winner);
        $this->assertNotNull($broadcast->ab_winner_sent_at);
        $this->assertSame(['sent' => 10], $this->statusCounts($broadcast));
        $winners = $broadcast->recipients()->with('message', 'person')->where('winner_send', true)->get();
        $this->assertCount(8, $winners);
        $winners->each(fn ($recipient) => $this->assertSame('Subject B for '.$recipient->person->attributes['first_name'], $recipient->message->subject));

        // The test's results are still the test group's alone.
        $this->get("/app/broadcasts/{$broadcast->id}", $headers)
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.held', 0)
                ->where('abTest.leading', 'B')
                ->where('abTest.variants.1.sent', 1)
                ->where('abTest.variants.1.open_rate', 100)
                ->where('abTest.test_group.winner', 'B')
                ->where('abTest.test_group.held', 0)
                ->where('abTest.test_group.winner_sent', 8)
            );

        // It can't go twice.
        $this->post("/app/broadcasts/{$broadcast->id}/send-winner", ['variant' => 'A'], $headers)->assertSessionHasErrors('broadcast');
        $this->assertSame(8, $broadcast->recipients()->where('variant', 'B')->where('winner_send', true)->count());
    }

    public function test_the_winner_must_be_one_of_the_versions(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(10);
        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50]], null, ['ab_test_percent' => 20]);
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers);

        $this->post("/app/broadcasts/{$broadcast->id}/send-winner", ['variant' => 'C'], $headers)->assertSessionHasErrors('variant');
        $this->post("/app/broadcasts/{$broadcast->id}/send-winner", ['variant' => 'Z'], $headers)->assertSessionHasErrors('variant');
        $this->assertSame(8, $broadcast->recipients()->where('status', 'held')->count());
    }

    public function test_the_tick_sends_the_leader_once_the_wait_is_over_and_leaves_a_tie_to_a_person(): void
    {
        config(['trigger-engage-server.broadcasts.sync_inline_max' => 500]);
        // Thirty people on each version, the fewest a clear win can come from.
        [$workspace, $headers, $broadcast] = $this->makeDraft(80);
        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50, 'subject' => 'Other']], 'opened', ['ab_test_percent' => 75, 'ab_winner_after_hours' => 4]);
        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers);
        $this->openVersion($broadcast, 'A');

        $this->travel(3)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertNull($broadcast->refresh()->ab_winner);
        $this->assertSame(20, $broadcast->recipients()->where('status', 'held')->count());

        $this->travel(2)->hours();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertSame('A', $broadcast->refresh()->ab_winner);
        $this->assertSame(0, $broadcast->recipients()->where('status', 'held')->count());

        // Nobody clearly won, so nothing goes out on its own.
        $this->travelBack();
        $tie = $workspace->broadcasts()->create(['no_goal' => true, ...$broadcast->only('channel', 'segment_id', 'template_id', 'channel_id', 'subject', 'body'), 'name' => 'Tie', 'status' => 'draft']);
        $this->saveVariants($tie, $headers, [['weight' => 50], ['weight' => 50, 'subject' => 'Other']], 'opened', ['ab_test_percent' => 75, 'ab_winner_after_hours' => 1]);
        $this->post("/app/broadcasts/{$tie->id}/send", [], $headers);
        // One more open on A: ahead, but no more than chance would give.
        $tie->recipients()->with('message')->where('variant', 'A')->first()->message->update(['opened_at' => now(), 'human_opened_at' => now()]);
        $this->travel(2)->hours();
        $this->artisan('engage:tick')->assertSuccessful();

        $tie->refresh();
        $this->assertNull($tie->ab_winner);
        $this->assertNotNull($tie->ab_winner_auto_skipped_at);
        $this->assertSame(20, $tie->recipients()->where('status', 'held')->count());

        // A person can still send it.
        $this->post("/app/broadcasts/{$tie->id}/send-winner", ['variant' => 'B'], $headers)->assertSessionHasNoErrors();
        $this->assertSame('B', $tie->refresh()->ab_winner);
    }

    public function test_turning_the_test_off_clears_the_test_group(): void
    {
        [, $headers, $broadcast] = $this->makeDraft(4);
        $this->saveVariants($broadcast, $headers, [['weight' => 50], ['weight' => 50]], null, ['ab_test_percent' => 25, 'ab_winner_after_hours' => 6]);

        $this->get("/app/broadcasts/{$broadcast->id}/edit", $headers)
            ->assertInertia(fn (Assert $page) => $page
                ->where('broadcast.ab_test_percent', 25)
                ->where('broadcast.ab_winner_after_hours', 6)
            );

        $this->saveVariants($broadcast, $headers, [], null, ['ab_test_percent' => 25, 'ab_winner_after_hours' => 6]);
        $broadcast->refresh();
        $this->assertNull($broadcast->ab_test_percent);
        $this->assertNull($broadcast->ab_winner_after_hours);

        $this->post("/app/broadcasts/{$broadcast->id}/send", [], $headers);
        $this->assertSame(['sent' => 4], $this->statusCounts($broadcast));
    }
}
