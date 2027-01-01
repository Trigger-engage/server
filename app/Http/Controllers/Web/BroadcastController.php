<?php

namespace TriggerEngage\Server\Http\Controllers\Web;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use TriggerEngage\Server\Engine\Channels\EmailChannel;
use TriggerEngage\Server\Engine\EmailLayoutRenderer;
use TriggerEngage\Server\Engine\TemplateRenderer;
use TriggerEngage\Server\Http\Controllers\Concerns\EditsMessageContent;
use TriggerEngage\Server\Http\Controllers\Controller;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Models\BroadcastRecipient;
use TriggerEngage\Server\Models\BroadcastVariant;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Template;
use TriggerEngage\Server\Models\Workspace;
use TriggerEngage\Server\Services\BroadcastAudience;
use TriggerEngage\Server\Services\BroadcastAudiences;
use TriggerEngage\Server\Services\BroadcastForecast;
use TriggerEngage\Server\Services\BroadcastInsights;
use TriggerEngage\Server\Services\BroadcastLeague;
use TriggerEngage\Server\Services\BroadcastOutcomes;
use TriggerEngage\Server\Services\BroadcastSender;
use TriggerEngage\Server\Services\BroadcastSettings;
use TriggerEngage\Server\Services\BroadcastStats;
use TriggerEngage\Server\Services\BroadcastTemplates;
use TriggerEngage\Server\Services\BroadcastVariants;
use TriggerEngage\Server\Support\EventWords;
use TriggerEngage\Server\Support\SayWhen;

class BroadcastController extends Controller
{
    use EditsMessageContent;

    public function __construct(
        protected EmailLayoutRenderer $layouts,
        protected TemplateRenderer $renderer,
    ) {}

