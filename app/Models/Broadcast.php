<?php

namespace TriggerEngage\Server\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

class Broadcast extends Model
{
    protected $guarded = [];

    protected $casts = [
        'settings' => 'array',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'paused_at' => 'datetime',
        'unpaused_at' => 'datetime',
        'paused_seconds' => 'integer',
        'completed_at' => 'datetime',
        'ab_test_percent' => 'integer',
        'ab_winner_after_hours' => 'integer',
        'ab_winner_sent_at' => 'datetime',
        'ab_winner_auto_skipped_at' => 'datetime',
        'goal_window_days' => 'integer',
        'no_goal' => 'boolean',
        'holdout_percent' => 'integer',
        'deadline_at' => 'datetime',
        'rest_tired' => 'boolean',
        'best_hour' => 'boolean',
        'steer_every_hours' => 'integer',
        'steer_waves' => 'array',
        'braked_at' => 'datetime',
        'brakes_off' => 'boolean',
        'forecast' => 'array',
        'debrief' => 'array',
        'debriefed_at' => 'datetime',
        'stats' => 'array',
        'stats_at' => 'datetime',
    ];

    public const STATUS_SCHEDULED = 'scheduled';

    /** Nobody has been sent these yet: still being written, or waiting for their time. */
    public const UNSENT = ['draft', self::STATUS_SCHEDULED];

    /** The goal windows the composer offers, in days. */
    public const GOAL_WINDOWS = [1, 3, 7, 14, 30];

    /**
     * A broadcast can only be composed while it is still a draft; once it starts
     * sending, its content is frozen. A scheduled one is frozen too: it goes
     * out with nobody looking, so what goes out has to be what was scheduled.
     */
    public function isEditable(): bool
    {
        return $this->status === 'draft';
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_SCHEDULED;
    }

    /** Nobody has been sent it, so it has no report. */
    public function isUnsent(): bool
    {
        return in_array($this->status, self::UNSENT, true);
    }

    /** @param  Builder<Broadcast>  $query */
    public function scopeHasGoneOut(Builder $query): void
    {
        $query->whereNotIn($query->qualifyColumn('status'), self::UNSENT);
    }

    public function isPaused(): bool
    {
        return $this->status === 'paused';
    }

    /**
     * There is something to hold back: people it is still going out to, or an
     * A/B winner that would go out on its own.
     */
    public function canBePaused(): bool
    {
        return $this->status === 'sending' || $this->awaitsAutomaticWinner();
    }

    /**
     * The test group is through and the rest are held for a winner that
     * engage:tick will send without anyone pressing anything.
     */
    public function awaitsAutomaticWinner(): bool
    {
        return $this->status === 'completed'
            && ($this->ab_winner_after_hours !== null || $this->isSteered())
            && $this->ab_winner === null
            && $this->ab_winner_auto_skipped_at === null
            && $this->recipients()->where('status', BroadcastRecipient::STATUS_HELD)->exists();
    }

    /**
     * When the leading version goes to the held people on its own. Time spent
     * paused does not count towards the wait, and while the broadcast is
     * paused there is no such moment.
     */
    public function winnerDueAt(): ?CarbonInterface
    {
        if (! $this->ab_winner_after_hours || ! $this->started_at || $this->isPaused()) {
            return null;
        }

        // When each person gets it at their own hour, the test group takes up
        // to a day to go out. Counted from the start, the wait would be over
        // before the last of them had a chance to open it.
        $from = $this->best_hour ? $this->completed_at : $this->started_at;

        return $from?->copy()->addHours($this->ab_winner_after_hours)->addSeconds((int) $this->paused_seconds);
    }

