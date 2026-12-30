<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Workspace;

/**
 * Replies to emails Trigger Engage sent.
 *
 * A reply lands in the host app's own inbox, so the host tells us about each
 * email it receives and this works out whether it answers one of ours: same
 * address, and the subject we sent behind a "Re:". Nothing of what the person
 * wrote is passed in or kept.
 */
class EmailReplies
{
    /** A reply later than this is a new conversation, not an answer. */
    protected const WITHIN_DAYS = 60;

    protected const REPLY = '/^\s*(?:(?:re|aw|sv|antw)\s*(?:\[\d+\])?\s*:\s*)+/i';

    /** @return Message|null the message it answers, or null when it isn't one of ours */
    public function record(Workspace $workspace, string $from, string $subject, ?CarbonInterface $at = null): ?Message
    {
        if (! preg_match(self::REPLY, $subject)) {
            return null;
        }

        $about = trim((string) preg_replace(self::REPLY, '', $subject));
        $from = strtolower(trim($from));
        if ($about === '' || $from === '') {
            return null;
        }

        $at = $at ? Carbon::instance($at)->setTimezone(config('app.timezone')) : Carbon::now();
        $message = Message::query()
            ->where('workspace_id', $workspace->id)
            ->where('channel', 'email')
            ->whereRaw('lower(to_address) = ?', [$from])
            ->whereRaw('lower(subject) = ?', [mb_strtolower($about)])
            ->whereNotNull('sent_at')
            ->whereBetween('sent_at', [$at->copy()->subDays(self::WITHIN_DAYS), $at])
            ->latest('sent_at')
            ->latest('id')
            ->first();

        // The column is missing on a host that hasn't migrated yet.
        if ($message && array_key_exists('replied_at', $message->getAttributes()) && $message->replied_at === null) {
            // Nobody answers an email they haven't opened.
            $message->update([
                'replied_at' => $at,
                'opened_at' => $message->opened_at ?? $at,
                'human_opened_at' => $message->human_opened_at ?? $at,
            ]);
        }

        return $message;
    }
}
