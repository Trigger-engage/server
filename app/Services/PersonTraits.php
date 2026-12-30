<?php

namespace TriggerEngage\Server\Services;

use TriggerEngage\Server\Models\Person;

/**
 * The groups a broadcast's results are split by. Mailbox provider always;
 * the rest come from profile properties the host names in
 * `trigger-engage-server.insights.groups`.
 */
class PersonTraits
{
    public const MAILBOX = 'mailbox';

    protected const MAILBOXES = [
        'Gmail' => ['gmail.com', 'googlemail.com'],
        'Yahoo' => ['yahoo.', 'ymail.com', 'rocketmail.com', 'aol.com'],
        'Outlook' => ['outlook.', 'hotmail.', 'live.', 'msn.com'],
        'iCloud' => ['icloud.com', 'me.com', 'mac.com'],
    ];

    /** @return array<string, string> key => the heading the report gives it */
    public function headings(string $channel): array
    {
        $headings = collect($this->groups())->mapWithKeys(fn (array $group) => [$group['key'] => $group['label'] ?? $group['key']])->all();

        return $channel === 'email' ? [...$headings, self::MAILBOX => 'Mailbox'] : $headings;
    }

    /** @return array<string, string> key => the group this person is in */
    public function of(Person $person, string $channel, ?string $address = null): array
    {
        $traits = [];
        foreach ($this->groups() as $group) {
            $traits[$group['key']] = $this->place($group, data_get($person->properties(), $group['attribute']));
        }

        if ($channel === 'email') {
            $traits[self::MAILBOX] = self::mailbox($address ?? (string) $person->email);
        }

        return $traits;
    }

    public static function mailbox(string $address): string
    {
        $domain = strtolower(substr((string) strrchr($address, '@'), 1));

        foreach (self::MAILBOXES as $name => $domains) {
            foreach ($domains as $match) {
                if (str_ends_with($match, '.') ? str_starts_with($domain, $match) : $domain === $match) {
                    return $name;
                }
            }
        }

        return 'Other';
    }

    /**
     * A property's value as a group name: through `buckets` (for a number: the
     * first one whose `max` it doesn't pass), through `values` (a name per
     * value), or as it is. Someone without the property is "Not known": a
     * newsletter reader with no order count hasn't placed zero orders.
     *
     * @param  array<string, mixed>  $group
     */
    protected function place(array $group, mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Not known';
        }

        if (isset($group['buckets'])) {
            foreach ($group['buckets'] as $bucket) {
                if (! array_key_exists('max', $bucket) || (float) $value <= (float) $bucket['max']) {
                    return (string) $bucket['label'];
                }
            }
        }

        if (isset($group['values'])) {
            $key = is_bool($value) ? (string) (int) $value : (string) $value;

            return (string) ($group['values'][$key] ?? $group['otherwise'] ?? 'Not known');
        }

        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 60) : 'Not known';
    }

    /** @return array<int, array<string, mixed>> */
    protected function groups(): array
    {
        return array_values(array_filter(
            (array) config('trigger-engage-server.insights.groups', []),
            fn ($group) => is_array($group) && isset($group['key'], $group['attribute']) && preg_match('/^[a-z0-9_]+$/', (string) $group['key'])
        ));
    }
}