    public function index(Request $request): Response
    {
        $workspace = $request->attributes->get('workspace');

        // "Create broadcast" links on segment pages land here with ?segment=<id>
        // so the form opens with that audience already selected.
        $preselected = $workspace->segments()->whereKey($request->integer('segment'))->value('id');

        return Inertia::render('Broadcasts/Index', [
            'workspace' => $workspace->only('id', 'public_id', 'name', 'timezone'),
            'preselectedSegmentId' => $preselected,
            'segments' => $workspace->segments()->withCount('people')->orderBy('name')->get(['id', 'public_id', 'name', 'type']),
            // Each channel's default template exists before the list is read, so
            // the form can open with it selected.
            'defaultTemplateIds' => app(BroadcastTemplates::class)->defaultIds($workspace),
            'templates' => $workspace->templates()->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'channel', 'subject', 'is_default']),
            'channels' => $workspace->channels()->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'type', 'driver']),
            'broadcasts' => $workspace->broadcasts()->with('segment:id,name', 'template:id,name', 'channelConfiguration:id,name,driver')->withCount([
                'recipients', 'variants', 'recipients as sent_count' => fn ($query) => $query->where('status', 'sent'),
                'recipients as skipped_count' => fn ($query) => $query->where('status', 'skipped'),
                'recipients as failed_count' => fn ($query) => $query->where('status', 'failed'),
                'recipients as held_count' => fn ($query) => $query->where('status', 'held'),
                'recipients as queued_count' => fn ($query) => $query->where('status', 'queued'),
                'recipients as holdout_count' => fn ($query) => $query->where('status', BroadcastRecipient::STATUS_HOLDOUT),
            ])->latest()->get()->tap(fn ($broadcasts) => app(BroadcastStats::class)->freshen($broadcasts))->map(fn (Broadcast $broadcast) => [
                ...$broadcast->toArray(),
                // Drafts get a pre-send audience estimate so the send confirmation
                // can say "sends to 3 of 8" BEFORE the surprise, not after it.
                'audience' => $broadcast->status === 'draft' ? $this->audiencePreview($broadcast) : null,
                ...$this->scheduleFields($broadcast, $workspace),
                'needs_goal' => $broadcast->status === 'draft' && $broadcast->hasInsightColumns() && ! $broadcast->goalIsSettled(),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'channel' => ['required', Rule::in(['email', 'sms', 'push'])],
            'segment_id' => ['required', Rule::exists('segments', 'id')->where('workspace_id', $workspace->id)],
            // Optional: without one, the broadcast starts from the channel's default template.
            'template_id' => ['nullable', 'integer'],
            'channel_id' => ['required', 'integer'],
        ]);
        $data['template_id'] ??= app(BroadcastTemplates::class)->defaultFor($workspace, $data['channel'])->id;
        $template = Template::query()->where('workspace_id', $workspace->id)->where('channel', $data['channel'])->find($data['template_id']);
        $channel = Channel::query()->where('workspace_id', $workspace->id)->where('type', $data['channel'])->find($data['channel_id']);
        if (! $template || ! $channel) {
            throw ValidationException::withMessages(['channel' => 'Template and delivery channel must match the broadcast channel.']);
        }
        $broadcast = $workspace->broadcasts()->create([...$data, ...$this->snapshotFrom($template)]);

        return redirect()->route('engage.broadcasts.edit', $broadcast)
            ->with('success', 'Broadcast draft created. Edit the message, preview it, then send.');
    }

    public function edit(Request $request, Broadcast $broadcast): Response
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);
        $broadcast->load('segment:id,name', 'template:id,name', 'channelConfiguration:id,name,driver', 'variants', 'goalEvent:id,name');
        $broadcast->settings = $broadcast->channel === 'email'
            ? array_merge($this->layouts->normalizeSettings($broadcast->settings, $workspace), $this->deliverySettings($broadcast->settings, 'email'))
            : $broadcast->settings;

        return Inertia::render('Broadcasts/Edit', [
            'workspace' => $workspace->only('id', 'public_id', 'name', 'timezone'),
            'broadcast' => [
                ...$broadcast->only([
                    'id', 'name', 'channel', 'status', 'subject', 'body', 'layout',
                    'preheader', 'settings', 'from_name', 'from_address', 'subscription_topic_id',
                ]),
                'editable' => $broadcast->isEditable(),
                'segment' => $broadcast->segment?->only('id', 'name'),
                'template' => $broadcast->template?->only('id', 'name'),
                'delivery_channel' => $broadcast->channelConfiguration?->only('id', 'name', 'driver'),
                'audience' => $broadcast->isUnsent() ? $this->audiencePreview($broadcast) : null,
                ...$this->scheduleFields($broadcast, $workspace),
                'ab_metric' => $broadcast->abMetric(),
                'ab_test_percent' => $broadcast->ab_test_percent,
                'ab_winner_after_hours' => $broadcast->ab_winner_after_hours,
                'variants' => $broadcast->variants->map(fn ($variant) => $variant->only('key', 'weight', 'subject', 'preheader', 'body'))->values(),
                'goal_event_id' => $broadcast->goal_event_id,
                'goal_window_days' => $broadcast->goal_window_days ?? 7,
                'no_goal' => (bool) $broadcast->no_goal,
                'holdout_percent' => $broadcast->holdout_percent,
                // As a datetime-local field takes it, on the workspace's clock.
                'deadline_at' => $broadcast->deadline_at?->copy()->setTimezone($workspace->timezone ?: config('app.timezone'))->format('Y-m-d\TH:i'),
                'rest_tired' => (bool) $broadcast->rest_tired,
                'best_hour' => (bool) $broadcast->best_hour,
                'steer_every_hours' => $broadcast->steer_every_hours,
                // Recent rates for this channel, so the A/B panel can say how
                // big a gap this audience can pick up before anyone sends.
                'baselines' => $broadcast->isEditable() ? app(BroadcastVariants::class)->baselines($broadcast) : null,
            ],
            // Deferred: it reads every message this audience got lately, and
            // the editor shouldn't wait for that. Reloaded after each save.
            'forecast' => $broadcast->isUnsent() && $broadcast->segment
                ? Inertia::defer(fn () => app(BroadcastForecast::class)->for($broadcast))
                : null,
            'events' => $workspace->events()->orderBy('name')->get(['id', 'name'])->map(fn ($event) => [...$event->only('id', 'name'), 'words' => EventWords::for($event->name)]),
            'goalWindows' => Broadcast::GOAL_WINDOWS,
            'preview' => $this->renderPreview($broadcast->messageTemplate()),
            'defaultSettings' => $this->layouts->brandFor($workspace),
            'topics' => $workspace->subscriptionTopics()->orderBy('name')->get(['id', 'key', 'name']),
        ]);
    }

    public function update(Request $request, Broadcast $broadcast): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);
        if (! $broadcast->isEditable()) {
            throw ValidationException::withMessages(['broadcast' => $broadcast->isScheduled()
                ? 'This broadcast is already scheduled. Cancel the schedule first, then you can edit the message.'
                : 'This broadcast has already been sent and can no longer be edited.']);
        }
        $data = $request->validate([
            ...$this->contentRules(),
            'subscription_topic_id' => $this->topicRule($workspace->id),
            // An A/B test: versions in order, A first. A takes its content from
            // the fields above; B–D send what they set and A's for the rest.
            'variants' => ['sometimes', 'array', 'max:4'],
            'variants.*.weight' => ['required', 'integer', 'min:1', 'max:100'],
            'variants.*.subject' => ['nullable', 'string', 'max:255'],
            'variants.*.preheader' => ['nullable', 'string', 'max:255'],
            'variants.*.body' => ['nullable', 'string', 'max:200000'],
            'ab_metric' => ['nullable', Rule::in(BroadcastVariants::METRICS)],
            // Test on this share of the audience first and hold the rest for
            // the winner. Blank sends every version to its full share now.
            'ab_test_percent' => ['nullable', 'integer', 'min:1', 'max:99'],
            // Send the leader to the rest this many hours after sending (a week at most).
            'ab_winner_after_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'goal_event_id' => ['nullable', 'integer', Rule::exists('events', 'id')->where('workspace_id', $workspace->id)],
            'goal_window_days' => ['nullable', 'integer', Rule::in(Broadcast::GOAL_WINDOWS)],
            // Instead of one winner: the rest go out in waves this many hours apart.
            'steer_every_hours' => ['nullable', 'integer', 'min:1', 'max:72'],
            ...BroadcastSettings::rules(),
        ]);
        $variants = $data['variants'] ?? null;
        $metric = $data['ab_metric'] ?? null;
        $testPercent = isset($data['ab_test_percent']) ? (int) $data['ab_test_percent'] : null;
        $winnerAfterHours = isset($data['ab_winner_after_hours']) ? (int) $data['ab_winner_after_hours'] : null;
        $steerEveryHours = isset($data['steer_every_hours']) && $broadcast->hasInsightColumns() ? (int) $data['steer_every_hours'] : null;
        $goal = $request->has('goal_event_id') ? [
            'goal_event_id' => $data['goal_event_id'] ?? null,
            'goal_window_days' => filled($data['goal_event_id'] ?? null) ? ($data['goal_window_days'] ?? 7) : null,
        ] : [];
        if ($metric === 'converted' && $request->has('goal_event_id') && blank($goal['goal_event_id'])) {
            throw ValidationException::withMessages(['ab_metric' => 'Choose a goal first, or pick the leader by opens or clicks.']);
        }
        $settings = app(BroadcastSettings::class)->changes([...array_diff_key($data, ['goal_event_id' => true]), ...$goal], $broadcast, $workspace->timezone ?: config('app.timezone'));
        $data = array_diff_key($data, BroadcastSettings::rules());
        unset($data['steer_every_hours']);
        unset($data['variants'], $data['ab_metric'], $data['ab_test_percent'], $data['ab_winner_after_hours'], $data['goal_event_id'], $data['goal_window_days']);
        $data['channel'] = $broadcast->channel;
        $this->validateLiquid($data);
        foreach (array_slice($variants ?? [], 1, null, true) as $index => $variant) {
            $this->validateVariantLiquid($data, $variant, $index);
        }

        $broadcast->update([...$this->normalizedContent($data, $workspace), ...$goal, ...$settings]);
        if ($variants !== null) {
            app(BroadcastVariants::class)->sync($broadcast, $variants, $metric, $testPercent, $winnerAfterHours, $steerEveryHours);
        }

        return back()->with('success', match (true) {
            count($variants ?? []) < 2 => 'Broadcast saved. It will send with this content.',
            $testPercent !== null => "Broadcast saved. {$testPercent}% of the audience will test the versions first.",
            default => 'Broadcast saved. Each version will go to its share of the audience.',
        });
    }

    public function send(Request $request, Broadcast $broadcast, BroadcastSender $sender): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);
        $count = $sender->send($broadcast);

        return redirect()->route('engage.broadcasts.show', $broadcast)
            ->with('success', "Broadcast queued for {$count} recipients.");
    }

    /** Set the time a broadcast goes out by itself, or move it. */
    public function schedule(Request $request, Broadcast $broadcast, BroadcastSender $sender): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);
        $data = $request->validate(['scheduled_at' => BroadcastSettings::momentRule()], [
            'scheduled_at.*' => 'Choose a date and time.',
        ]);
        $timezone = SayWhen::timezone($workspace);
        $moved = $broadcast->isScheduled();

        $sender->schedule($broadcast, $at = BroadcastSettings::moment($data['scheduled_at'], $timezone));

        return redirect()->route('engage.broadcasts.edit', $broadcast)
            ->with('success', ($moved ? 'Time changed. It will go out ' : 'Scheduled. It will go out ').SayWhen::at($at, $timezone).'.');
    }

    /** Back to being a draft. Nothing goes out. */
    public function cancelSchedule(Request $request, Broadcast $broadcast, BroadcastSender $sender): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);

        $sender->cancelSchedule($broadcast);

        return redirect()->route('engage.broadcasts.edit', $broadcast)
            ->with('success', 'Cancelled. It won’t go out, and you can edit it again.');
    }

    /** Stop a broadcast partway, from the list or from its report. */
    public function pause(Request $request, Broadcast $broadcast, BroadcastSender $sender): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);

        $waiting = $sender->pause($broadcast);

        return back()->with('success', match ($waiting) {
            0 => 'Paused. Nothing else goes out until you unpause it.',
            1 => "Paused. 1 person hasn't got it yet, and they won't until you unpause it.",
            default => 'Paused. '.number_format($waiting)." people haven't got it yet, and they won't until you unpause it.",
        });
    }

    /** Carry on with the people a paused broadcast had not reached. */
    public function unpause(Request $request, Broadcast $broadcast, BroadcastSender $sender): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);

        $count = $sender->unpause($broadcast);

        return back()->with('success', match ($count) {
            0 => 'Unpaused.',
            1 => "Unpaused. It's going out to the 1 person who hasn't got it yet.",
            default => "Unpaused. It's going out to the ".number_format($count)." people who haven't got it yet.",
        });
    }

    /**
     * Email one version of a draft to an address the person types, with
     * "[Test]" in the subject and the sample preview profile filled in. Email
     * only: an SMS or push test would need a real person's phone or device.
     */
    public function sendTest(Request $request, Broadcast $broadcast, EmailChannel $email): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'variant' => ['nullable', Rule::in(BroadcastVariant::KEYS)],
        ]);

        if ($broadcast->channel !== 'email') {
            throw ValidationException::withMessages(['test' => 'Test sends are for email broadcasts. Use the preview to check SMS and push.']);
        }

        $broadcast->load('variants', 'channelConfiguration');
        $variant = $data['variant'] ?? null;
        if ($variant && $variant !== 'A' && ! $broadcast->variants->contains('key', $variant)) {
            throw ValidationException::withMessages(['test' => "This broadcast has no version {$variant}."]);
        }

        $template = $broadcast->messageTemplate($variant);
        $template->setRelation('workspace', $workspace);
        $sample = config('email_templates.preview_context', []);

        try {
            $email->sendTest($broadcast->channelConfiguration, $template, ['person' => $sample['person'] ?? [], 'event' => $sample['event'] ?? []], $data['email']);
        } catch (\Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['test' => 'The email provider refused the test: '.$exception->getMessage()]);
        }

        $label = $broadcast->variants->count() >= 2 ? 'Version '.($variant ?? 'A') : 'A test';

        return back()->with('success', "{$label} is on its way to {$data['email']}. It has [Test] in the subject.");
    }

    /**
     * The delivery report: every recipient outcome, with skipped (expected — no
     * address, suppressed) separated from failed (something actually broke), and
     * the stored per-recipient error strings finally on a screen. This page
     * exists because of a real incident where "8 skipped/failed" had to be
     * diagnosed by reading broadcast_recipients in SQL.
     */
    public function show(Request $request, Broadcast $broadcast): Response|RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);

        // A draft has no outcomes yet, and neither has one waiting for its
        // time — their page is the composer.
        if ($broadcast->isUnsent()) {
            return redirect()->route('engage.broadcasts.edit', $broadcast);
        }

        $broadcast->load('segment:id,name', 'template:id,name', 'channelConfiguration:id,name,driver', 'variants');

        $counts = $broadcast->recipients()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status');

        $status = $request->string('status')->toString();

        return Inertia::render('Broadcasts/Show', [
            'workspace' => $workspace->only('id', 'public_id', 'name', 'timezone'),
            'broadcast' => [
                ...$broadcast->only(['id', 'name', 'channel', 'status', 'started_at', 'paused_at', 'completed_at', 'no_goal', 'brake_reason', 'braked_at', 'brakes_off', 'debrief', 'debriefed_at', 'deadline_at', 'best_hour']),
                'tells_real_opens' => $broadcast->tellsRealOpensApart(),
                'tested' => $broadcast->variants->count() >= 2,
                'can_pause' => $broadcast->canBePaused(),
                'segment' => $broadcast->segment?->only('id', 'name'),
                'template' => $broadcast->template?->only('id', 'name'),
                'delivery_channel' => $broadcast->channelConfiguration?->only('id', 'name', 'driver'),
            ],
            'counts' => [
                'sent' => (int) ($counts['sent'] ?? 0),
                'skipped' => (int) ($counts['skipped'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
                'pending' => (int) (($counts['queued'] ?? 0) + ($counts['sending'] ?? 0)),
                // Pending without the one on its way out: who a pause keeps waiting.
                'queued' => (int) ($counts['queued'] ?? 0),
                'held' => (int) ($counts['held'] ?? 0),
                'holdout' => (int) ($counts[BroadcastRecipient::STATUS_HOLDOUT] ?? 0),
                'total' => (int) $counts->sum(),
            ],
            // A dozen counts over every recipient. The page opens without
            // waiting for them.
            'insights' => $broadcast->hasInsightColumns() ? Inertia::defer(fn () => app(BroadcastInsights::class)->for($broadcast)) : null,
            'abTest' => app(BroadcastVariants::class)->results($broadcast->loadMissing('goalEvent')),
            'goal' => app(BroadcastVariants::class)->goal($broadcast),
            // One row per distinct outcome, so a crash that hit 200 people reads
            // as one line, not 200.
            'reasons' => app(BroadcastOutcomes::class)->reasons($broadcast),
            'recipients' => $broadcast->recipients()
                ->with('person:id,external_id,email,phone')
                ->when(in_array($status, ['sent', 'skipped', 'failed', 'held', BroadcastRecipient::STATUS_HOLDOUT], true), fn ($query) => $query->where('status', $status))
                ->orderByRaw("case status when 'failed' then 0 when 'skipped' then 1 when 'held' then 3 when 'holdout' then 4 else 2 end")
                ->orderBy('id')
                ->paginate(50)->withQueryString()
                ->through(fn (BroadcastRecipient $recipient) => [
                    ...$recipient->only(['id', 'variant', 'status', 'error', 'sent_at', 'message_id']),
                    'person' => $recipient->person?->only('id', 'external_id', 'email', 'phone'),
                ]),
            'filters' => ['status' => $status],
        ]);
    }

    /** Every sent broadcast side by side, and what the good ones share. */
    public function compare(Request $request, BroadcastLeague $league): Response
    {
        $workspace = $request->attributes->get('workspace');
        $channel = in_array($request->query('channel'), ['email', 'sms', 'push'], true) ? $request->query('channel') : null;
        $segment = $workspace->segments()->whereKey($request->integer('segment'))->first(['id', 'name']);

        return Inertia::render('Broadcasts/Compare', [
            'workspace' => $workspace->only('id', 'public_id', 'name', 'timezone'),
            'filters' => ['channel' => $channel, 'segment' => $segment?->id],
            'segments' => $workspace->segments()->whereHas('broadcasts', fn ($query) => $query->hasGoneOut())->orderBy('name')->get(['id', 'name']),
            'league' => Inertia::defer(fn () => $league->for($workspace, $channel, $segment?->id)),
        ]);
    }

    /** Save the people behind one number on the report as an audience. */
    public function makeAudience(Request $request, Broadcast $broadcast, BroadcastAudiences $audiences): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);
        $data = $request->validate([
            'result' => ['required', 'string', Rule::in(array_keys(BroadcastAudiences::RESULTS))],
            'link' => ['nullable', 'string', 'regex:/^[0-9a-f]{40}$/'],
        ]);

        $segment = $audiences->save($broadcast, $data['result'], $data['link'] ?? null);
        $people = $segment->people()->count();

        return redirect()->route('engage.segments.show', $segment)
            ->with('success', "Segment saved with {$people} ".str('person')->plural($people).'. The list will keep updating itself.');
    }

    /**
     * Re-queue only the FAILED recipients — skipped ones are expected outcomes
     * (no address, unsubscribed), not errors, and retrying them would just skip
     * again. The send job is already idempotent for re-dispatch: it reuses the
     * recipient's existing message row and ignores non-queued statuses.
     */
    public function retryFailed(Request $request, Broadcast $broadcast, BroadcastSender $sender): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);

        $count = $sender->retryFailed($broadcast);

        return back()->with('success', "Retrying {$count} failed ".str('recipient')->plural($count).'.');
    }

    /**
     * Send one version to everyone the A/B test group held back. By default
     * the report offers the leader, but any version can be chosen.
     */
    public function sendWinner(Request $request, Broadcast $broadcast, BroadcastSender $sender): RedirectResponse
    {
        $workspace = $request->attributes->get('workspace');
        abort_unless($broadcast->workspace_id === $workspace->id, 404);
        $data = $request->validate(['variant' => ['required', 'string', Rule::in(BroadcastVariant::KEYS)]]);

        $count = $sender->sendWinner($broadcast, $data['variant']);

        return back()->with('success', "Sending version {$data['variant']} to the other {$count} ".str('person')->plural($count).'.');
    }

    /**
     * A version's own subject, preheader and body must render too; the error
     * lands on that version so the editor can point at it.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $variant
     */
    protected function validateVariantLiquid(array $data, array $variant, int $index): void
    {
        $merged = $data;
        foreach (['subject', 'preheader', 'body'] as $field) {
            if (filled($variant[$field] ?? null)) {
                $merged[$field] = $variant[$field];
            }
        }

        try {
            $this->validateLiquid($merged);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([
                "variants.{$index}.body" => 'Version '.(['A', 'B', 'C', 'D'][$index] ?? $index + 1).': '.collect($exception->errors())->flatten()->first(),
            ]);
        }
    }

    /**
     * When it goes out, or the time it missed and why.
     *
     * @return array<string, mixed>
     */
    protected function scheduleFields(Broadcast $broadcast, Workspace $workspace): array
    {
        $timezone = SayWhen::timezone($workspace);

        return [
            'can_schedule' => $broadcast->isUnsent() && $broadcast->hasScheduleColumns(),
            // As a datetime-local field takes it, on the workspace's clock.
            'scheduled_at' => $broadcast->isUnsent() ? $broadcast->scheduled_at?->copy()->setTimezone($timezone)->format('Y-m-d\TH:i') : null,
            'scheduled_for' => $broadcast->isUnsent() && $broadcast->scheduled_at ? SayWhen::at($broadcast->scheduled_at, $timezone) : null,
            'schedule_error' => $broadcast->status === 'draft' ? $broadcast->schedule_error : null,
        ];
    }

    /** @return array{total: int, sendable: int, no_destination: int, suppressed: int, unsubscribed_from_topic: int} */
    protected function audiencePreview(Broadcast $broadcast): array
    {
        return app(BroadcastAudience::class)->estimate($broadcast);
    }
}