    /**
     * The effective message content for this broadcast: its own snapshot fields,
     * falling back to the linked template for anything not yet composed. Channels
     * render from this, so per-broadcast edits ship without mutating the template.
     *
     * Under an A/B test, $variant names the version to render: B–D lay their
     * own subject, preheader and body over the broadcast's, and a field they
     * leave blank keeps version A's.
     */
    public function messageTemplate(?string $variant = null): Template
    {
        $base = $this->template;

        $template = new Template;
        $template->id = $this->template_id;
        $template->workspace_id = $this->workspace_id;
        $template->channel = $this->channel;
        $template->name = $base?->name ?? $this->name;
        $template->subject = $this->subject ?? $base?->subject;
        $template->body = $this->body ?? $base?->body;
        $template->layout = $this->layout ?? $base?->layout ?? 'mytherapist';
        $template->preheader = $this->preheader ?? $base?->preheader;
        $template->settings = $this->settings ?? $base?->settings;
        $template->from_name = $this->from_name ?: $base?->from_name;
        $template->from_address = $this->from_address ?: $base?->from_address;
        $template->subscription_topic_id = $this->subscription_topic_id;

        $version = $variant && $variant !== 'A' ? $this->variants->firstWhere('key', $variant) : null;
        if ($version) {
            $template->subject = filled($version->subject) ? $version->subject : $template->subject;
            $template->preheader = filled($version->preheader) ? $version->preheader : $template->preheader;
            $template->body = filled($version->body) ? $version->body : $template->body;
        }

        return $template;
    }

    /** An A/B test needs at least two versions; fewer means one message for everyone. */
    public function isAbTest(): bool
    {
        return $this->variants->count() >= 2;
    }

    /**
     * The rate that decides the leading version. Without a choice: the goal if
     * there is one, else opens for email and push (a push's open is its tap)
     * and clicks for SMS. A choice of "converted" with the goal since removed
     * falls back the same way.
     */
    public function abMetric(): string
    {
        if ($this->ab_metric && ($this->ab_metric !== 'converted' || $this->hasGoal())) {
            return $this->ab_metric;
        }

        return $this->hasGoal() ? 'converted' : ($this->channel === 'sms' ? 'clicked' : 'opened');
    }

    public function hasGoal(): bool
    {
        return $this->goal_event_id !== null;
    }

    /**
     * Whether the migration that added holdouts, forecasts and the rest has
     * run. Code reaches a host before its migrations do, and a broadcast that
     * is going out at that moment has to finish. Only for a loaded broadcast.
     */
    public function hasInsightColumns(): bool
    {
        // A row made in this request doesn't hold the columns the database
        // filled in, so there the table has to be asked.
        return array_key_exists('no_goal', $this->getAttributes())
            || ($this->wasRecentlyCreated && Schema::hasColumn('broadcasts', 'no_goal'));
    }

    /** The same question for the migration that added scheduling. */
    public function hasScheduleColumns(): bool
    {
        return array_key_exists('scheduled_at', $this->getAttributes())
            || ($this->wasRecentlyCreated && Schema::hasColumn('broadcasts', 'scheduled_at'));
    }

    /**
     * A goal, or someone saying this one has none. Without either the report
     * can't tell whether it worked, so a send asks first.
     */
    public function goalIsSettled(): bool
    {
        return $this->hasGoal() || (bool) $this->no_goal;
    }

    /** The versions are released in waves, more and more to the one doing better. */
    public function isSteered(): bool
    {
        return $this->steer_every_hours !== null && $this->ab_test_percent !== null;
    }

    /**
     * When a steered broadcast sends its next wave: the set number of hours
     * after the last one finished going out. Time paused in between counts,
     * since people went on opening it.
     */
    public function waveDueAt(): ?CarbonInterface
    {
        if (! $this->isSteered() || $this->status !== 'completed' || ! $this->completed_at) {
            return null;
        }

        return $this->completed_at->copy()->addHours((int) $this->steer_every_hours);
    }

    /**
     * Whether a person's opens were recorded apart from the ones a mail app
     * makes. Every broadcast sent since they were keeps its forecast. Only our
     * own open pixel can tell; a provider's report just says "opened".
     */
    public function tellsRealOpensApart(): bool
    {
        return $this->channel !== 'email' || ($this->forecast !== null && config('trigger-engage-server.tracking.opens', true));
    }

    public function goalEvent(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'goal_event_id');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(BroadcastVariant::class)->orderBy('key');
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function channelConfiguration(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(BroadcastRecipient::class);
    }

    public function subscriptionTopic(): BelongsTo
    {
        return $this->belongsTo(SubscriptionTopic::class);
    }
}
