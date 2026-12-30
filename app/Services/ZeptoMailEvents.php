<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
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
 * mail Trigger Engage did not send are recorded as unmatched and left alone,
 * except a hard bounce: a dead address is dead whoever wrote to it.
 */
class ZeptoMailEvents
{
    public function __construct(protected DeadAddresses $dead) {}

    /**
     * $block is false when the receipt has already blocked the person once:
     * somebody may have unblocked them since, and that has to stand. $remove
     * is false when the caller takes dead addresses off the list itself.
     *
     * @return array{matched: int, unmatched: int}
     */
    public function apply(WebhookEvent $event, bool $block = true, bool $remove = true): array
    {
        $payload = $event->payload ?? [];
        $names = $this->names($event);
        $channel = Channel::query()->find($event->channel_id);
        $counts = ['matched' => 0, 'unmatched' => 0];

        foreach ($this->list($payload['event_message'] ?? []) as $entry) {
            $kind = $this->kind($names, $entry);
            $message = $kind && $channel ? $this->find($channel, $entry) : null;

            if ($block && $remove && $channel && $kind === 'bounced') {
                $this->removeAddress($channel, $entry, $event, $message);
            }

            if (! $message) {
                $counts['unmatched']++;

                continue;
            }

            $counts['matched']++;
            $this->record($message, $kind, $this->happenedAt($entry, $event, $message), $block);
        }

        return $counts;
    }

    /**
     * Take back what stored receipts did to messages, so a replay can put each
     * one on the right email: the request id that ties later receipts to a
     * message, and a delivery or bounce. Opens stay, because most of them came
     * from the pixel in the email and not from a receipt.
     *
     * @param  array<int, string>  $requestIds
     */
    public function forget(array $requestIds): int
    {
        $tied = fn () => Message::query()->where('channel', 'email')->whereIn('provider_message_id', $requestIds);

        $tied()->whereIn('status', ['delivered', 'bounced'])->update(['status' => 'sent', 'delivered_at' => null, 'bounced_at' => null]);

        return $tied()->update(['provider_message_id' => null]);
    }

