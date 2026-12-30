<?php

namespace Tests\Feature;

use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Engine\Channels\EmailChannel;
use TriggerEngage\Server\Mail\TemplatedMail;
use TriggerEngage\Server\Models\AutomationRun;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\RunStep;
use TriggerEngage\Server\Models\Segment;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\EmailLinks;

/**
 * A real send went out with every button pointing at
 * http://localhost/api.example.com/...: the host's APP_URL had no scheme, and
 * the scheduler builds its links from APP_URL. Test sends from the dashboard
 * looked fine, because a web request uses the address it came in on.
 *
 * Email is now held while the links it would carry only open on the server.
 */
class EmailLinkGuardTest extends TestCase
{
    use BuildsWorkspaces;
    use RefreshDatabase;

    /** The address the dashboard is opened on in these tests. */
    protected const SITE = 'https://engage.example.com';

    /** The same server reached from the machine it runs on. */
    protected const LOCAL = 'http://localhost:8080';

    /** An APP_URL with no scheme, as it was on the server that sent the bad links. */
    protected const SCHEMELESS = 'api.example.com';

    /** What Laravel makes of it in a worker or the scheduler. */
    protected const BROKEN_ROOT = 'http://localhost/api.example.com';

    protected Workspace $workspace;

    protected string $key;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->freezeSecond();
        // The suite runs in `testing`, where a localhost link is allowed.
        // These tests stand for a deployed server.
        config(['trigger-engage-server.links.allow_local' => false]);

