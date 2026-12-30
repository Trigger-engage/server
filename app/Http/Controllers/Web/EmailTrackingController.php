<?php

namespace TriggerEngage\Server\Http\Controllers\Web;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use TriggerEngage\Server\Http\Controllers\Controller;
use TriggerEngage\Server\Services\EmailTracking;

/**
 * The open pixel and click redirect added to every email. Both are signed, so
 * the redirect can only ever send someone to a link that was in the email.
 * Recording never gets in the reader's way: a deleted message or a failed
 * write still serves the image or follows the link.
 */
class EmailTrackingController extends Controller
{
    /** A transparent 1x1 GIF. */
    protected const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function __construct(protected EmailTracking $tracking) {}

    public function open(Request $request, int $message): Response
    {
        rescue(fn () => $this->tracking->recordOpen($message, (string) $request->userAgent(), $request->isMethod('HEAD')), report: false);

        return response(base64_decode(self::PIXEL), 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    public function click(Request $request, int $message): RedirectResponse
    {
        $url = (string) $request->query('u');
        abort_unless(preg_match('#^https?://#i', $url), 404);

        rescue(fn () => $this->tracking->recordClick($message, $url, (string) $request->userAgent(), $request->isMethod('HEAD')), report: false);

        return redirect()->away($url);
    }
}
