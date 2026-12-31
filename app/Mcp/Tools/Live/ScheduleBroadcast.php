<?php

namespace TriggerEngage\Server\Mcp\Tools\Live;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use TriggerEngage\Server\Mcp\Context;
use TriggerEngage\Server\Mcp\ToolError;
use TriggerEngage\Server\Models\Broadcast;
use TriggerEngage\Server\Services\BroadcastSettings;
use TriggerEngage\Server\Support\SayWhen;

/** The same preview and checks as sending it now, with a time. */
class ScheduleBroadcast extends SendBroadcast
{
    /** The time this call asked for. */
    protected ?CarbonInterface $at = null;

    public function name(): string
    {
        return 'schedule_broadcast';
    }

    public function title(): string
    {
        return 'Schedule a broadcast';
    }

    public function description(): string
    {
        return 'Set the date and time a draft broadcast goes out by itself, or move the time of one already scheduled. '
            .'Works for email, SMS and push. It reaches real people at that time with nobody pressing anything. Its '
            .'content is locked while it waits, and it goes to whoever is in the segment when it goes out, which may not '
            .'be the people counted in the preview. Two calls: the first returns a preview (the time, who would receive '
            .'it today and who is skipped and why, the subject and the start of the message) and a confirmation; only the '
            .'second call, with the same arguments and that confirmation, schedules. Read the time back to the person '
            .'with its day and timezone, and schedule only if they say yes. cancel_broadcast_schedule stops it. If it '
            .'can\'t go out at that time it becomes a draft again, and get_broadcast says why in missed_schedule.';
    }

    public function properties(): array
    {
        return [
            'broadcast_id' => ['type' => 'integer'],
            'send_at' => ['type' => 'string', 'description' => 'When to send it, as YYYY-MM-DDTHH:MM on the workspace\'s clock (get_workspace has its timezone), or with an offset such as 2027-01-05T09:00+01:00.'],
            ...$this->confirmationProperty(),
        ];
    }

    public function required(): array
    {
        return ['broadcast_id', 'send_at'];
    }

    public function rules(): array
    {
        return [...parent::rules(), 'send_at' => BroadcastSettings::momentRule()];
    }

    protected function subject(array $arguments, Context $context): Model
    {
        $this->at = BroadcastSettings::moment($arguments['send_at'], SayWhen::timezone($context->workspace));

        return parent::subject($arguments, $context);
    }

    /** Not whether anyone can receive it today: a segment can fill up before then. */
    protected function guard(Model $subject, Context $context): void
    {
        /** @var Broadcast $subject */
        $this->guardReady($subject);

        try {
            $this->sender->refuseSchedule($subject, $this->at);
        } catch (ValidationException $exception) {
            throw new ToolError(collect($exception->errors())->flatten()->implode(' '));
        }
    }

    protected function fingerprint(Model $subject): string
    {
        return md5(parent::fingerprint($subject).'|'.$this->at->getTimestamp());
    }

    protected function preview(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $timezone = SayWhen::timezone($context->workspace);

        return [
            'goes_out' => SayWhen::at($this->at, $timezone).', '.SayWhen::place($timezone),
            'goes_out_at' => $context->time($this->at),
            ...($subject->isScheduled() ? ['instead_of' => $context->time($subject->scheduled_at)] : []),
            ...collect(parent::preview($subject, $context))->except('scheduled_for', 'cannot_be_undone')->all(),
            'audience_is_settled' => 'When it goes out. The numbers here are for today.',
            'can_be_cancelled' => 'Until it goes out, with cancel_broadcast_schedule or in the dashboard.',
        ];
    }

    protected function perform(Model $subject, Context $context): array
    {
        /** @var Broadcast $subject */
        $this->sender->schedule($subject, $this->at);

        return [
            'summary' => "Scheduled broadcast \"{$subject->name}\" for {$context->time($this->at)}.",
            'result' => [
                'broadcast' => $subject->fresh()->only('id', 'name', 'status'),
                'scheduled_for' => $context->time($this->at),
                'url' => $context->url('broadcasts.edit', $subject),
            ],
        ];
    }
}
