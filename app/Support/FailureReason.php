<?php

namespace TriggerEngage\Server\Support;

use Illuminate\Support\Collection;

/**
 * Groups the reasons recipients were skipped or failed.
 *
 * Providers put something unique in every refusal (ZeptoMail a request_id,
 * others a message id or the address), so the same failure for 60 people
 * used to read as 60 different ones.
 */
class FailureReason
{
    /** The reason with everything unique to one person taken out. */
    public static function normalize(?string $error): ?string
    {
        if (blank($error)) {
            return null;
        }

        return trim((string) preg_replace([
            // "request_id":"…", request-id: …, trace_id=…
            '/(["\']?(?:request|trace|message|correlation|transaction)[_\- ]?id["\']?\s*[:=]\s*)(["\'])[^"\']*\2/i',
            '/((?:request|trace|message|correlation|transaction)[_\- ]?id\s*[:=]\s*)[\w.\-@<>]+/i',
            '/(?<=^Email ")[^"]*(?=" does not comply)/',
            '/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/',
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i',
            '/\b(?=[\w\-]*\d)(?=[\w\-]*[a-z])[\w\-]{20,}\b/i',
            '/\b\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+\-]\d{2}:?\d{2})?/',
            '/\s+/',
        ], ['$1$2…$2', '$1…', '…', '…', '…', '…', '…', ' '], $error));
    }

    /**
     * What the provider said, out of the JSON it said it in: "Mail API error:
     * {"error":{"message":"…"}}" becomes the message. Null when there is
     * nothing plainer than the error itself.
     */
    public static function plain(?string $error): ?string
    {
        $start = strpos((string) $error, '{');
        $body = $start === false ? null : json_decode(substr((string) $error, $start), true);

        if (! is_array($body)) {
            return null;
        }

        $said = collect([data_get($body, 'error.details.0.message'), data_get($body, 'error.message'), data_get($body, 'message'), data_get($body, 'errors.0.message')])
            ->filter(fn ($text) => is_string($text) && trim($text) !== '')
            ->map(fn (string $text) => rtrim(trim($text), '.'))
            ->unique()
            ->take(2);

        return $said->isEmpty() ? null : $said->implode('. ').'.';
    }

    /**
     * Rows of {status, error, total, removed} as one row per reason, biggest
     * first. `removed` is how many of them no longer get email because their
     * address isn't a real one.
     *
     * @param  iterable<object>  $rows
     * @return Collection<int, array{status: string, error: string|null, plain: string|null, removed: int, total: int}>
     */
    public static function group(iterable $rows): Collection
    {
        $groups = [];
        foreach ($rows as $row) {
            $error = self::normalize($row->error);
            $key = $row->status.'|'.$error;
            $groups[$key] ??= ['status' => $row->status, 'error' => $error, 'plain' => self::plain($row->error), 'removed' => 0, 'total' => 0];
            $groups[$key]['total'] += (int) $row->total;
            $groups[$key]['removed'] += (int) ($row->removed ?? 0);
        }

        return collect(array_values($groups))
            ->sortBy([['total', 'desc'], ['status', 'asc'], ['error', 'asc']])
            ->values();
    }
}
