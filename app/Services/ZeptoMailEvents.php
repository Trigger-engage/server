<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\WebhookEvent;

/**
 * ZeptoMail's email webhooks: delivered, opened, clicked, hard and soft
 * bounces and spam complaints.
 *
 * ZeptoMail is usually reached through a mail transport that keeps neither
 * the request id it returns nor any reference we pass, so an event is matched
 * to its message by, in order: the request id once a message has one, a
 * "te-<id>" client reference, then the recipient and subject of the latest
 * email sent to them. The first match stores the request id, so later events
 * for the same email go straight to it.
 *
 * The same Mail Agent often carries the host app's own email too. Events for
 * mail Trigger Engage did not send are recorded as unmatched and left alone.
 */
class ZeptoMailEvents
{
    /** @return array{matched: int, unmatched: int} */
    public function apply(WebhookEvent $event): array
    {
        $payload = $event->payload ?? [];
        $names = strtolower(implode(' ', Arr::wrap($payload['event_name'] ?? [])));
        $channel = Channel::query()->find($event->channel_id);
        $counts = ['matched' => 0, 'unmatched' => 0];

        foreach ($this->list($payload['event_message'] ?? []) as $entry) {
            $kind = $this->kind($names, $entry);
            $message = $kind && $channel ? $this->find($channel, $entry) : null;

            if (! $message) {
                $counts['unmatched']++;

                continue;
            }

            $counts['matched']++;
            $this->record($message, $kind);
        }

        return $counts;
    }

    /** delivered, opened, clicked, bounced, soft_bounce, complaint or null. */
    public function kind(string $names, array $entry): ?string
    {
        $objects = collect($this->list($entry['event_data'] ?? []))
            ->map(fn ($data) => is_array($data) ? (string) ($data['object'] ?? '') : '')
            ->implode(' ');
        $text = strtolower($names.' '.$objects);

        return match (true) {
            Str::contains($text, ['click']) => 'clicked',
            Str::contains($text, ['open']) => 'opened',
            Str::contains($text, ['softbounce', 'soft_bounce', 'soft bounce']) => 'soft_bounce',
            Str::contains($text, ['bounce']) => 'bounced',
            Str::contains($text, ['fbl', 'complaint', 'spam']) => 'complaint',
            Str::contains($text, ['deliver']) => 'delivered',
            default => null,
        };
    }

    protected function find(Channel $channel, array $entry): ?Message
    {
        $info = is_array($entry['email_info'] ?? null) ? $entry['email_info'] : [];
        $requestId = (string) ($entry['request_id'] ?? '');
        $emails = Message::query()->where('workspace_id', $channel->workspace_id)->where('channel', 'email');

        if ($requestId !== '' && $found = (clone $emails)->where('provider_message_id', $requestId)->first()) {
            return $found;
        }

        if (preg_match('/^te-(\d+)$/', (string) ($info['client_reference'] ?? ''), $match)
            && $found = (clone $emails)->whereKey((int) $match[1])->first()) {
            return $this->remember($found, $requestId);
        }

        $to = $this->recipient($info);
        $subject = (string) ($info['subject'] ?? '');

        if ($to === null || $subject === '') {
            return null;
        }

        $found = (clone $emails)
            ->whereRaw('lower(to_address) = ?', [$to])
            ->where('subject', $subject)
            ->whereNotNull('sent_at')
            ->when($this->time($info['processed_time'] ?? null), fn ($query, $time) => $query->where('sent_at', '<=', $time->addMinutes(10)))
            ->when($requestId !== '', fn ($query) => $query->whereNull('provider_message_id'))
            ->latest('sent_at')
            ->latest('id')
            ->first();

        return $found ? $this->remember($found, $requestId) : null;
    }

    protected function record(Message $message, string $kind): void
    {
        $updates = match ($kind) {
            'delivered' => in_array($message->status, ['queued', 'sending', 'sent'], true)
                ? ['status' => 'delivered', 'delivered_at' => $message->delivered_at ?? now()]
                : [],
            'opened' => ['opened_at' => $message->opened_at ?? now()],
            'clicked' => ['clicked_at' => $message->clicked_at ?? now(), 'opened_at' => $message->opened_at ?? now()],
            'bounced' => ['status' => 'bounced', 'bounced_at' => $message->bounced_at ?? now()],
            'complaint' => ['unsubscribed_at' => $message->unsubscribed_at ?? now()],
            // A soft bounce is temporary: ZeptoMail retries, and a later
            // delivered or hard bounce event settles it.
            default => [],
        };

        if ($updates) {
            $message->update($updates);
        }

        if (in_array($kind, ['bounced', 'complaint'], true) && $message->person) {
            $message->person->suppressions()->updateOrCreate(
                ['workspace_id' => $message->workspace_id, 'channel' => 'email'],
                ['reason' => $kind === 'bounced' ? 'bounce' : 'complaint']
            );
        }
    }

    protected function remember(Message $message, string $requestId): Message
    {
        if ($requestId !== '' && blank($message->provider_message_id)) {
            $message->update(['provider_message_id' => $requestId]);
        }

        return $message;
    }

    protected function recipient(array $info): ?string
    {
        foreach ($this->list($info['to'] ?? []) as $to) {
            $address = is_array($to) ? Arr::get($to, 'email_address.address', $to['address'] ?? null) : null;

            if (is_array(Arr::get($to, 'email_address')) && array_is_list($to['email_address'])) {
                $address = Arr::get($to, 'email_address.0.address');
            }

            if (filled($address)) {
                return strtolower(trim((string) $address));
            }
        }

        return null;
    }

    protected function time(mixed $value): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }

        return rescue(fn () => CarbonImmutable::parse(is_numeric($value) ? '@'.(int) ((int) $value > 9_999_999_999 ? $value / 1000 : $value) : (string) $value), null, false);
    }

    /**
     * ZeptoMail sends some fields as a list and some as a single object;
     * accept both.
     *
     * @return array<int, mixed>
     */
    protected function list(mixed $value): array
    {
        if (! is_array($value) || $value === []) {
            return [];
        }

        return array_is_list($value) ? $value : [$value];
    }
}
