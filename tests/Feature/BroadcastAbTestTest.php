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

        return [$workspace, $headers, $workspace->broadcasts()->sole()];
    }

    /** @param  array<int, array<string, mixed>>  $variants */
    protected function saveVariants(Broadcast $broadcast, array $headers, array $variants, ?string $metric = null)
    {
        return $this->put("/app/broadcasts/{$broadcast->id}", [
            'channel' => 'email',
            'name' => $broadcast->name,
            'subject' => $broadcast->subject,
            'body' => $broadcast->body,
            'layout' => 'mytherapist',
            'variants' => $variants,
            'ab_metric' => $metric,
        ], $headers);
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
            ->each(fn ($recipient) => $recipient->message->update(['delivered_at' => now(), 'opened_at' => now()]));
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
}