    /**
     * The request ids in one stored webhook.
     *
     * @return array<int, string>
     */
    public function requestIds(WebhookEvent $event): array
    {
        return collect($this->list($event->payload['event_message'] ?? []))
            ->map(fn ($entry) => is_array($entry) ? (string) ($entry['request_id'] ?? '') : '')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The addresses a stored webhook says are dead, and when it said so.
     *
     * @return array<int, array{address: string, at: CarbonInterface}>
     */
    public function deadAddresses(WebhookEvent $event): array
    {
        $names = $this->names($event);

        return collect($this->list($event->payload['event_message'] ?? []))
            ->filter(fn ($entry) => is_array($entry) && $this->kind($names, $entry) === 'bounced' && $this->isTheAddress($entry))
            ->map(fn (array $entry) => ['address' => (string) $this->bouncedAddress($entry), 'at' => $this->happenedAt($entry, $event)])
            ->filter(fn (array $dead) => $dead['address'] !== '')
            ->values()
            ->all();
    }

    public function isHardBounce(WebhookEvent $event): bool
    {
        $names = $this->names($event);

        return collect($this->list($event->payload['event_message'] ?? []))
            ->contains(fn ($entry) => is_array($entry) && $this->kind($names, $entry) === 'bounced');
    }

    protected function removeAddress(Channel $channel, array $entry, WebhookEvent $event, ?Message $message): void
    {
        $address = $this->bouncedAddress($entry) ?? $message?->to_address;

        if (filled($address) && $this->isTheAddress($entry)) {
            $this->dead->remove($channel->workspace_id, $address, 'bounce', $this->happenedAt($entry, $event, $message));
        }
    }

    /** Whether this bounce is about the address, or about us. */
    protected function isTheAddress(array $entry): bool
    {
        return DeadAddresses::isTheAddress(collect($this->details($entry))
            ->map(fn (array $details) => ($details['reason'] ?? '').' '.($details['diagnostic_message'] ?? ''))
            ->implode(' '));
    }

    /** An email can have several recipients, and the bounce names the one it is about. */
    protected function bouncedAddress(array $entry): ?string
    {
        $info = is_array($entry['email_info'] ?? null) ? $entry['email_info'] : [];
        $named = collect($this->details($entry))->pluck('bounced_recipient')->push($info['bounced_recipient'] ?? null)
            ->first(fn ($address) => is_string($address) && str_contains($address, '@'));

        return $named ? strtolower(trim($named)) : $this->recipient($info);
    }

    /** @return array<int, array<string, mixed>> */
    protected function details(array $entry): array
    {
        return collect($this->list($entry['event_data'] ?? []))
            ->flatMap(fn ($data) => is_array($data) ? $this->list($data['details'] ?? []) : [])
            ->filter(fn ($details) => is_array($details))
            ->values()
            ->all();
    }

    protected function names(WebhookEvent $event): string
    {
        return strtolower(implode(' ', Arr::wrap($event->payload['event_name'] ?? [])));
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

    protected function record(Message $message, string $kind, CarbonInterface $at, bool $block): void
    {
        // First, so nothing that goes wrong below can leave somebody who
        // reported us as spam still getting email. A replayed receipt can be
        // weeks old, and the person may have a new address by now: only the
        // one it was about is blocked.
        if ($block && $kind === 'complaint' && $message->person
            && strcasecmp(trim((string) $message->person->email), trim((string) $message->to_address)) === 0) {
            $message->person->suppressions()->updateOrCreate(
                ['workspace_id' => $message->workspace_id, 'channel' => 'email'],
                ['reason' => 'complaint']
            );
        }

        $updates = match ($kind) {
            'delivered' => in_array($message->status, ['queued', 'sending', 'sent'], true)
                ? ['status' => 'delivered', 'delivered_at' => $message->delivered_at ?? $at]
                : [],
            'opened' => ['opened_at' => $message->opened_at ?? $at],
            'clicked' => ['clicked_at' => $message->clicked_at ?? $at, 'opened_at' => $message->opened_at ?? $at],
            'bounced' => ['status' => 'bounced', 'bounced_at' => $message->bounced_at ?? $at],
            'complaint' => ['complained_at' => $message->complained_at ?? $at, 'unsubscribed_at' => $message->unsubscribed_at ?? $at],
            // A soft bounce is temporary: ZeptoMail retries, and a later
            // delivered or hard bounce event settles it.
            default => [],
        };

        // complained_at is missing on a host that hasn't migrated yet.
        $updates = array_intersect_key($updates, $message->getAttributes());
        if ($updates) {
            $message->update($updates);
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

    /**
     * A time ZeptoMail sent, in the app's own timezone. ZeptoMail writes UTC
     * and the database holds the app's local time with no zone beside it, so
     * an unconverted time compares hours early: in Lagos every receipt looked
     * for an email sent an hour before it was, and took an older one with the
     * same subject when there was one.
     */
    protected function time(mixed $value): ?CarbonImmutable
    {
        if (blank($value)) {
            return null;
        }

        return rescue(fn () => CarbonImmutable::parse(is_numeric($value) ? '@'.(int) ((int) $value > 9_999_999_999 ? $value / 1000 : $value) : (string) $value)
            ->setTimezone(config('app.timezone')), null, false);
    }

    /**
     * When it happened, as ZeptoMail tells it, or when the receipt reached us.
     * Never before the email went out and never in the future.
     */
    protected function happenedAt(array $entry, WebhookEvent $event, ?Message $message = null): CarbonInterface
    {
        $at = $this->time($this->details($entry)[0]['time'] ?? null)
            ?? CarbonImmutable::instance($event->created_at ?? now());

        if ($message?->sent_at && $at->lt($message->sent_at)) {
            return CarbonImmutable::instance($message->sent_at);
        }

        return $at->isFuture() ? CarbonImmutable::now() : $at;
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
