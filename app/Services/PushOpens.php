<?php

namespace TriggerEngage\Server\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Workspace;

/**
 * Push opens, as the app or the browser reports them.
 *
 * Expo publishes no engagement webhook, so the only one who knows a push was
 * tapped is the app it opened; a browser push is the same, with the web page
 * the click opened. Every push carries `trigger_engage_message_id` in its
 * data; the app (or the page) sends that id back, and this stamps the
 * message, with where it was opened.
 *
 * A push has one interaction, the tap: it opens the app and follows the
 * push's link in the same moment. So a tap is both the open and the click,
 * and an A/B test led by either metric reads the same number.
 */
class PushOpens
{
    /** Where a push can be opened: a phone app, or a browser notification. */
    public const VIA = ['app', 'browser'];

    /**
     * Record a tap on a push. Only the first tap counts; later ones, and a
     * replay of the same report, change nothing.
     *
     * With $externalId, the message must have been sent to that person: an
     * app can only report opens of its own signed-in person's pushes, so a
     * guessed message id records nothing.
     *
     * $via says where: `app` or `browser`. A push that reached a phone and a
     * browser is opened once, wherever that happened first.
     *
     * @return bool|null true when this was the first open, false when the push was already opened, null when there is no such push for this person
     */
    public function record(Workspace $workspace, int $messageId, ?string $externalId = null, ?CarbonInterface $openedAt = null, ?string $via = null): ?bool
    {
        return DB::transaction(function () use ($workspace, $messageId, $externalId, $openedAt, $via): ?bool {
            $message = Message::query()
                ->where('workspace_id', $workspace->id)
                ->where('channel', 'push')
                ->whereKey($messageId)
                ->with('person:id,external_id')
                ->lockForUpdate()
                ->first();

            if (! $message || ($externalId !== null && $message->person?->external_id !== $externalId)) {
                return null;
            }

            if ($message->opened_at) {
                return false;
            }

            $at = $this->clamp($message, $openedAt);
            $message->forceFill([
                'opened_at' => $at,
                'opened_via' => in_array($via, self::VIA, true) ? $via : null,
                'clicked_at' => $message->clicked_at ?? $at,
            ])->save();

            return true;
        });
    }

    /**
     * An app may report a tap late (it was offline), so it can say when the
     * tap happened. Never before the push went out, never in the future.
     */
    protected function clamp(Message $message, ?CarbonInterface $openedAt): Carbon
    {
        $now = Carbon::now();
        if (! $openedAt) {
            return $now;
        }

        $at = Carbon::instance($openedAt);
        $earliest = $message->sent_at ?? $message->created_at;

        if ($at->greaterThan($now)) {
            return $now;
        }

        return $earliest && $at->lessThan($earliest) ? Carbon::instance($earliest) : $at;
    }
}
