<?php

namespace TriggerEngage\Server\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;
use TriggerEngage\Server\Engine\Channels\EmailChannel;
use TriggerEngage\Server\Engine\Channels\PushChannel;
use TriggerEngage\Server\Engine\Channels\SmsChannel;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\EmailLinks;
use TriggerEngage\Server\Services\PersonTraits;
use TriggerEngage\Server\Services\Subscriptions;

class SendBroadcastRecipient implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [30, 300];

    public function __construct(public int $recipientId) {}

    public function handle(EmailChannel $email, SmsChannel $sms, PushChannel $push, EmailLinks $links): void
    {
        $recipient = BroadcastRecipient::query()->with(['person', 'broadcast.template', 'broadcast.channelConfiguration', 'broadcast.segment', 'broadcast.variants'])->find($this->recipientId);
        if (! $recipient) {
            return;
        }

        // Paused: leave the recipient queued, and unpausing sends it. A retry
        // of this job still holds its claim from the first attempt, so it
        // hands that back.
        if ($recipient->broadcast->isPaused()) {
            if ($this->attempts() > 1) {
                BroadcastRecipient::query()->whereKey($recipient->id)->where('status', 'sending')->update(['status' => 'queued']);
            }

            return;
        }

        // Waiting for the hour this person usually opens at: engage:tick
        // sends it then.
        if ($recipient->send_after?->isFuture()) {
            return;
        }

        // Before the claim, so the recipient stays queued and engage:tick
        // sends it once links in the email open for the reader again.
        if ($recipient->broadcast->channel === 'email' && ($root = $links->unusableRoot()) !== null) {
            $links->report($root);

            return;
        }

        if (! $this->claim($recipient)) {
            return;
        }

        $broadcast = $recipient->broadcast;
        $person = $recipient->person;
        if ($person->isSuppressed($broadcast->channel)) {
            $recipient->update(['status' => 'skipped', 'error' => 'Person is suppressed for this channel.']);
            $this->completeIfFinished($broadcast);

            return;
        }

        if (! app(Subscriptions::class)->allowsTopic($person, $broadcast->subscription_topic_id)) {
            $recipient->update(['status' => 'skipped', 'error' => 'Person unsubscribed from this topic.']);
            $this->completeIfFinished($broadcast);

            return;
        }

        $address = match ($broadcast->channel) {
            'email' => $person->email,
            'sms' => $person->phone,
            // Channel-aware: an Expo channel needs tokens on the profile (or,
            // with VAPID keys, a browser subscription), a Web Push channel a
            // browser subscription. A person without one is an expected skip,
            // not a failure.
            default => $push->destinationFor($person, $broadcast->channelConfiguration),
        };
        if (blank($address)) {
            $recipient->update(['status' => 'skipped', 'error' => 'Person has no delivery destination.']);
            $this->completeIfFinished($broadcast);

            return;
        }

        $message = $recipient->message ?: Message::query()->create([
            'workspace_id' => $broadcast->workspace_id,
            'person_id' => $person->id,
            'template_id' => $broadcast->template_id,
            'subscription_topic_id' => $broadcast->subscription_topic_id,
            'channel' => $broadcast->channel,
            'to_address' => $address,
            'status' => 'queued',
        ]);
        $recipient->update(['message_id' => $message->id]);
        $context = ['person' => $person->toContext(), 'broadcast' => ['id' => $broadcast->id, 'name' => $broadcast->name, 'variant' => $recipient->variant], 'segment' => ['id' => $broadcast->segment->public_id, 'name' => $broadcast->segment->name]];
        $template = $broadcast->messageTemplate($recipient->variant);
        $result = match ($broadcast->channel) {
            'sms' => $sms->send($broadcast->channelConfiguration, $template, $person, $context, null, $message),
            'push' => $push->send($broadcast->channelConfiguration, $template, $person, $context, null, $message),
            default => $email->send($broadcast->channelConfiguration, $template, $person, $context, null, $message),
        };

        $message->refresh();
        $recipient->update($result && $message->status === 'sent'
            ? ['status' => 'sent', 'sent_at' => now(), 'error' => null]
            : ['status' => 'failed', 'error' => $message->error ?? 'Delivery failed.']);
        // On its own, after the send is recorded: failing to note someone's
        // groups must never look like a failed send, or be retried as one.
        if ($recipient->status === 'sent' && array_key_exists('traits', $recipient->getAttributes())) {
            rescue(fn () => $recipient->update(['traits' => app(PersonTraits::class)->of($person, $broadcast->channel, $address)]));
        }
        $this->completeIfFinished($broadcast);
    }

    /**
     * Take the recipient for this job. A queued row is claimed with a
     * conditional update, so when two jobs exist for it (engage:tick
     * re-dispatched one a backed-up queue still held, or two ticks overlap on
     * a sync queue) only one sends. A row already `sending` belongs to the job
     * that claimed it, and only that job's own retry may carry on with it.
     */
    protected function claim(BroadcastRecipient $recipient): bool
    {
        if ($recipient->status === 'sending') {
            return $this->attempts() > 1;
        }

        if ($recipient->status !== 'queued') {
            return false;
        }

        $claimed = BroadcastRecipient::query()
            ->whereKey($recipient->id)
            ->where('status', 'queued')
            ->update(['status' => 'sending', 'error' => null]);

        if ($claimed) {
            $recipient->forceFill(['status' => 'sending', 'error' => null])->syncOriginal();
        }

        return $claimed > 0;
    }

    protected function completeIfFinished(Broadcast $broadcast): void
    {
        app(BroadcastSender::class)->completeIfFinished($broadcast->id);
    }

    public function failed(Throwable $exception): void
    {
        $recipient = BroadcastRecipient::query()->find($this->recipientId);
        if (! $recipient) {
            return;
        }

        $recipient->update(['status' => 'failed', 'error' => $exception->getMessage()]);
        $this->completeIfFinished($recipient->broadcast);
    }
}
