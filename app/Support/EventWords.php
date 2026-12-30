<?php

namespace TriggerEngage\Server\Support;

/**
 * An event in the words people use for it: `appointment_booked` is "booked a
 * session". The host names them in `trigger-engage-server.insights.event_words`,
 * in the past tense, so that each one reads after both "120 people" and "they
 * haven't". An event nobody named is quoted by its own name.
 */
class EventWords
{
    /** After a person: "120 people booked a session". */
    public static function did(?string $event): string
    {
        return self::named($event) ?? 'did "'.self::plain($event).'"';
    }

    /** After "have" or "haven't": "they haven't booked a session". */
    public static function done(?string $event): string
    {
        return self::named($event) ?? 'done "'.self::plain($event).'"';
    }

    /** On its own, as a label: "Booked a session". */
    public static function title(?string $event): string
    {
        return ucfirst(self::named($event) ?? self::plain($event));
    }

    /** @return array{did: string, done: string, title: string} */
    public static function for(?string $event): array
    {
        return ['did' => self::did($event), 'done' => self::done($event), 'title' => self::title($event)];
    }

    protected static function named(?string $event): ?string
    {
        $words = ((array) config('trigger-engage-server.insights.event_words', []))[$event ?? ''] ?? null;

        return is_string($words) && trim($words) !== '' ? trim($words) : null;
    }

    /** `appointment_booked` as "appointment booked". */
    protected static function plain(?string $event): string
    {
        return trim(str_replace(['_', '-', '.'], ' ', (string) $event));
    }
}
