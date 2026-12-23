<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Whether the links Trigger Engage puts in an email (the click redirect, the
 * open image, unsubscribe, preferences) will open for the person reading it.
 *
 * They are built by Laravel's URL generator. In a web request that takes the
 * address the request came in on. A queue worker or the scheduler has no
 * request, so Laravel builds one from APP_URL, and an APP_URL with no scheme
 * ("api.example.com") is read as a path on localhost: every link then starts
 * with http://localhost/api.example.com. A test send from the dashboard looks
 * fine while everything sent in the background carries dead links.
 *
 * So email is held, not sent, while that address is one only the server
 * itself can open.
 */
class EmailLinks
{
    /**
     * A held automation email looks again after a minute, in time for the
     * next scheduler run: when only this process's address was the problem
     * (an API call that came in on localhost), that run sends it.
     */
    public const FIRST_RECHECK_MINUTES = 1;

    /** After that it looks every five minutes, so a long hold stays cheap. */
    public const RECHECK_MINUTES = 5;

    /** When report() last wrote to the log, so a busy worker writes one line a minute. */
    protected float $reportedAt = 0.0;

    /** The address links built in this process start with. */
    public function root(): string
    {
        return rtrim((string) URL::to('/'), '/');
    }

    /**
     * The address links start with when a worker or the scheduler sends,
     * worked out the way Laravel does for a console command.
     *
     * @see SetRequestForConsole
     */
    public function backgroundRoot(): string
    {
        // A host that forces its root URL does so in a service provider, for
        // every process, so that address is the background one too.
        if ($this->root() !== rtrim((string) request()->root(), '/')) {
            return $this->root();
        }

        $uri = (string) config('app.url', 'http://localhost');
        $components = parse_url($uri) ?: [];
        $server = isset($components['path'])
            ? ['SCRIPT_FILENAME' => $components['path'], 'SCRIPT_NAME' => $components['path']]
            : [];

        return rtrim(Request::create($uri, 'GET', [], [], [], $server)->root(), '/');
    }

    /** This process's address when a reader could not open it, else null. */
    public function unusableRoot(): ?string
    {
        return $this->unusable($this->root());
    }

    /**
     * The background address when a reader could not open it, else null:
     * what a send is refused on and what the dashboard warns about.
     *
     * Only the background address counts here. Most email leaves from a
     * worker or the scheduler, and an email that this request would have sent
     * itself with a bad address of its own (a dashboard opened on localhost)
     * is held by the send job and goes out from the scheduler instead.
     */
    public function unusableSendingRoot(): ?string
    {
        return $this->unusable($this->backgroundRoot());
    }

    /**
     * What the dashboard shows on every page while email is held.
     *
     * @return array{title: string, lines: list<string>}|null
     */
    public function holdNotice(): ?array
    {
        $root = $this->unusableSendingRoot();

        if ($root === null) {
            return null;
        }

        $broadcastHours = max(1, (int) config('trigger-engage-server.broadcasts.give_up_after_hours', 24));
        $automationHours = max(1, (int) config('trigger-engage-server.stalled_runs.give_up_after_hours', 72));

        return [
            'title' => 'Emails are on hold',
            'lines' => [
                "Links in an email sent right now would start with {$root}, which only opens on the server itself. "
                    .'Trigger Engage is keeping emails back so nobody gets one with dead links. Push and SMS are going out as usual.',
                'To fix it, set APP_URL in the server\'s .env to this site\'s full address, starting with https://, '
                    .'and run php artisan config:cache if you cache your config. Waiting emails then send by themselves.',
                "Broadcast emails wait up to {$broadcastHours} hours and automation emails up to {$automationHours}. "
                    .'After that they are marked as failed so they don\'t arrive late.',
            ],
        ];
    }

    /** Why a send, a retry or a winner was refused before anything was queued. */
    public function sendRefusal(string $root): string
    {
        return "Nothing was sent. Links in this email would start with {$root}, which only opens on the server itself, so everyone would get dead buttons. "
            .'Set APP_URL in the server\'s .env to this site\'s full address, starting with https://, then try again.';
    }

    /** Shown on an automation step that is waiting. */
    public function waitingReason(string $root): string
    {
        return "Waiting to send. Links in this email would start with {$root}, which only opens on the server itself. "
            .'It goes out by itself once APP_URL is this site\'s full address.';
    }

    /** Shown on an automation step that waited too long to still be worth sending. */
    public function gaveUpReason(int $hours): string
    {
        return "Not sent: this email waited over {$hours} hours for links that work, so it was held back rather than arriving late.";
    }

    /** The error on a message that reached the email channel unguarded. */
    public function notSentReason(string $root): string
    {
        return "Not sent: links in this email would start with {$root}, which only opens on the server itself. "
            .'Set APP_URL to this site\'s full address.';
    }

    /** One log line a minute at most, however many emails are held. */
    public function report(string $root): void
    {
        if (microtime(true) - $this->reportedAt < 60) {
            return;
        }

        $this->reportedAt = microtime(true);

        Log::error("Trigger Engage is holding email: its links would start with [{$root}], which only opens on this server. Set APP_URL to this site's full public address (https://...), rebuild the config cache and restart any queue workers.");
    }

    protected function unusable(string $root): ?string
    {
        $parts = parse_url($root) ?: [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return $root;
        }

        return $this->isThisMachine($host) && ! $this->allowsLocal() ? $root : null;
    }

    protected function isThisMachine(string $host): bool
    {
        return $host === 'localhost'
            || Str::endsWith($host, '.localhost')
            || $host === '0.0.0.0'
            || $host === '::1'
            || Str::startsWith($host, '127.');
    }

    /**
     * A developer's own machine sends to a local mailbox, where a localhost
     * link is the right one. Unset, that is the local and testing
     * environments; the setting decides it either way for anything else.
     */
    protected function allowsLocal(): bool
    {
        $setting = config('trigger-engage-server.links.allow_local');

        return $setting === null
            ? app()->environment(['local', 'testing'])
            : (bool) $setting;
    }
}
