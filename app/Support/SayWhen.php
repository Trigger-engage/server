<?php

namespace TriggerEngage\Server\Support;

use Carbon\CarbonInterface;
use TriggerEngage\Server\Models\Workspace;

/** A moment the way people say it, on the workspace's clock: "tomorrow at 9:00am". */
class SayWhen
{
    public static function timezone(?Workspace $workspace): string
    {
        return $workspace?->timezone ?: config('app.timezone');
    }

    public static function at(CarbonInterface $time, string $timezone): string
    {
        $time = $time->copy()->setTimezone($timezone);
        $today = now()->setTimezone($timezone);

        $day = match (true) {
            $time->isSameDay($today) => 'today',
            $time->isSameDay($today->copy()->addDay()) => 'tomorrow',
            $time->isSameDay($today->copy()->subDay()) => 'yesterday',
            $time->year === $today->year => 'on '.$time->format('l, j F'),
            default => 'on '.$time->format('l, j F Y'),
        };

        return $day.' at '.$time->format('g:ia');
    }

    /** "Lagos time", from "Africa/Lagos". */
    public static function place(string $timezone): string
    {
        return str_replace('_', ' ', last(explode('/', $timezone))).' time';
    }
}