        [$this->workspace, $this->key] = $this->makeWorkspace();
    }

    public function test_an_app_url_with_no_scheme_points_background_links_at_localhost(): void
    {
        config(['app.url' => self::SCHEMELESS]);
        $links = app(EmailLinks::class);

        $this->assertSame(self::BROKEN_ROOT, $links->backgroundRoot());

        $this->asBackgroundProcess(self::SCHEMELESS);
        $this->assertSame(self::BROKEN_ROOT, $links->root(), 'The same answer Laravel gives a console command.');
        $this->assertStringStartsWith(self::BROKEN_ROOT.'/t/o/', URL::signedRoute('tracking.open', ['message' => 1]));
        $this->assertSame(self::BROKEN_ROOT, $links->unusableRoot());

        $this->asBackgroundProcess('https://api.example.com');
        $this->assertSame('https://api.example.com', $links->root());
        $this->assertNull($links->unusableRoot());
        $this->assertNull($links->unusableSendingRoot());
    }

    public function test_the_tick_holds_a_queued_email_broadcast_then_sends_it_once_the_address_is_right(): void
    {
        Log::spy();
        $broadcast = $this->makeBroadcast('sending');
        $this->queueRecipients($broadcast, $this->makePeople(5));

        $this->asBackgroundProcess(self::SCHEMELESS);
        $this->artisan('engage:tick')->assertSuccessful();
        $this->artisan('engage:tick')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame(0, Message::query()->count());
        $this->assertSame(5, $broadcast->recipients()->where('status', 'queued')->count(), 'Held, not failed or skipped.');
        $this->assertSame('sending', $broadcast->refresh()->status);
        Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message): bool => str_contains($message, 'holding email') && str_contains($message, self::BROKEN_ROOT))
            ->once();

        $this->asBackgroundProcess('https://api.example.com');
        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(5, $broadcast->recipients()->where('status', 'sent')->count());
        $bodies = $this->sentBodies();
        $this->assertCount(5, $bodies);
        foreach ($bodies as $body) {
            $this->assertStringContainsString('https://api.example.com/t/o/', $body);
            $this->assertStringContainsString('https://api.example.com/unsubscribe/', $body);
            $this->assertStringNotContainsString('localhost', $body);
        }
    }

    public function test_a_send_is_refused_before_anyone_is_queued(): void
    {
        config(['app.url' => self::SCHEMELESS]);
        $this->makePeople(3);
        $broadcast = $this->makeBroadcast('draft');

        $this->post(self::SITE."/app/broadcasts/{$broadcast->id}/send", [], $this->headers())
            ->assertRedirect()
            ->assertSessionHasErrors(['broadcast' => app(EmailLinks::class)->sendRefusal(self::BROKEN_ROOT)]);

        $this->assertSame('draft', $broadcast->refresh()->status, 'Still a draft, so it can be sent once the address is fixed.');
        $this->assertSame(0, $broadcast->recipients()->count());
        Mail::assertNothingSent();

        config(['app.url' => 'https://api.example.com']);
        $this->post(self::SITE."/app/broadcasts/{$broadcast->id}/send", [], $this->headers())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(3, $broadcast->recipients()->where('status', 'sent')->count());
    }

    public function test_a_retry_and_a_winner_are_refused_and_leave_their_recipients_alone(): void
    {
        config(['app.url' => self::SCHEMELESS]);
        [$failed, $held] = $this->makePeople(2)->all();
        $broadcast = $this->makeBroadcast('completed');
        $broadcast->recipients()->create(['person_id' => $failed->id, 'status' => 'failed', 'error' => 'Provider said no.']);
        $broadcast->recipients()->create(['person_id' => $held->id, 'status' => 'held']);

        $this->post(self::SITE."/app/broadcasts/{$broadcast->id}/retry-failed", [], $this->headers())
            ->assertSessionHasErrors('broadcast');

        try {
            app(BroadcastSender::class)->sendWinner($broadcast, 'A');
            $this->fail('The winner was sent.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Nothing was sent.', $exception->errors()['broadcast'][0]);
        }

        // The scheduler's own pick is refused the same way and tries again next run.
        $this->assertSame(0, app(BroadcastSender::class)->sendDueWinners()[0]);

        $this->assertSame(['failed' => 1, 'held' => 1], $broadcast->recipients()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($total) => (int) $total)->all());
        Mail::assertNothingSent();
    }

    public function test_sms_keeps_sending_while_email_is_on_hold(): void
    {
        config(['app.url' => self::SCHEMELESS]);
        $template = $this->workspace->templates()->create(['channel' => 'sms', 'name' => 'SMS', 'body' => 'Hi {{ person.first_name }}']);
        $channel = $this->workspace->channels()->create([
            'type' => 'sms', 'driver' => 'termii', 'name' => 'Termii', 'is_default' => true,
            'credentials' => ['base_url' => 'https://sms.example.com', 'api_key' => 'k', 'sender_id' => 'Engage'],
        ]);
        Http::fake(['sms.example.com/*' => Http::response(['message_id' => 'sms-1'])]);
        $people = collect(range(1, 3))->map(fn (int $n) => Person::create([
            'workspace_id' => $this->workspace->id, 'external_id' => "sms-{$n}", 'phone' => "23480100000{$n}0",
        ]));
        $broadcast = $this->workspace->broadcasts()->create([
            'no_goal' => true,
            'name' => 'Reminder', 'channel' => 'sms', 'segment_id' => $this->allPeople()->id,
            'template_id' => $template->id, 'channel_id' => $channel->id, 'status' => 'sending', 'body' => 'Hi', 'started_at' => now()->subHour(),
        ]);
        $this->queueRecipients($broadcast, $people);

        $this->asBackgroundProcess(self::SCHEMELESS);
        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame('completed', $broadcast->refresh()->status);
        $this->assertSame(3, $broadcast->recipients()->where('status', 'sent')->count());
    }

    public function test_an_automation_email_waits_without_using_up_its_retries_then_goes_out(): void
    {
        $run = $this->startDelayedWelcome('user-1');

        $this->asBackgroundProcess(self::SCHEMELESS);
        $this->travel(2)->minutes();
        $this->artisan('engage:tick')->assertSuccessful();

        $step = RunStep::query()->where('automation_run_id', $run->id)->where('node_id', 'send')->sole();
        $this->assertSame(['retrying', 0], [$step->status, $step->attempts]);
        $this->assertSame(app(EmailLinks::class)->waitingReason(self::BROKEN_ROOT), $step->error);
        $this->assertSame(AutomationRun::STATUS_WAITING, $run->refresh()->status);
        $this->assertTrue($run->wake_at->equalTo(now()->addMinutes(EmailLinks::FIRST_RECHECK_MINUTES)), 'It looks again on the next scheduler run.');
        Mail::assertNothingSent();
        $this->assertSame(0, Message::query()->count());

        $this->travel(EmailLinks::FIRST_RECHECK_MINUTES)->minutes();
        $this->artisan('engage:tick')->assertSuccessful();
        $this->assertTrue($run->refresh()->wake_at->equalTo(now()->addMinutes(EmailLinks::RECHECK_MINUTES)), 'Then every five minutes.');

        // Still wrong an hour on: it has looked a dozen more times and spent no attempt.
        foreach (range(1, 12) as $look) {
            $this->travel(EmailLinks::RECHECK_MINUTES)->minutes();
            $this->artisan('engage:tick')->assertSuccessful();
        }
        $this->assertSame(['retrying', 0], [$step->refresh()->status, $step->attempts]);
        Mail::assertNothingSent();

        $this->asBackgroundProcess('https://api.example.com');
        $this->travel(EmailLinks::RECHECK_MINUTES)->minutes();
        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame(['completed', 1, null], [$step->refresh()->status, $step->attempts, $step->error]);
        $this->assertSame(AutomationRun::STATUS_COMPLETED, $run->refresh()->status);
        $bodies = $this->sentBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('https://api.example.com/unsubscribe/', $bodies[0]);
        $this->assertStringNotContainsString('localhost', $bodies[0]);
    }

    public function test_an_automation_email_held_too_long_fails_with_the_reason_instead_of_arriving_late(): void
    {
        $run = $this->startDelayedWelcome('user-1');

        $this->asBackgroundProcess(self::SCHEMELESS);
        $this->travel(2)->minutes();
        $this->artisan('engage:tick')->assertSuccessful();

        $this->travel(73)->hours();
        $this->artisan('engage:tick')->assertSuccessful();

        $step = RunStep::query()->where('automation_run_id', $run->id)->where('node_id', 'send')->sole();
        $this->assertSame(['failed', app(EmailLinks::class)->gaveUpReason(72)], [$step->status, $step->error]);
        // As with any send that fails, the journey itself moves on.
        $this->assertSame(AutomationRun::STATUS_COMPLETED, $run->refresh()->status);
        Mail::assertNothingSent();
    }

    public function test_someone_who_unsubscribed_is_still_skipped_while_email_is_on_hold(): void
    {
        $run = $this->startDelayedWelcome('user-1');
        $person = Person::query()->where('external_id', 'user-1')->sole();
        $person->suppressions()->create(['workspace_id' => $this->workspace->id, 'channel' => 'email', 'reason' => 'unsubscribe']);

        $this->asBackgroundProcess(self::SCHEMELESS);
        $this->travel(2)->minutes();
        $this->artisan('engage:tick')->assertSuccessful();

        $step = RunStep::query()->where('automation_run_id', $run->id)->where('node_id', 'send')->sole();
        $this->assertSame(['skipped', null], [$step->status, $step->error], 'Skipped at once, as on any other day.');
        $this->assertSame(AutomationRun::STATUS_COMPLETED, $run->refresh()->status);
    }

    public function test_an_email_set_off_by_a_request_on_localhost_is_sent_by_the_scheduler_instead(): void
    {
        // The calling app and Trigger Engage on one machine: the event arrives
        // on localhost, and on a sync queue the email is built inside that
        // request, so its links would start with http://localhost.
        config(['app.url' => 'https://api.example.com']);
        $this->makeAutomation($this->workspace, 'customer_sign_up', $this->linearEmailGraph(
            $this->makeEmailTemplate($this->workspace),
            $this->makeLogEmailChannel($this->workspace),
        ));
        $this->putJson(self::LOCAL.'/api/v1/people/user-1', ['attributes' => ['email' => 'user-1@example.com', 'first_name' => 'Ada']], $this->headers())->assertOk();
        $this->postJson(self::LOCAL.'/api/v1/events', ['name' => 'customer_sign_up', 'person_id' => 'user-1'], $this->headers())->assertStatus(202);

        Mail::assertNothingSent();
        $run = AutomationRun::query()->latest('id')->firstOrFail();
        $this->assertSame(AutomationRun::STATUS_WAITING, $run->status);

        $this->asBackgroundProcess('https://api.example.com');
        $this->travel(EmailLinks::FIRST_RECHECK_MINUTES)->minutes();
        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame(AutomationRun::STATUS_COMPLETED, $run->refresh()->status);
        $bodies = $this->sentBodies();
        $this->assertCount(1, $bodies);
        $this->assertStringContainsString('https://api.example.com/unsubscribe/', $bodies[0]);
        $this->assertStringNotContainsString('localhost', $bodies[0]);
    }

    public function test_a_send_from_a_dashboard_opened_on_localhost_is_delivered_by_the_scheduler(): void
    {
        config(['app.url' => 'https://api.example.com']);
        $this->makePeople(3);
        $broadcast = $this->makeBroadcast('draft');

        // APP_URL is right, so nothing is refused and no warning shows.
        $this->get(self::LOCAL.'/app/broadcasts', $this->headers())->assertInertia(fn (Assert $inertia) => $inertia->where('emailHold', null));
        $this->post(self::LOCAL."/app/broadcasts/{$broadcast->id}/send", [], $this->headers())->assertRedirect()->assertSessionHasNoErrors();

        // But this request would have linked to http://localhost, so it sends nothing itself.
        Mail::assertNothingSent();
        $this->assertSame(3, $broadcast->recipients()->where('status', 'queued')->count());

        $this->asBackgroundProcess('https://api.example.com');
        $this->artisan('engage:tick')->assertSuccessful();

        $this->assertSame('completed', $broadcast->refresh()->status);
        $bodies = $this->sentBodies();
        $this->assertCount(3, $bodies);
        foreach ($bodies as $body) {
            $this->assertStringContainsString('https://api.example.com/t/o/', $body);
            $this->assertStringNotContainsString('localhost', $body);
        }
    }

    public function test_the_email_channel_never_hands_such_an_email_to_the_provider(): void
    {
        $person = $this->makePeople(1)->sole();
        $this->asBackgroundProcess(self::SCHEMELESS);

        $result = app(EmailChannel::class)->send(
            $this->makeLogEmailChannel($this->workspace),
            $this->makeEmailTemplate($this->workspace),
            $person,
            ['person' => ['first_name' => 'Ada']],
        );

        Mail::assertNothingSent();
        $this->assertSame('failed', $result['message']->status);
        $this->assertSame(app(EmailLinks::class)->notSentReason(self::BROKEN_ROOT), $result['message']->error);
    }

    public function test_the_dashboard_says_email_is_on_hold_on_every_page(): void
    {
        config(['app.url' => self::SCHEMELESS]);

        foreach (['broadcasts', 'automations', 'people'] as $page) {
            $this->get(self::SITE."/app/{$page}", $this->headers())->assertInertia(fn (Assert $inertia) => $inertia
                ->where('emailHold.title', 'Emails are on hold')
                ->where('emailHold.lines.0', fn (string $line): bool => str_contains($line, self::BROKEN_ROOT))
                ->where('emailHold.lines.2', fn (string $line): bool => str_contains($line, 'up to 24 hours') && str_contains($line, 'up to 72')));
        }

        config(['app.url' => 'https://api.example.com']);
        $this->get(self::SITE.'/app/broadcasts', $this->headers())->assertInertia(fn (Assert $inertia) => $inertia->where('emailHold', null));
    }

    public function test_only_an_address_a_reader_can_open_is_let_through(): void
    {
        $links = app(EmailLinks::class);

        foreach ([
            'https://engage.example.com' => true,
            'http://engage.example.com:8080' => true,
            'https://example.com/engage' => true,
            'http://localhost' => false,
            'http://localhost:8000' => false,
            'http://app.localhost' => false,
            'http://127.0.0.1:8000' => false,
            'http://[::1]:8000' => false,
            'http://0.0.0.0' => false,
        ] as $root => $usable) {
            URL::forceRootUrl($root);
            $this->assertSame($usable ? null : $root, $links->unusableRoot(), $root);
        }

        // A host that forces its root URL links to that address from every
        // process, whatever APP_URL says.
        config(['app.url' => self::SCHEMELESS]);
        URL::forceRootUrl('https://engage.example.com');
        $this->assertNull($links->unusableSendingRoot());
    }

    public function test_a_developers_machine_may_link_to_localhost_and_a_deployed_one_may_not(): void
    {
        config(['trigger-engage-server.links.allow_local' => null]);
        $links = app(EmailLinks::class);
        URL::forceRootUrl('http://localhost:8000');

        $this->assertNull($links->unusableRoot(), 'testing');

        $this->app->detectEnvironment(fn () => 'local');
        $this->assertNull($links->unusableRoot(), 'local');

        $this->app->detectEnvironment(fn () => 'production');
        $this->assertSame('http://localhost:8000', $links->unusableRoot());

        $this->app->detectEnvironment(fn () => 'staging');
        $this->assertSame('http://localhost:8000', $links->unusableRoot());

        config(['trigger-engage-server.links.allow_local' => true]);
        $this->assertNull($links->unusableRoot(), 'Allowed by the setting.');
    }

    /**
     * Become a worker or the scheduler: the request Laravel builds for a
     * console command from APP_URL, which the URL generator then links from.
     */
    protected function asBackgroundProcess(string $appUrl): void
    {
        config(['app.url' => $appUrl]);
        (new SetRequestForConsole)->bootstrap($this->app);
    }

    /** @return array<string, string> */
    protected function headers(): array
    {
        return $this->authHeaders($this->workspace, $this->key);
    }

    protected function allPeople(): Segment
    {
        return $this->workspace->segments()->where('type', Segment::TYPE_ALL)->sole();
    }

    /** @return Collection<int, Person> */
    protected function makePeople(int $count)
    {
        return collect(range(1, $count))->map(fn (int $n) => Person::create([
            'workspace_id' => $this->workspace->id,
            'external_id' => "p{$n}",
            'email' => "p{$n}@example.com",
        ]));
    }

    protected function makeBroadcast(string $status): Broadcast
    {
        return $this->workspace->broadcasts()->create([
            'no_goal' => true,
            'name' => 'Town hall',
            'channel' => 'email',
            'segment_id' => $this->allPeople()->id,
            'template_id' => ($this->workspace->templates()->where('channel', 'email')->first() ?? $this->makeEmailTemplate($this->workspace))->id,
            'channel_id' => ($this->workspace->channels()->where('type', 'email')->first() ?? $this->makeLogEmailChannel($this->workspace))->id,
            'status' => $status,
            'body' => '<p>Hello</p>',
            'started_at' => $status === 'draft' ? null : now()->subHour(),
        ]);
    }

    protected function queueRecipients(Broadcast $broadcast, $people): void
    {
        foreach ($people as $person) {
            $broadcast->recipients()->create(['person_id' => $person->id, 'status' => 'queued']);
        }
    }

    /**
     * A welcome that waits a minute before it sends, so the email goes out
     * from the scheduler and not from the request that recorded the sign-up.
     */
    protected function startDelayedWelcome(string $personId): AutomationRun
    {
        $this->makeAutomation($this->workspace, 'customer_sign_up', [
            'nodes' => [
                ['id' => 'trigger', 'type' => 'trigger', 'config' => []],
                ['id' => 'wait', 'type' => 'delay', 'config' => ['minutes' => 1]],
                ['id' => 'send', 'type' => 'send_email', 'config' => [
                    'template_id' => $this->makeEmailTemplate($this->workspace)->id,
                    'channel_id' => $this->makeLogEmailChannel($this->workspace)->id,
                ]],
                ['id' => 'done', 'type' => 'exit', 'config' => []],
            ],
            'edges' => [
                ['from' => 'trigger', 'to' => 'wait'],
                ['from' => 'wait', 'to' => 'send'],
                ['from' => 'send', 'to' => 'done'],
            ],
        ]);

        $this->putJson(self::SITE."/api/v1/people/{$personId}", [
            'attributes' => ['email' => "{$personId}@example.com", 'first_name' => 'Ada'],
        ], $this->headers())->assertOk();
        $this->postJson(self::SITE.'/api/v1/events', [
            'name' => 'customer_sign_up',
            'person_id' => $personId,
            'data' => ['plan' => 'free'],
        ], $this->headers())->assertStatus(202);

        return AutomationRun::query()->latest('id')->firstOrFail();
    }

    /** @return list<string> the HTML of every email handed to the mailer */
    protected function sentBodies(): array
    {
        return Mail::sent(TemplatedMail::class)->map(fn (TemplatedMail $mail): string => (string) $mail->renderedBody)->values()->all();
    }
}
