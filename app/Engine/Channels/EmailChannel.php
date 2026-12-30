<?php

namespace TriggerEngage\Server\Engine\Channels;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use TriggerEngage\Server\Engine\EmailLayoutRenderer;
use TriggerEngage\Server\Engine\TemplateRenderer;
use TriggerEngage\Server\Mail\TemplatedMail;
use TriggerEngage\Server\Models\Channel;
use TriggerEngage\Server\Models\Message;
use TriggerEngage\Server\Models\Person;
use TriggerEngage\Server\Models\RunStep;
use TriggerEngage\Server\Models\Template;
use TriggerEngage\Server\Services\DeadAddresses;
use TriggerEngage\Server\Services\EmailLinks;
use TriggerEngage\Server\Services\EmailTracking;

class EmailChannel
{
    public function __construct(
        protected TemplateRenderer $renderer,
        protected EmailLayoutRenderer $layouts,
        protected EmailTracking $tracking,
        protected EmailLinks $links,
        protected DeadAddresses $dead,
    ) {}

    /**
     * Render and send. The message row is keyed to the already-reserved run
     * step, so a retry updates the ledger rather than creating another entry.
     *
     * @return array{message: Message, warnings: array<int, string>}|null
     */
    public function send(
        Channel $channel,
        Template $template,
        Person $person,
        array $context,
        ?RunStep $step = null,
        ?Message $message = null,
    ): ?array {
        if (blank($person->email)) {
            return null;
        }

        $this->renderer->reset();
        $subject = $this->renderer->render($template->subject ?? '', $context);
        $content = $this->renderer->render($template->body, $context);
        $preheader = $this->renderer->render($template->preheader ?? '', $context);
        $warnings = $this->renderer->missingVariables();

        $message ??= Message::query()->firstOrCreate(
            ['run_step_id' => $step?->id],
            [
                'workspace_id' => $person->workspace_id,
                'person_id' => $person->id,
                'template_id' => $template->id,
                'subscription_topic_id' => $template->subscription_topic_id,
                'channel' => 'email',
                'to_address' => $person->email,
                'subject' => $subject,
                'body' => $content,
                'status' => 'queued',
            ]
        );

        $unsubscribeUrl = URL::temporarySignedRoute('unsubscribe.show', now()->addYear(), ['message' => $message->id]);
        $oneClickUrl = URL::temporarySignedRoute('unsubscribe.one-click', now()->addYear(), ['message' => $message->id]);
        $body = $this->layouts->render($template, $content, $preheader, $unsubscribeUrl);

        if ($message->status === 'sent') {
            return ['message' => $message, 'warnings' => $warnings];
        }

        // The broadcast job and the run engine hold an email before it gets
        // here. This is for any caller that does not: an email whose links
        // only open on this server is never handed to the provider.
        if (($root = $this->links->unusableRoot()) !== null) {
            $this->links->report($root);
            $message->update(['status' => 'failed', 'error' => $this->links->notSentReason($root)]);

            return ['message' => $message->refresh(), 'warnings' => $warnings];
        }

        $message->update([
            'to_address' => $person->email,
            'subject' => $subject,
            'body' => $body,
            'status' => 'sending',
            'error' => null,
        ]);

        // A reply-to lets a template written in a person's voice send replies
        // somewhere a human reads, without the from address having to be a
        // mailbox anyone watches.
        $settings = $template->settings ?? [];

        try {
            $this->mailer($channel)
                ->to($person->email)
                ->send(new TemplatedMail(
                    renderedSubject: $subject,
                    // The stored body stays untracked, so viewing it in the
                    // dashboard is never counted as an open.
                    renderedBody: $this->tracking->apply($body, $message),
                    fromAddress: $template->from_address,
                    fromName: $template->from_name,
                    replyToAddress: filled($settings['reply_to'] ?? null) ? (string) $settings['reply_to'] : null,
                    replyToName: filled($settings['reply_to_name'] ?? null) ? (string) $settings['reply_to_name'] : null,
                    oneClickUnsubscribeUrl: $oneClickUrl,
                ));

            $message->update(['status' => 'sent', 'sent_at' => now()]);
        } catch (\Throwable $exception) {
            $message->update(['status' => 'failed', 'error' => $exception->getMessage()]);

            // It would be refused every time, and each refusal counts against
            // us with the provider.
            if (DeadAddresses::refused($exception, $person->email)) {
                rescue(fn () => $this->dead->remove($person->workspace_id, $person->email, 'invalid', now()));
            }
        }

        return ['message' => $message->refresh(), 'warnings' => $warnings];
    }

    /**
     * Send a template, rendered for the given context, to one test address.
     * It goes through the channel's own mailer, so it proves the provider too,
     * but writes no message, needs no person and carries "[Test]" in the
     * subject. The unsubscribe link points nowhere real.
     *
     * @return array{subject: string, warnings: array<int, string>}
     */
    public function sendTest(Channel $channel, Template $template, array $context, string $to): array
    {
        $this->renderer->reset();
        $subject = '[Test] '.$this->renderer->render($template->subject ?? '', $context);
        $content = $this->renderer->render($template->body, $context);
        $preheader = $this->renderer->render($template->preheader ?? '', $context);
        $warnings = $this->renderer->missingVariables();
        $settings = $template->settings ?? [];

        $this->mailer($channel)
            ->to($to)
            ->send(new TemplatedMail(
                renderedSubject: $subject,
                renderedBody: $this->layouts->render($template, $content, $preheader, url('/')),
                fromAddress: $template->from_address,
                fromName: $template->from_name,
                replyToAddress: filled($settings['reply_to'] ?? null) ? (string) $settings['reply_to'] : null,
                replyToName: filled($settings['reply_to_name'] ?? null) ? (string) $settings['reply_to_name'] : null,
            ));

        return ['subject' => $subject, 'warnings' => $warnings];
    }

    protected function mailer(Channel $channel)
    {
        // "smtp" builds an on-the-fly mailer from the workspace's encrypted
        // credentials (ZeptoMail et al. are SMTP-compatible). Anything else
        // falls through to the app's named mailers — log/array in dev+tests.
        if ($channel->driver !== 'smtp') {
            return Mail::mailer($channel->driver);
        }

        $credentials = $channel->credentials ?? [];

        $config = [
            'transport' => 'smtp',
            'host' => $credentials['host'] ?? null,
            'port' => (int) ($credentials['port'] ?? 587),
            'username' => $credentials['username'] ?? null,
            'password' => $credentials['password'] ?? null,
            'encryption' => $credentials['encryption'] ?? 'tls',
        ];

        // Registering the config and resolving it by name, rather than Mail::build(),
        // which does not exist before Laravel 11 — this package supports ^10.48, and
        // on a Laravel 10 host every smtp-channel send died with "Method
        // Illuminate\Mail\Mailer::build does not exist". The credentials hash is part
        // of the name so MailManager's instance cache cannot keep serving a
        // long-running queue worker the credentials a channel had at boot.
        $name = 'trigger-engage-'.$channel->getKey().'-'.substr(md5(serialize($config)), 0, 8);

        config()->set("mail.mailers.{$name}", $config);

        return Mail::mailer($name);
    }
}
