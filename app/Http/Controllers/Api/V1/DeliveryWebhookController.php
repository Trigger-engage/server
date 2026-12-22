<?php

namespace TriggerEngage\Server\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use TriggerEngage\Server\Http\Controllers\Controller;
use TriggerEngage\Server\Jobs\ProcessDeliveryWebhook;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\WebhookEvent;

class DeliveryWebhookController extends Controller
{
    public function termii(Request $request, Channel $channel): JsonResponse
    {
        abort_unless($channel->driver === 'termii' && $channel->type === 'sms', 404);
        $secret = $channel->credentials['secret_key'] ?? null;
        $expected = hash_hmac('sha512', $request->getContent(), (string) $secret);

        abort_unless(filled($secret) && hash_equals($expected, (string) $request->header('X-Termii-Signature')), 401);

        return $this->accept($channel, 'termii', (string) ($request->input('id') ?? $request->input('message_id')), $request->all());
    }

    public function onesignal(Request $request, Channel $channel): JsonResponse
    {
        abort_unless($channel->driver === 'onesignal' && $channel->type === 'push', 404);
        $expected = 'Bearer '.($channel->credentials['webhook_token'] ?? '');

        abort_unless(filled($channel->credentials['webhook_token'] ?? null)
            && hash_equals($expected, (string) $request->header('Authorization')), 401);

        return $this->accept(
            $channel,
            'onesignal',
            (string) ($request->input('event.id') ?? Str::uuid()),
            $request->all()
        );
    }

    /**
     * ZeptoMail signs each webhook with the Mail Agent's authentication key
     * (header producer-signature: ts=…;s=<base64 HMAC-SHA256>;s-algorithm=…).
     * A webhook can instead carry a fixed Authorization header. Either must
     * match the channel's webhook token, or TRIGGER_ENGAGE_EMAIL_WEBHOOK_KEY
     * for a channel that sends through the host app's mailer.
     */
    public function zeptomail(Request $request, Channel $channel): JsonResponse
    {
        abort_unless($channel->type === 'email', 404);
        $key = (string) (filled($channel->credentials['webhook_token'] ?? null)
            ? $channel->credentials['webhook_token']
            : config('trigger-engage-server.email_webhook_key'));

        abort_unless($key !== '' && ($this->zeptoSigned($request, $key) || $this->zeptoAuthorized($request, $key)), 401);

        $payload = $request->json()->all() ?: $request->all();

        return $this->accept(
            $channel,
            'zeptomail',
            (string) ($payload['webhook_request_id'] ?? hash('sha256', $request->getContent())),
            $payload
        );
    }

    protected function zeptoSigned(Request $request, string $key): bool
    {
        parse_str(str_replace(';', '&', (string) $request->header('producer-signature')), $parts);
        $signature = (string) ($parts['s'] ?? '');

        if ($signature === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $key, true));

        return hash_equals($expected, $signature) || hash_equals($expected, rawurldecode($signature));
    }

    protected function zeptoAuthorized(Request $request, string $key): bool
    {
        $header = (string) $request->header('Authorization');

        return $header !== '' && (hash_equals($key, $header) || hash_equals('Bearer '.$key, $header));
    }

    protected function accept(Channel $channel, string $provider, string $eventId, array $payload): JsonResponse
    {
        abort_if(blank($eventId), 422, 'Provider event id is required.');

        $event = WebhookEvent::query()->firstOrCreate(
            ['provider' => $provider, 'provider_event_id' => $eventId],
            ['channel_id' => $channel->id, 'payload' => $payload]
        );

        // Answer first, process after. A host on the sync queue would
        // otherwise run the job inside this request, and ZeptoMail gives up
        // after a few seconds and reports the webhook as failing. The event
        // row is already saved, so nothing is lost if processing fails.
        if ($event->wasRecentlyCreated) {
            ProcessDeliveryWebhook::dispatchAfterResponse($event->id);
        }

        return response()->json(['accepted' => true], 202);
    }
}
