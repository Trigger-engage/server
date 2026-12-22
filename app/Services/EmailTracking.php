<?php

namespace TriggerEngage\Server\Services;

use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use TriggerEngage\Server\Models\Message;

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

    public function recordOpen(int $messageId): void
    {
        Message::query()->whereKey($messageId)->whereNull('opened_at')->update(['opened_at' => now()]);
    }

    /** A click means the email was opened, even when images were blocked. */
    public function recordClick(int $messageId): void
    {
        Message::query()->whereKey($messageId)->whereNull('clicked_at')->update(['clicked_at' => now()]);
        $this->recordOpen($messageId);
    }
}
