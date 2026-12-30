<?php

namespace TriggerEngage\Server\Mcp\Tools\Drafts\Concerns;

use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastVariant;
use TriggerEngage\Server\Services\BroadcastVariants;

/**
 * A/B tests on broadcast drafts for the drafting tools: the same versions,
 * leader metric, test group and automatic winner the composer's A/B panel
 * sets, stored through the same BroadcastVariants::sync().
 *
 * Needs DraftsContent alongside it (checkedContent() validates each version).
 */
trait DraftsAbTests
{
    protected const AB_TEST_FORMAT = 'Send 2–4 versions of the message, each to a weighted share of the audience, and see which one '
        .'people open or click. {"versions": [{"weight": 50}, {"weight": 50, "subject": "…"}], "leader_by": "opened"|"clicked"|"converted", '
        .'"test_group_percent": 20, "send_winner_after_hours": 4, "steer_every_hours": 6}. versions[0] is version A: the broadcast\'s own content, so it '
        .'takes only a weight (change A with the top-level subject, preheader and body). B–D set the subject, preheader or body '
        .'they test; a field they leave out sends A\'s. leader_by defaults to converted when the broadcast has a goal, else opened for email and clicked for SMS and push (converted needs a goal). '
        .'test_group_percent sends the versions to that share of the audience first and holds everyone else back for the '
        .'winner; leave it out to send every version to its full share at once. send_winner_after_hours (needs a test group) '
        .'sends the winning version to the held people that many hours after sending, but only if it clearly won (95% confidence); '
        .'otherwise nothing is sent and a person picks. Without it a person picks the winner on the delivery report. '
        .'steer_every_hours (needs a test group, instead of send_winner_after_hours) sends the rest in growing waves that many '
        .'hours apart, more and more of them with the version doing better, and everyone left the winner once one is clear. When updating, a key left out keeps '
        .'its current value, so {"test_group_percent": 10} changes only the test group. null turns the A/B test off.';

    /** @return array<string, array<string, mixed>> */
    protected function abTestProperty(): array
    {
        return ['ab_test' => ['type' => ['object', 'null'], 'description' => self::AB_TEST_FORMAT]];
    }

