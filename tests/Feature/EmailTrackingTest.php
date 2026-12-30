<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsWorkspaces;
use Tests\TestCase;
use TriggerEngage\Server\Engine\Channels\EmailChannel;
use TriggerEngage\Server\Jobs\ProcessDeliveryWebhook;
use TriggerEngage\Server\Mail\TemplatedMail;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\WebhookEvent;

class EmailTrackingTest extends TestCase
{
    use BuildsWorkspaces, RefreshDatabase;

    protected function sendOne(): array
    {
        Mail::fake();
        [$workspace] = $this->makeWorkspace();
        $channel = $this->makeLogEmailChannel($workspace);
        $template = $this->makeEmailTemplate(
            $workspace,
            'Your session notes',
            '<p>Hi {{ person.first_name }}. <a href="https://mytherapist.ng/book?a=1&amp;b=2">Book a session</a>'
                .' <a href="mailto:hello@mytherapist.ng">Write to us</a> <a href="#top">Top</a></p>'
        );
        $person = Person::create(['workspace_id' => $workspace->id, 'external_id' => 'u1', 'email' => 'ada@example.com', 'attributes' => ['first_name' => 'Ada']]);

        $result = app(EmailChannel::class)->send($channel, $template, $person, ['person' => ['first_name' => 'Ada']]);

        return [$workspace, $channel, $result['message'], $person];
    }

    protected function sentBody(): string
    {
        $body = null;
        Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use (&$body): bool {
            $body = $mail->renderedBody;

            return true;
        });

