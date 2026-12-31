# Broadcast reports

What a broadcast's report counts, where each number comes from, and how the parts that act on their
own (brakes, self-steering tests, the debrief) decide.

## Before you send

**A goal, or "No goal".** A broadcast can't be sent until one is chosen. A goal is a tracked event
within 1, 3, 7, 14 or 30 days, counted for each person from when it was sent to them.

**What will probably happen.** The composer shows a range for opens, clicks and unsubscribes, from
up to eight past broadcasts to the same segment, then the same channel, then recent messages. It also
warns when an A/B test is too small to tell the versions apart, when some people would get the message
after its deadline, and when many of them may be tired of hearing from you. The forecast is kept, and
the report compares it with what happened.

**Leave some people out to compare.** 1 to 50% of the people it could reach are picked at random and
not sent anything (`status = holdout`). They are the only way to know what the message caused. Both
sides are counted over the same dates, and the report says it's too early until each side has 30 people
and they have reached the goal 10 times between them.

**Skip people who may be tired of your messages.** 3 or more messages in the last 7 days, or none of their last 5 emails opened.
They are recorded as skipped, with the reason.

**Send at each person's best hour.** Learned from their own opens and clicks in the last 180 days (at
least 3), otherwise the hour most people open. When more people share that hour than `engage:tick` can send
to in it, they are spread over the hours around it. Everyone gets it within about a day.

## What the report counts

| Number | Where it comes from |
|---|---|
| Delivered, bounced, marked as spam | The email provider's webhooks |
| People who opened it | The open pixel, without the opens a machine made: Apple Mail's, scanners', and anything within 10 seconds of the send |
| Clicked, and clicks on each link | The click redirect, with scanners left out. Tokens, addresses and ids in a link are blanked, so one button is one row |
| Goal | The goal event, from each person's own send to the end of their window |
| Money that came in | Events with `amount_minor` (and `currency`) above zero in their payload. Each event is listed by itself, because a wallet top-up and the booking it paid for are the same money |
| What they did after clicking | Any event in the 48 hours after the click, except `insights.quiet_events` |
| Replied | `EmailReplies::record()`, which the host calls when an email comes in |
| Wrote to support | `insights.support_event` in the 48 hours after the send, next to the 48 hours before |
| Who it worked for | `insights.groups`, from the person's profile as it was when they were sent to |

A broadcast sent before this version has no per-link clicks, no machine opens to leave out, and no
groups. The report says so.

Failures are grouped by what went wrong, so 64 copies of one provider error with 64 request ids are one
row. The full text is under **Full error**.

## When a broadcast pauses itself

`engage:tick` checks each one that still has people to reach, once 100 have been sent:

- 2% or more bounced (and at least 5)
- 0.25% or more marked it as spam (and at least 3)
- nobody clicked, when even your worst recent broadcast would have got at least 10 clicks from this many
  people. It needs 3 earlier broadcasts to go by
- on a self-steering test: the people left out are reaching the goal more

It says why on the report and fires `BroadcastNeedsAttention`. (A scheduled broadcast that couldn't go out
fires the same event with the reason `not_sent`; it has no report, so its page says why.) After somebody unpauses it, it doesn't
stop itself again. The limits are in `insights.brakes`.

## Sending in batches

A third choice for an A/B test group, next to picking the winner yourself and sending it automatically.
The people who are waiting go out in batches, each twice the size of the last, and a version's share of
a batch is the chance that it is the best one so far. Every version keeps at least 10%. Once one has won
with 99% confidence, everyone left gets it.

## Two days later

`engage:tick` writes a debrief on the report (what happened, then what to do now) and fires
`BroadcastDebriefed` with the text, so a host can post it where the team talks.

## Using a result as a segment

**Save these people as a segment** makes a rule segment from any result: clicked but didn't reach the
goal, didn't open, clicked one link, replied. It keeps up with the broadcast as more people act. In the
rule builder it's the **Broadcast** condition.

## Comparing broadcasts

**Broadcasts → Compare** puts every sent broadcast side by side and says what the good ones have in
common: the sender, the time of day, the weekend, and the subject. It needs 6 broadcasts sent to 50
people or more, and at least 3 on each side of a comparison.

## Settings for a host

In `config/trigger-engage-server.php`, under `insights`. A host that overrides the array replaces all of
it, so keep every key.

```php
'insights' => [
    'groups' => [
        ['key' => 'sessions', 'label' => 'Sessions so far', 'attribute' => 'sessions_done', 'buckets' => [
            ['max' => 0, 'label' => 'None yet'], ['max' => 4, 'label' => '1 to 4'], ['label' => '5 or more'],
        ]],
        ['key' => 'plan', 'label' => 'Plan', 'attribute' => 'plan', 'values' => ['pro' => 'Pro'], 'otherwise' => 'Free'],
    ],
    // Past tense: each reads after "120 people" and after "they haven't".
    'event_words' => ['session_booked' => 'booked a session'],
    'support_event' => 'support_conversation_opened',
    'quiet_events' => ['segment_entered', 'segment_left'],
    'brakes' => ['bounce_percent' => 2, 'complaint_percent' => 0.25, 'min_sent' => 100],
],
```

## After upgrading

Run the migrations, then:

```bash
php artisan engage:replay-receipts --dry-run
php artisan engage:replay-receipts
```

ZeptoMail's receipts carry UTC times. On a host in another timezone they were read as local time and
matched to the wrong email or to none, so past broadcasts show almost nothing delivered. This matches
the stored webhooks again. It is safe to run twice.
