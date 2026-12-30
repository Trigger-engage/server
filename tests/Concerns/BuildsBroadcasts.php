<?php

namespace Tests\Concerns;

use Illuminate\Support\Collection;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Event;
use TriggerEngage\Server\Models\EventOccurrence;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Template;
use TriggerEngage\Server\Models\Workspace;

/** Broadcasts that have already gone out, written the way the send job writes them. */
trait BuildsBroadcasts
{
    use BuildsWorkspaces;

    protected Workspace $workspace;

    /** @var array<string, string> */
    protected array $headers;

    protected string $key;

    protected Segment $segment;

    protected Template $template;

    protected Channel $channel;

    protected function setUpWorkspace(): void
    {
        [$this->workspace, $this->key] = $this->makeWorkspace();
        $this->headers = $this->authHeaders($this->workspace, $this->key);
        $this->segment = $this->workspace->segments()->create(['name' => 'Newsletter', 'type' => Segment::TYPE_MANUAL]);
        $this->template = $this->makeEmailTemplate($this->workspace, 'An update', '<p>Hi</p><a href="https://example.com/book">Book</a>');
        $this->channel = $this->makeLogEmailChannel($this->workspace);
    }

    /** @return Collection<int, Person> */
    protected function people(int $count, string $prefix = 'p', array $attributes = []): Collection
    {
        $people = collect(range(1, $count))->map(fn (int $i) => Person::create([
            'workspace_id' => $this->workspace->id,
            'external_id' => "{$prefix}{$i}",
            'email' => "{$prefix}{$i}@example.com",
            'attributes' => $attributes,
        ]));
        $this->segment->people()->attach($people->pluck('id'), ['source' => 'api', 'added_at' => now()]);

        return $people;
    }

    protected function broadcast(array $extra = []): Broadcast
    {
        $broadcast = $this->workspace->broadcasts()->create([
            'no_goal' => ! isset($extra['goal_event_id']),
            'name' => 'December update',
            'channel' => 'email',
            'segment_id' => $this->segment->id,
            'template_id' => $this->template->id,
            'channel_id' => $this->channel->id,
            'subject' => 'An update',
            'body' => '<p>Hi</p><a href="https://example.com/book">Book</a>',
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
            // What a send since these reports existed always keeps.
            'forecast' => [],
            ...$extra,
        ]);

        return $broadcast->refresh();
    }

    protected function deliver(Broadcast $broadcast, Person $person, array $message = [], array $recipient = []): BroadcastRecipient
    {
        $at = $recipient['sent_at'] ?? now();
        $sent = Message::create([
            'workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'channel' => $broadcast->channel,
            'to_address' => (string) $person->email, 'subject' => $broadcast->subject, 'status' => 'sent', 'sent_at' => $at,
            ...$message,
        ]);

        return $broadcast->recipients()->create(['person_id' => $person->id, 'message_id' => $sent->id, 'status' => 'sent', 'sent_at' => $at, ...$recipient]);
    }

    protected function event(string $name, bool $money = false): Event
    {
        $event = Event::firstOrCreate(['workspace_id' => $this->workspace->id, 'name' => $name], ['first_seen_at' => now()]);
        $event->update(['carries_money' => $money]);

        return $event;
    }

    protected function did(Event $event, Person $person, $at = null, array $payload = []): void
    {
        EventOccurrence::create(['workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'event_id' => $event->id, 'payload' => $payload, 'occurred_at' => $at ?? now()]);
    }

    /**
     * What a page asks for once it is open. Inertia's own test helper sends no
     * Authorization header, so the dashboard would turn it away.
     */
    protected function deferred(string $url, string $component, string $prop): mixed
    {
        $version = $this->get($url, $this->headers)->assertOk()->viewData('page')['version'];

        return $this->get($url, [...$this->headers, 'X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => $component, 'X-Inertia-Partial-Data' => $prop])
            ->assertOk()->json("props.{$prop}");
    }
}