        return (string) $body;
    }

    public function test_sent_email_carries_tracked_links_and_an_open_pixel_but_the_stored_body_does_not(): void
    {
        [, , $message] = $this->sendOne();
        $body = $this->sentBody();

        $this->assertStringContainsString('/t/o/'.$message->id, $body);
        $this->assertStringContainsString('/t/c/'.$message->id, $body);
        $this->assertStringContainsString(e('u='.urlencode('https://mytherapist.ng/book?a=1&b=2')), $body);
        $this->assertStringContainsString('href="mailto:hello@mytherapist.ng"', $body);
        $this->assertStringContainsString('href="#top"', $body);
        $this->assertMatchesRegularExpression('#/unsubscribe/'.$message->id.'\?#', $body, 'The unsubscribe link is left as it is.');
        $this->assertLessThan(strpos($body, '</body>'), strpos($body, '/t/o/'));

        $stored = $message->refresh()->body;
        $this->assertStringNotContainsString('/t/o/', $stored);
        $this->assertStringNotContainsString('/t/c/', $stored);
    }

    public function test_tracking_can_be_turned_off(): void
    {
        config(['trigger-engage-server.tracking.opens' => false, 'trigger-engage-server.tracking.clicks' => false]);
        $this->sendOne();
        $body = $this->sentBody();

        $this->assertStringNotContainsString('/t/o/', $body);
        $this->assertStringNotContainsString('/t/c/', $body);
    }

    public function test_the_pixel_records_the_first_open_only(): void
    {
        [, , $message] = $this->sendOne();
        $url = URL::signedRoute('tracking.open', ['message' => $message->id]);

        $this->travelTo(now()->addHour());
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/gif');
        $first = $message->refresh()->opened_at;
        $this->assertNotNull($first);

        $this->travelTo(now()->addHour());
        $this->get($url)->assertOk();
        $this->assertTrue($first->equalTo($message->refresh()->opened_at));

        $this->get(route('tracking.open', ['message' => $message->id]))->assertForbidden();
    }

    public function test_a_click_redirects_and_counts_as_an_open_too(): void
    {
        [, , $message] = $this->sendOne();
        $target = 'https://mytherapist.ng/book?a=1&b=2';
        $this->travel(5)->minutes();

        $this->get(URL::signedRoute('tracking.click', ['message' => $message->id, 'u' => $target]))->assertRedirect($target);

        $message->refresh();
        $this->assertNotNull($message->clicked_at);
        $this->assertNotNull($message->opened_at);

        $tampered = str_replace(urlencode('mytherapist.ng'), urlencode('evil.example'), URL::signedRoute('tracking.click', ['message' => $message->id, 'u' => $target]));
        $this->get($tampered)->assertForbidden();
    }

    public function test_a_click_on_a_deleted_message_still_reaches_the_link(): void
    {
        $target = 'https://mytherapist.ng/';

        $this->get(URL::signedRoute('tracking.click', ['message' => 999999, 'u' => $target]))->assertRedirect($target);
    }

    protected function zepto(array $payload, string $key, int $channelId, string $how = 'signature'): TestResponse
    {
        $json = json_encode($payload);
        $headers = ['CONTENT_TYPE' => 'application/json'];

        if ($how === 'signature') {
            $headers['HTTP_PRODUCER_SIGNATURE'] = 'ts='.(time() * 1000).';s='.rawurlencode(base64_encode(hash_hmac('sha256', $json, $key, true))).';s-algorithm=HmacSHA256';
        } elseif ($how === 'header') {
            $headers['HTTP_AUTHORIZATION'] = $key;
        }

        return $this->call('POST', "/api/v1/webhooks/zeptomail/{$channelId}", [], [], [], $headers, $json);
    }

    protected function zeptoEvent(string $name, string $object, string $requestId, string $to = 'Ada@Example.com', string $subject = 'Your session notes'): array
    {
        return [
            'event_name' => [$name],
            'event_message' => [[
                'email_info' => [
                    'client_reference' => null,
                    'subject' => $subject,
                    'to' => [['email_address' => ['address' => $to, 'name' => 'Ada']]],
                    'processed_time' => now()->toIso8601String(),
                    'object' => 'email',
                ],
                'event_data' => [['details' => [['time' => now()->toIso8601String()]], 'object' => $object]],
                'request_id' => $requestId,
            ]],
            'mailagent_key' => 'agent',
            'webhook_request_id' => uniqid('wh', true),
        ];
    }

    public function test_zeptomail_webhook_needs_the_key(): void
    {
        [, $channel] = $this->sendOne();

        $this->zepto($this->zeptoEvent('email_open', 'email_open', 'r1'), 'wrong', $channel->id)->assertUnauthorized();

        config(['trigger-engage-server.email_webhook_key' => 'k-from-env']);
        $this->zepto($this->zeptoEvent('email_open', 'email_open', 'r1'), 'wrong', $channel->id)->assertUnauthorized();
        $this->zepto($this->zeptoEvent('email_open', 'email_open', 'r1'), 'k-from-env', $channel->id, 'none')->assertUnauthorized();
        $this->zepto($this->zeptoEvent('email_open', 'email_open', 'r1'), 'k-from-env', $channel->id)->assertAccepted();
    }

    public function test_zeptomail_events_find_their_message_and_fill_in_delivery_opens_and_clicks(): void
    {
        [, $channel, $message] = $this->sendOne();
        $channel->update(['credentials' => ['webhook_token' => 'channel-key']]);

        $this->zepto($this->zeptoEvent('email_delivered', 'email_delivered', 'req-1'), 'channel-key', $channel->id)->assertAccepted();
        $message->refresh();
        $this->assertSame('delivered', $message->status);
        $this->assertNotNull($message->delivered_at);
        $this->assertSame('req-1', $message->provider_message_id, 'The first match stores ZeptoMail\'s request id.');

        // Later events find it by request id, even with a different subject.
        $this->zepto($this->zeptoEvent('email_link_click', 'email_link_click', 'req-1', 'ada@example.com', 'something else'), 'channel-key', $channel->id, 'header')->assertAccepted();
        $message->refresh();
        $this->assertNotNull($message->clicked_at);
        $this->assertNotNull($message->opened_at);
    }

    public function test_a_hard_bounce_suppresses_the_address_and_a_soft_bounce_does_not(): void
    {
        [, $channel, $message, $person] = $this->sendOne();
        $channel->update(['credentials' => ['webhook_token' => 'channel-key']]);

        $this->zepto($this->zeptoEvent('softbounce', 'softbounce', 'req-2'), 'channel-key', $channel->id)->assertAccepted();
        $this->assertSame('sent', $message->refresh()->status);
        $this->assertSame(0, $person->suppressions()->count());

        $this->zepto($this->zeptoEvent('hardbounce', 'hardbounce', 'req-2'), 'channel-key', $channel->id)->assertAccepted();
        $this->assertSame('bounced', $message->refresh()->status);
        $this->assertSame('bounce', $person->suppressions()->sole()->reason);
    }

    public function test_events_for_mail_trigger_engage_did_not_send_are_noted_and_left_alone(): void
    {
        [, $channel, $message] = $this->sendOne();
        $channel->update(['credentials' => ['webhook_token' => 'channel-key']]);

        $this->zepto($this->zeptoEvent('email_open', 'email_open', 'req-9', 'someone@else.com', 'Reset your password'), 'channel-key', $channel->id)->assertAccepted();

        $event = WebhookEvent::query()->where('provider', 'zeptomail')->sole();
        $this->assertNotNull($event->processed_at);
        $this->assertSame('No Trigger Engage message matched this event.', $event->error);
        $this->assertNull($message->refresh()->opened_at);
    }

    public function test_the_same_webhook_twice_is_recorded_once(): void
    {
        [, $channel] = $this->sendOne();
        $channel->update(['credentials' => ['webhook_token' => 'channel-key']]);
        $event = $this->zeptoEvent('email_open', 'email_open', 'req-3');

        $this->zepto($event, 'channel-key', $channel->id)->assertAccepted();
        $this->zepto($event, 'channel-key', $channel->id)->assertAccepted();

        $this->assertSame(1, WebhookEvent::query()->count());
        $this->assertSame(1, Message::query()->whereNotNull('opened_at')->count());
    }

    public function test_the_webhook_answers_before_the_event_is_processed(): void
    {
        [, $channel] = $this->sendOne();
        $channel->update(['credentials' => ['webhook_token' => 'channel-key']]);
        Bus::fake();

        $this->zepto($this->zeptoEvent('email_open', 'email_open', 'req-4'), 'channel-key', $channel->id)->assertAccepted();

        Bus::assertDispatchedAfterResponse(ProcessDeliveryWebhook::class);
        $this->assertSame(1, WebhookEvent::query()->count());
    }
}
