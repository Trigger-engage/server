<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\BuildsBroadcasts;
use Tests\TestCase;
use TriggerEngage\Server\Events\SubscriptionChanged;
use TriggerEngage\Server\Jobs\ProcessDeliveryWebhook;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\WebhookEvent;
use TriggerEngage\Server\Services\BroadcastOutcomes;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\DeadAddresses;
use TriggerEngage\Server\Services\Ingest;
use TriggerEngage\Server\Services\Subscriptions;

/** People come off email when their address is dead, and only then. */
class DeadAddressTest extends TestCase
{
    use BuildsBroadcasts, RefreshDatabase;

    /** ZeptoMail's answer for an address that isn't one, as it came back in production. */
    protected const REFUSED = 'Mail API error: {"error":{"code":"TM_4001","details":[{"code":"SM_113","message":"Invalid email address","inner_error":{"code":"SMI_116","message":"No valid recipients found"},"target":"to|cc|bcc"}],"message":"Access Denied","request_id":"2d6f.%s"}}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorkspace();
        config(['trigger-engage-server.broadcasts.sync_inline_max' => 1000]);
    }

    protected function bounce(string $address, array $details = [], $at = null, string $subject = 'Confirm your email'): WebhookEvent
    {
        $at ??= now();

        return WebhookEvent::create(['provider' => 'zeptomail', 'provider_event_id' => uniqid('wh', true), 'channel_id' => $this->channel->id, 'created_at' => $at, 'payload' => [
            'event_name' => ['hardbounce'],
            'event_message' => [[
                'email_info' => ['subject' => $subject, 'to' => [['email_address' => ['address' => $address]]], 'processed_time' => $at->toIso8601ZuluString()],
                'event_data' => [['details' => [['time' => $at->toIso8601ZuluString(), ...$details]], 'object' => 'hardbounce']],
                'request_id' => uniqid('req', true),
            ]],
        ]]);
    }

    protected function process(WebhookEvent $event): void
    {
        (new ProcessDeliveryWebhook($event->id))->handle();
    }

    protected function reasons(Person $person): array
    {
        return $person->suppressions()->pluck('reason', 'channel')->all();
    }

    /** A provider that refuses the addresses given, and takes the rest. */
    protected function providerRefusing(array $answers): void
    {
        Mail::extend('picky', fn () => new class($answers) extends AbstractTransport
        {
            public function __construct(private array $answers)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                $to = $message->getEnvelope()->getRecipients()[0]->getAddress();
                if (isset($this->answers[$to])) {
                    throw new \RuntimeException($this->answers[$to]);
                }
            }

            public function __toString(): string
            {
                return 'picky';
            }
        });
        config(['mail.mailers.picky' => ['transport' => 'picky']]);
        $this->channel->update(['driver' => 'picky']);
    }

    public function test_an_address_the_provider_refuses_comes_off_and_the_next_send_skips_it(): void
    {
        [$good, $dead, $unlucky, $unwritable] = $this->people(4);
        $unwritable->update(['email' => 'not an address']);
        $this->providerRefusing([
            $dead->email => sprintf(self::REFUSED, 'a1'),
            // The provider's trouble, not the address's.
            $unlucky->email => 'Mail API error: {"error":{"code":"TM_5001","message":"Sender daily limit reached","request_id":"b2"}}',
        ]);
        $send = function (): array {
            $broadcast = $this->broadcast(['status' => 'draft', 'started_at' => null, 'completed_at' => null]);
            app(BroadcastSender::class)->send($broadcast);

            return [$broadcast, $broadcast->recipients()->orderBy('person_id')->pluck('status')->all()];
        };

        [$first, $statuses] = $send();
        $this->assertSame(['sent', 'failed', 'failed', 'failed'], $statuses);
        $this->assertSame([[], ['email' => 'invalid'], [], ['email' => 'invalid']], collect([$good, $dead, $unlucky, $unwritable])->map(fn ($person) => $this->reasons($person))->all());
        // The report only says we stopped emailing the ones we did stop.
        $this->assertSame([0, 1, 1], app(BroadcastOutcomes::class)->reasons($first)->pluck('removed')->sort()->values()->all());
        $this->assertContains('Email "…" does not comply with addr-spec of RFC 2822.', app(BroadcastOutcomes::class)->reasons($first)->pluck('error'));

        [, $statuses] = $send();
        $this->assertSame(['sent', 'skipped', 'failed', 'skipped'], $statuses);
    }

    public function test_a_bounce_on_the_hosts_own_email_counts_and_so_does_a_shared_address(): void
    {
        Event::fake([SubscriptionChanged::class]);
        [$user, $therapist, $other] = $this->people(3);
        $user->update(['email' => 'Ada@Example.com']);
        $therapist->update(['email' => 'ada@example.com']);

        // "Confirm your email" was sent by the app, not by Trigger Engage.
        $this->process($event = $this->bounce('ada@example.com', ['reason' => 'bad-mailbox']));

        $this->assertSame(['email' => 'bounce'], $this->reasons($user));
        $this->assertSame(['email' => 'bounce'], $this->reasons($therapist));
        $this->assertSame([], $this->reasons($other));
        $this->assertFalse($user->fresh()->isSuppressed('sms'));
        $this->assertNotNull($event->refresh()->processed_at);
        Event::assertDispatchedTimes(SubscriptionChanged::class, 2);
    }

    public function test_the_bounced_recipient_is_the_one_that_comes_off(): void
    {
        [$to, $copied] = $this->people(2);

        $this->process($this->bounce($to->email, ['reason' => 'bad-mailbox', 'bounced_recipient' => strtoupper($copied->email)]));

        $this->assertSame([[], ['email' => 'bounce']], [$this->reasons($to), $this->reasons($copied)]);
    }

    public function test_a_bounce_that_is_about_us_removes_nobody(): void
    {
        $about = [
            ['reason' => 'spam-related'],
            ['reason' => 'policy-related', 'diagnostic_message' => 'smtp;550-5.7.26 This mail has been blocked because the sender is unauthenticated.'],
            ['reason' => 'relaying-issues'],
            ['reason' => 'other', 'diagnostic_message' => 'smtp;554 5.7.1 Service unavailable; client host blocked using Spamhaus'],
        ];
        $people = $this->people(count($about) + 1);
        foreach ($about as $index => $details) {
            $this->process($this->bounce($people[$index]->email, $details));
        }
        // It says "policy", but the mailbox is what doesn't exist.
        $this->process($this->bounce($people->last()->email, ['reason' => 'policy-related', 'diagnostic_message' => 'smtp;550 5.1.1 no such user']));

        $this->assertSame([[], [], [], [], ['email' => 'bounce']], $people->map(fn ($person) => $this->reasons($person))->all());
    }

    public function test_a_new_address_brings_email_back_but_never_for_someone_who_unsubscribed(): void
    {
        [$ada, $tobi, $spam, $same] = $this->people(4);
        app(Subscriptions::class)->setChannel($tobi, 'email', false, 'unsubscribe_link');
        $spam->suppressions()->create(['workspace_id' => $this->workspace->id, 'channel' => 'email', 'reason' => 'complaint']);
        foreach ([$ada, $tobi, $spam, $same] as $person) {
            $this->process($this->bounce($person->email));
        }
        $this->assertSame(['bounce', 'unsubscribe', 'complaint', 'bounce'], collect([$ada, $tobi, $spam, $same])->map(fn ($person) => $this->reasons($person)['email'])->all());

        // The way a host tells us about a new address.
        foreach ([$ada, $tobi, $spam] as $person) {
            app(Ingest::class)->identify($this->workspace, $person->external_id, ['email' => 'new-'.$person->email]);
        }
        app(Ingest::class)->identify($this->workspace, $same->external_id, ['email' => strtoupper($same->email), 'attributes' => ['plan' => 'x']]);

        $this->assertFalse($ada->fresh()->isSuppressed('email'));
        $this->assertSame(['unsubscribe', 'complaint', 'bounce'], collect([$tobi, $spam, $same])->map(fn ($person) => $this->reasons($person)['email'])->all());

        // A late bounce for the address they left says nothing about the new one.
        $this->process($this->bounce('p1@example.com'));
        $this->assertFalse($ada->fresh()->isSuppressed('email'));
    }

    public function test_a_replay_clears_the_dead_addresses_of_the_past_and_respects_what_came_after(): void
    {
        [$bounced, $refused, $workedSince, $vouched, $fine] = $this->people(5);
        $email = fn (Person $person, array $extra = []) => Message::create(['workspace_id' => $this->workspace->id, 'person_id' => $person->id, 'channel' => 'email', 'to_address' => $person->email, 'subject' => 'Hello', 'status' => 'sent', 'sent_at' => now()->subDays(40), ...$extra]);
        $unmatched = ['processed_at' => now(), 'error' => 'No Trigger Engage message matched this event.'];

        $this->bounce($bounced->email, [], now()->subDays(20))->update($unmatched);
        $email($refused, ['status' => 'failed', 'sent_at' => null, 'error' => sprintf(self::REFUSED, 'c3')]);
        $email($fine, ['status' => 'failed', 'sent_at' => null, 'error' => 'Failed to connect to mail server.']);
        // Bounced once, then took an email. Both are stored receipts, so the
        // replay lets go of the delivery before it reads it again.
        $this->bounce($workedSince->email, [], now()->subDays(20))->update($unmatched);
        $later = $email($workedSince, ['sent_at' => now()->subDays(5), 'status' => 'delivered', 'delivered_at' => now()->subDays(5), 'provider_message_id' => 'r-later']);
        WebhookEvent::create(['provider' => 'zeptomail', 'provider_event_id' => 'later', 'channel_id' => $this->channel->id, 'processed_at' => now(), 'payload' => [
            'event_name' => ['email_delivered'],
            'event_message' => [['email_info' => ['subject' => 'Hello', 'to' => [['email_address' => ['address' => $workedSince->email]]]], 'event_data' => [['details' => [['time' => now()->subDays(5)->toIso8601ZuluString()]], 'object' => 'email_delivered']], 'request_id' => 'r-later']],
        ]]);
        // Someone checked this one and switched it back on.
        $this->bounce($vouched->email, [], now()->subDays(20))->update($unmatched);
        app(DeadAddresses::class)->remove($this->workspace->id, $vouched->email, 'bounce', now()->subDays(20));
        app(Subscriptions::class)->setChannel($vouched, 'email', true, 'dashboard');

        $this->artisan('engage:replay-receipts', ['--dry-run' => true])
            ->expectsOutputToContain('3 are hard bounces')
            ->expectsOutputToContain('2 people would come off')
            ->assertSuccessful();
        $this->assertSame(0, $bounced->suppressions()->count());

        $this->artisan('engage:replay-receipts')->expectsOutputToContain('2 people came off')->assertSuccessful();
        $this->assertSame([['email' => 'bounce'], ['email' => 'invalid'], [], [], []], collect([$bounced, $refused, $workedSince, $vouched, $fine])->map(fn ($person) => $this->reasons($person))->all());
        $this->assertSame('delivered', $later->refresh()->status);

        $this->artisan('engage:replay-receipts')->expectsOutputToContain('0 people came off')->assertSuccessful();

        // It bounces again after someone vouched for it, so it is dead after all.
        $this->travel(1)->minutes();
        $this->process($this->bounce($vouched->email));
        $this->assertSame(['email' => 'bounce'], $this->reasons($vouched));
    }

    public function test_the_preview_says_when_bounces_are_not_being_reported(): void
    {
        $this->artisan('engage:replay-receipts', ['--dry-run' => true])->expectsOutputToContain('No ZeptoMail webhooks are stored')->assertSuccessful();

        WebhookEvent::create(['provider' => 'zeptomail', 'provider_event_id' => 'open', 'channel_id' => $this->channel->id, 'payload' => ['event_name' => ['email_open'], 'event_message' => []]]);

        $this->artisan('engage:replay-receipts', ['--dry-run' => true])->expectsOutputToContain('has not told us about a single hard bounce')->assertSuccessful();
    }

    public function test_the_dashboard_shows_who_came_off_and_warns_when_no_bounce_is_reported(): void
    {
        $people = $this->people(3);
        app(DeadAddresses::class)->remove($this->workspace->id, $people[0]->email, 'invalid', now());
        app(DeadAddresses::class)->remove($this->workspace->id, $people[1]->email, 'invalid', now());
        $people[1]->suppressions()->update(['created_at' => now()->subDays(60)]);
        $props = fn (string $url) => $this->get($url, $this->headers)->assertOk()->viewData('page')['props'];

        $this->assertSame(['total' => 2, 'recent' => 1, 'unreported' => null], $props('/app/subscriptions')['dead_addresses']);
        $this->assertEqualsCanonicalizing(['p1', 'p2'], collect($props('/app/people?email=dead')['people']['data'])->pluck('external_id')->all());
        $this->assertCount(3, $props('/app/people')['people']['data']);

        Message::insert(array_fill(0, 1000, ['workspace_id' => $this->workspace->id, 'person_id' => $people[2]->id, 'channel' => 'email', 'to_address' => $people[2]->email, 'status' => 'sent', 'sent_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()]));
        $this->assertSame(1000, $props('/app/subscriptions')['dead_addresses']['unreported']);

        app(DeadAddresses::class)->remove($this->workspace->id, $people[2]->email, 'bounce', now());
        $this->assertNull($props('/app/subscriptions')['dead_addresses']['unreported']);
    }

    public function test_a_host_that_has_not_migrated_yet_still_blocks_and_unblocks(): void
    {
        [$ada] = $this->people(1);
        Schema::table('suppressions', fn ($table) => $table->dropColumn('address'));
        Schema::table('people', fn ($table) => $table->dropColumn('email_ok_at'));

        $this->process($this->bounce($ada->email));
        $this->assertSame(['email' => 'bounce'], $this->reasons($ada));
        app(Subscriptions::class)->setChannel($ada->fresh(), 'email', true, 'dashboard');
        $this->assertSame([], $this->reasons($ada));

        $this->process($this->bounce($ada->email));
        $ada->fresh()->update(['email' => 'new@example.com']);
        $this->assertSame([], $this->reasons($ada));
    }
}
