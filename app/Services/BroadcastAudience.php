<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use TriggerEngage\Server\Engine\Channels\PushChannel;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\Channel;

/**
 * Who a draft broadcast would actually reach, counted before it is sent.
 * The composer and the MCP server both ask here.
 */
class BroadcastAudience
{
    /**
     * Pre-send audience estimate: of the segment's current members, how many
     * will actually receive this channel and how many will be skipped (missing
     * destination, unsubscribed/suppressed). Counts overlap-safe: `sendable`
     * is the distinct complement, not total minus the sum.
     *
     * @return array{total: int, sendable: int, no_destination: int, suppressed: int, unsubscribed_from_topic: int}
     */
    public function estimate(Broadcast $broadcast): array
    {
        [$hasDestination, $suppressed] = $this->predicates($broadcast);

        // One conditional-aggregation pass instead of four COUNTs — the index
        // page calls this for every draft. no_destination and suppressed may
        // overlap on the same person; only `sendable` is overlap-safe.
        //
        // toBase(): first() on the BelongsToMany would add the segment_person
        // pivot columns beside these aggregates, which MySQL rejects under
        // ONLY_FULL_GROUP_BY (its default). SQLite allows it, so only MySQL
        // ever showed the error.
        $row = $broadcast->segment->people()->toBase()->selectRaw(
            'count(*) as total'
            .", coalesce(sum(case when {$hasDestination} and not {$suppressed} then 1 else 0 end), 0) as sendable"
            .", coalesce(sum(case when not {$hasDestination} then 1 else 0 end), 0) as no_destination"
            .", coalesce(sum(case when {$suppressed} then 1 else 0 end), 0) as suppressed",
            [$broadcast->channel, $broadcast->channel]
        )->first();

        $preview = [
            'total' => (int) ($row->total ?? 0),
            'sendable' => (int) ($row->sendable ?? 0),
            'no_destination' => (int) ($row->no_destination ?? 0),
            'suppressed' => (int) ($row->suppressed ?? 0),
            'unsubscribed_from_topic' => 0,
        ];

        // A topic opt-out is checked by SendBroadcastRecipient after the channel
        // suppression; two more counts, only for a broadcast that has a topic.
        $topic = $broadcast->subscription_topic_id ? $broadcast->subscriptionTopic : null;
        if ($topic) {
            $subscriptions = app(Subscriptions::class);
            $preview['unsubscribed_from_topic'] = $subscriptions
                ->whereUnsubscribedFrom($broadcast->segment->people(), $topic)->count();
            $preview['sendable'] = $this->sendable($broadcast)->count();
        }

        return $preview;
    }

    /** The segment's members this broadcast can actually reach. */
    public function sendable(Broadcast $broadcast): BelongsToMany
    {
        [$hasDestination, $suppressed] = $this->predicates($broadcast);
        $topic = $broadcast->subscription_topic_id ? $broadcast->subscriptionTopic : null;

        return $broadcast->segment->people()
            ->whereRaw($hasDestination)
            ->whereRaw("not {$suppressed}", [$broadcast->channel])
            ->when($topic, fn ($query) => $query->whereNot(fn ($query) => app(Subscriptions::class)->whereUnsubscribedFrom($query, $topic)));
    }

    /**
     * SQL for "has somewhere to send to" and "is suppressed" (one binding: the
     * channel).
     *
     * @return array{string, string}
     */
    protected function predicates(Broadcast $broadcast): array
    {
        // Destination predicates mirror SendBroadcastRecipient exactly — it
        // skips on blank($address), so '' must count as missing, and push
        // resolves attributes.onesignal_external_id ?? external_id (anonymous
        // profiles have a NULL external_id since the anonymous-identity
        // migration, so push CAN lack a destination).
        $channel = $broadcast->channelConfiguration;
        // The broadcast pages load the channel without its credentials, and
        // whether an Expo channel reaches browsers too depends on them.
        if ($channel?->driver === 'expo' && ! array_key_exists('credentials', $channel->getAttributes())) {
            $channel = Channel::query()->find($channel->getKey()) ?? $channel;
        }
        // Expo pushes need tokens on the profile, browser pushes a Web Push
        // subscription; the [0] probe works on both MySQL and SQLite without
        // dialect-specific length functions. A subscription on a push service
        // off the allowlist still counts here and is skipped at send time.
        $phones = "json_extract(people.attributes, '$.expo_push_tokens[0]') is not null"
            ." or json_extract(people.attributes, '$.expo_push_token') is not null";
        $browsers = "json_extract(people.attributes, '$.web_push_subscriptions[0].endpoint') is not null"
            ." or json_extract(people.attributes, '$.web_push_subscriptions.endpoint') is not null";
        $reachesBrowsers = app(PushChannel::class)->reachesBrowsers($channel);

        $hasDestination = match (true) {
            $broadcast->channel === 'email' => "(people.email is not null and people.email <> '')",
            $broadcast->channel === 'sms' => "(people.phone is not null and people.phone <> '')",
            $channel?->driver === 'webpush' => "({$browsers})",
            $channel?->driver === 'expo' => $reachesBrowsers ? "({$phones} or {$browsers})" : "({$phones})",
            default => "((people.external_id is not null and people.external_id <> '')"
                ." or json_extract(people.attributes, '$.onesignal_external_id') is not null)",
        };

        $suppressed = '(people.unsubscribed_at is not null or exists ('
            .'select 1 from suppressions where suppressions.person_id = people.id'
            ." and suppressions.channel in (?, 'all')))";

        return [$hasDestination, $suppressed];
    }
}