    /** @return array<string, mixed> */
    protected function abTestRules(): array
    {
        return [
            'ab_test' => ['sometimes', 'nullable', 'array:versions,leader_by,test_group_percent,send_winner_after_hours,steer_every_hours'],
            'ab_test.versions' => ['sometimes', 'array', 'list', 'min:2', 'max:4'],
            'ab_test.versions.*' => ['array:weight,subject,preheader,body'],
            'ab_test.versions.*.weight' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'ab_test.versions.*.subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ab_test.versions.*.preheader' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ab_test.versions.*.body' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'ab_test.leader_by' => ['sometimes', 'nullable', Rule::in(BroadcastVariants::METRICS)],
            'ab_test.test_group_percent' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:99'],
            'ab_test.send_winner_after_hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:168'],
            'ab_test.steer_every_hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:72'],
        ];
    }

    /**
     * Work out the A/B test the draft should end up with, checking every
     * version's content before anything is saved. Null means "leave the test
     * as it is".
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $content  the broadcast's content after this call (version A)
     * @return array{versions: array<int, array<string, mixed>>, metric: ?string, percent: ?int, hours: ?int, steer: ?int}|null
     */
    protected function plannedAbTest(array $arguments, array $content, ?Broadcast $broadcast, Context $context): ?array
    {
        if (! array_key_exists('ab_test', $arguments)) {
            return null;
        }

        $abTest = $arguments['ab_test'];
        if ($abTest === null) {
            return ['versions' => [], 'metric' => null, 'percent' => null, 'hours' => null, 'steer' => null];
        }

        $current = $broadcast?->variants ?? collect();
        $versions = $abTest['versions'] ?? $current->map(fn (BroadcastVariant $variant) => $variant->only('weight', 'subject', 'preheader', 'body'))->values()->all();

        if (count($versions) < 2) {
            throw new ToolError('ab_test needs versions: at least two, version A first. This broadcast has no A/B test yet to change.');
        }

        if (array_intersect(array_keys(array_filter($versions[0], fn ($value) => filled($value))), ['subject', 'preheader', 'body']) !== []) {
            throw new ToolError('Version A is the broadcast\'s own content, so versions[0] takes only a weight. Change A with the top-level subject, preheader and body.');
        }

        $keep = fn (string $key, mixed $now) => array_key_exists($key, $abTest) ? $abTest[$key] : $now;
        $percent = $keep('test_group_percent', $broadcast?->ab_test_percent);
        $hours = $keep('send_winner_after_hours', $broadcast?->ab_winner_after_hours);

        $steer = $keep('steer_every_hours', $broadcast?->steer_every_hours);

        if ($hours !== null && $percent === null) {
            throw new ToolError('send_winner_after_hours needs a test_group_percent: without a test group, no one is held back to receive the winner.');
        }
        if ($steer !== null && $percent === null) {
            throw new ToolError('steer_every_hours needs a test_group_percent: without a test group, no one is held back to steer.');
        }
        if (($abTest['steer_every_hours'] ?? null) !== null && ($abTest['send_winner_after_hours'] ?? null) !== null) {
            throw new ToolError('Pick one: steer_every_hours, or send_winner_after_hours.');
        }
        // Naming one switches the draft over from the other.
        $steer = ($abTest['send_winner_after_hours'] ?? null) !== null ? null : $steer;

        foreach (array_slice($versions, 1, null, true) as $index => $version) {
            $merged = $content;
            foreach (['subject', 'preheader', 'body'] as $field) {
                if (filled($version[$field] ?? null)) {
                    $merged[$field] = $version[$field];
                }
            }

            try {
                $this->checkedContent($merged, $context);
            } catch (ValidationException $exception) {
                throw new ToolError('Version '.BroadcastVariant::KEYS[$index].': '.collect($exception->errors())->flatten()->first());
            }
        }

        return [
            'versions' => array_map(fn (array $version) => ['weight' => $version['weight'] ?? 50, ...$version], $versions),
            'metric' => $keep('leader_by', $broadcast?->ab_metric),
            'percent' => $percent,
            'hours' => $hours,
            'steer' => $steer,
        ];
    }

    /** @param  array{versions: array<int, array<string, mixed>>, metric: ?string, percent: ?int, hours: ?int, steer: ?int}  $plan */
    protected function applyAbTest(Broadcast $broadcast, array $plan): void
    {
        app(BroadcastVariants::class)->sync($broadcast, $plan['versions'], $plan['metric'], $plan['percent'], $plan['hours'], $plan['steer']);
    }

    /**
     * The draft's A/B test as it now stands, with the test group worked out
     * against the current segment so the caller can tell the person who gets
     * what before anyone presses Send.
     *
     * @return array<string, mixed>|null
     */
    protected function abTestSummary(Broadcast $broadcast, Context $context): ?array
    {
        $broadcast->load('variants');
        if (! $broadcast->isAbTest()) {
            return null;
        }

        $total = $broadcast->segment?->people()->count() ?? 0;
        $weights = max(1, $broadcast->variants->sum('weight'));
        $testing = app(BroadcastVariants::class)->testGroupSize($broadcast, $total);

        return [
            'versions' => $broadcast->variants->map(fn (BroadcastVariant $variant) => [
                'key' => $variant->key,
                'weight' => $variant->weight,
                'share_percent' => round($variant->weight / $weights * 100, 1),
                'subject' => $context->redactor->text((string) $broadcast->messageTemplate($variant->key)->subject),
                // What this version sets over A's content; A itself is the
                // broadcast's content, and an empty list sends A's as-is.
                'changes' => array_keys(array_filter($variant->only('subject', 'preheader', 'body'), fn ($value) => filled($value))),
            ])->values()->all(),
            'leader_by' => $broadcast->abMetric(),
            'test_group_percent' => $broadcast->ab_test_percent,
            'send_winner_after_hours' => $broadcast->ab_winner_after_hours,
            'steer_every_hours' => $broadcast->steer_every_hours,
            'segment_members' => $total,
            'tested_now' => $testing,
            'held_for_winner' => $total - $testing,
        ];
    }
}
