<?php

namespace TriggerEngage\Server\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;
use TriggerEngage\Server\Services\EmailLinks;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'trigger-engage::app';

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'backLink' => filled(config('trigger-engage-server.back_link.url')) ? [
                'url' => (string) config('trigger-engage-server.back_link.url'),
                'label' => (string) (config('trigger-engage-server.back_link.label') ?: 'your app'),
            ] : null,
            // Set while email is held back because its links would not open
            // for the reader; the layout shows it on every page.
            'emailHold' => fn () => app(EmailLinks::class)->holdNotice(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // A newly created key, shown once.
                'issued' => fn () => $request->session()->get('issued'),
            ],
        ];
    }
}
