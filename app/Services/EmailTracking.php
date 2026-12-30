<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\MessageClick;

/**
 * Opens and clicks for email, recorded by Trigger Engage itself so they work
 * through any provider. At send time every web link is pointed at a signed
 * redirect and a 1x1 image is added; both write to the message row.
 *
 * Only the copy that goes out is changed. The body stored on the message stays
 * as written, so opening it in the dashboard never counts as an open.
 */
class EmailTracking
{
    public function opensEnabled(): bool
    {
        return (bool) config('trigger-engage-server.tracking.opens', true);
    }

    public function clicksEnabled(): bool
    {
        return (bool) config('trigger-engage-server.tracking.clicks', true);
    }

    public function apply(string $html, Message $message): string
    {
        if ($this->clicksEnabled()) {
            $html = $this->wrapLinks($html, $message);
        }

        if ($this->opensEnabled()) {
            $html = $this->addPixel($html, $message);
        }

        return $html;
    }

    public function wrapLinks(string $html, Message $message): string
    {
        return (string) preg_replace_callback(
            '/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/is',
            function (array $match) use ($message): string {
                $url = html_entity_decode(trim($match[3]), ENT_QUOTES | ENT_HTML5);

                if (! $this->trackable($url)) {
                    return $match[0];
                }

                return $match[1].$match[2].e($this->clickUrl($message, $url)).$match[2];
            },
            $html
        );
    }

    public function addPixel(string $html, Message $message): string
    {
        $pixel = '<img src="'.e($this->openUrl($message)).'" width="1" height="1" alt="" style="display:block;width:1px;height:1px;border:0;opacity:0" />';

        if (preg_match('/<\/body\s*>/i', $html)) {
            return (string) preg_replace('/<\/body\s*>/i', $pixel.'$0', $html, 1);
        }

        return $html.$pixel;
    }

    public function openUrl(Message $message): string
    {
        return URL::signedRoute('tracking.open', ['message' => $message->id]);
    }

    public function clickUrl(Message $message, string $url): string
    {
        return URL::signedRoute('tracking.click', ['message' => $message->id, 'u' => $url]);
    }

    /**
     * Web links only. The unsubscribe and preference links are left alone so
     * leaving a list never counts as a click, and template placeholders that
     * did not render are left for the reader to see as they are.
     */
    protected function trackable(string $url): bool
    {
        if (! preg_match('#^https?://#i', $url) || Str::contains($url, ['{{', '}}'])) {
            return false;
        }

        $prefix = trim((string) config('trigger-engage-server.routes.unsubscribe_prefix'), '/');
        $own = array_map(
            fn (string $path) => url(trim($prefix.'/'.$path, '/')),
            ['unsubscribe/', 'preferences/', 't/']
        );

        return ! Str::startsWith($url, $own);
    }

    /**
     * Opens and clicks this soon after the send are a mail server checking the
     * email on its way in, not somebody reading it.
     */
    public const AUTOMATIC_WITHIN_SECONDS = 10;

    /**
     * Clicks kept per message, a person's and a scanner's apart so that one
     * can't use up the other's. More than this is a machine, or a test.
     */
    protected const MAX_CLICKS_KEPT = 50;

    /** Mail scanners, link checkers and scripts, by a part of their user agent. */
    protected const MACHINES = [
        'bot', 'crawl', 'spider', 'scan', 'preview', 'headless', 'python', 'curl', 'wget', 'go-http', 'java/', 'okhttp',
        'libwww', 'barracuda', 'proofpoint', 'mimecast', 'symantec', 'safelinks', 'messagelabs', 'trendmicro', 'fireeye',
    ];

    /**
     * $userAgent is null when it isn't known, which is taken as a person. A
     * $probe is a HEAD request: a link checker's, never a reader's.
     */
    public function recordOpen(int $messageId, ?string $userAgent = null, bool $probe = false): void
    {
        $this->stamp($messageId, 'opened_at');

        if (! $this->looksAutomatic($messageId, $userAgent, $probe)) {
            $this->stamp($messageId, 'human_opened_at');
        }
    }

    /** A click means the email was opened, even when images were blocked. */
    public function recordClick(int $messageId, ?string $url = null, ?string $userAgent = null, bool $probe = false): void
    {
        $automatic = $this->looksAutomatic($messageId, $userAgent, $probe);

        // A scanner follows every link in the email. Counting that as a click
        // would make a filtered inbox look like the keenest reader.
        if (! $automatic) {
            $this->stamp($messageId, 'clicked_at');
        }
        $this->stamp($messageId, 'opened_at');

        if (! $automatic) {
            $this->stamp($messageId, 'human_opened_at');
        }
        if ($url !== null) {
            $this->keepClick($messageId, $url, $automatic);
        }
    }

    /**
     * A link as it is stored and grouped: without its fragment, and with the
     * value of anything personal in it (a token, an address, an id) blanked
     * out. Otherwise one button would show up once per person who pressed it.
     */
    public static function linkFor(string $url): string
    {
        $url = Str::before($url, '#');
        $query = Str::contains($url, '?') ? Str::after($url, '?') : '';
        $base = Str::before($url, '?');

        if ($query === '') {
            return rtrim($base, '/') ?: $base;
        }

        $kept = collect(explode('&', $query))->filter()->map(function (string $pair): string {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $plain = rawurldecode($value);
            $personal = strlen($plain) > 40 || Str::contains($plain, '@') || preg_match('/^\d{3,}$/', $plain)
                || preg_match('/(^|[_\-])(token|signature|sig|expires|email|phone|user|person|secret|key|hash|id)($|[_\-])/i', $key);

            return $personal ? $key.'=…' : $pair;
        });

        return (rtrim($base, '/') ?: $base).'?'.$kept->implode('&');
    }

    protected function stamp(int $messageId, string $column): void
    {
        Message::query()->whereKey($messageId)->whereNull($column)->update([$column => now()]);
    }

    protected function keepClick(int $messageId, string $url, bool $automatic): void
    {
        if (MessageClick::query()->where('message_id', $messageId)->where('automatic', $automatic)->count() >= self::MAX_CLICKS_KEPT) {
            return;
        }

        $link = self::linkFor($url);
        MessageClick::query()->create([
            'message_id' => $messageId,
            'broadcast_id' => BroadcastRecipient::query()->where('message_id', $messageId)->value('broadcast_id'),
            'url' => $link,
            'url_key' => sha1($link),
            'automatic' => $automatic,
            'clicked_at' => now(),
        ]);
    }

    /**
     * Whether a machine opened or clicked. Apple Mail loads every image on its
     * own servers, read or not, and gives only "Mozilla/5.0" as its name.
     */
    protected function looksAutomatic(int $messageId, ?string $userAgent, bool $probe): bool
    {
        if ($probe) {
            return true;
        }

        if ($userAgent !== null) {
            // Cubot is a make of phone, not a bot.
            $agent = str_replace('cubot', '', strtolower(trim($userAgent)));
            if ($agent === '' || $agent === 'mozilla/5.0' || Str::contains($agent, self::MACHINES)) {
                return true;
            }
        }

        $sentAt = Message::query()->whereKey($messageId)->first(['id', 'sent_at'])?->sent_at;

        return $sentAt !== null && abs(now()->getTimestamp() - $sentAt->getTimestamp()) < self::AUTOMATIC_WITHIN_SECONDS;
    }
}
