# A/B testing

There are two kinds of A/B test:

- **In a journey**: a `split` step inside an [automation](./automations.md). It routes each
  person to one of 2–4 weighted message variants, then every path converges back to the next
  step in the journey. Most of this guide covers it.
- **On a broadcast**: 2–4 versions of a one-off message, each sent to a share of the segment.
  See [Broadcasts](#broadcasts) at the end.

![A welcome A/B test in the journey editor: the trigger flows into an "A/B test" split that branches to Variant A and Variant B email sends before converging on Exit, with a live A/B results panel showing each variant's conversions](../images/ab-test-journey.png)

## What a variant is

Each variant is its own send. It carries a `key` (`A`, `B`, `C`, `D`), a `weight`, a channel
`type`, a `template`, and the channel provider that delivers it:

| Field | Values | Notes |
|---|---|---|
| `key` | `A`–`D` | Stable label for the variant |
| `weight` | integer | Share of traffic — relative, so `50/50` and `1/1` are the same split |
| `type` | `email`, `sms`, `push` | The channel to send on |
| `template` | template id | The message body/subject to render |
| `provider` | channel provider | Which configured provider sends it |

Because each variant is a full send, you usually A/B test different templates or subject lines
on the **same** channel — but variants can also differ by channel entirely.

## Deterministic, weighted assignment

Assignment is weighted **and** deterministic. The split hashes the person together with the
node, so a given person always lands on the same variant. Retries and re-runs never reshuffle
the experiment — nobody flips from A to B on a redelivery.

Weights set each variant's share of traffic. A `50/50` split sends half to each; an `80/20`
split biases toward the front-runner while still sampling the alternative.

## Add a split (dashboard)

1. Open the automation in the editor.
2. Add a step with **+ A/B test**.
3. Configure 2–4 variants. For each, set the **weight**, **channel**, **template**, and
   **channel provider**.
4. Add or remove variants as needed — **2 minimum, 4 maximum**.
5. **Publish** the automation.

## Under the hood

Publishing compiles the split into a `split` node plus one generated send node per variant,
wired with per-variant branch edges that converge to the next step. So an A/B test reuses the
same send and routing engine as an ordinary send step — you never hand-author those nodes, the
editor generates them when you publish.

## Example: two welcome subject lines

Test two subject lines for the welcome email, evenly split, with `activated` as the goal:

```
trigger: customer_sign_up
  └─ split (A/B test)
       ├─ A  weight 50  email  provider=postmark  template=welcome_aboard   "Welcome aboard"
       └─ B  weight 50  email  provider=postmark  template=welcome_youre_in "You're in"
  └─ delay: 3 days
  └─ exit

goal: activated
```

Both variants send the welcome email; the journey then waits before the goal window closes.
After a few days you compare which subject line drove more `activated` events.

## Reading the results

The editor shows a live **A/B results** panel for the published version. Per variant:

| Column | Meaning |
|---|---|
| Entered | People routed to this variant |
| Converted | People who then converted |
| Rate | `Converted ÷ Entered` |
| Leading | Badge on the current front-runner |

**Conversion** is the automation's **goal** if one is set, otherwise **completing the
journey**.

Reading the welcome-email example: if A entered 1,000 and converted 220 (22%) while B entered
1,000 and converted 180 (18%), A carries the **leading** badge. Because the split is
deterministic, those cohorts are stable — the numbers move as people convert, not as people get
reassigned.

## Goals only count while a run is active

A goal is only "reached" while a run is still **active**. This matters for A/B tests that
measure a goal:

- An automation with **no delay or wait** completes instantly. A goal set on such an automation
  can never be reached, so conversions show **0** for every variant.
- To measure a goal, the journey must still be running when the goal event fires. Put the
  conversion-defining event **after** a [`delay` or `wait_for_event`](./automations.md), or rely
  on journey-completion as the conversion instead.

Realistic A/B tests measure a goal that happens some time after the message is sent — which is
why the example above waits 3 days before the run exits. See [Concepts](../CONCEPTS.md) for how
runs, goals, and versions relate.

## Broadcasts

A broadcast can test 2–4 versions of its message.

1. Open a draft broadcast and choose **Test another version** in the A/B test panel.
2. Pick a version to edit it in the composer. Version A is the broadcast's own content. B–D
   start as copies of A, and any subject, preheader or body they leave blank sends A's. Layout,
   brand, sender, channel and audience are shared by every version.
3. Set each version's **weight** and choose how the leader is picked: **open rate** (the default
   for email and push), **click rate** (the default for SMS), or **goal conversions** (the default
   once the broadcast has a goal, see below). Opens made by Apple Mail and by scanners are left
   out where they can be told apart, but clicks or a goal say more.
4. Read the size hint under the versions. It estimates the smallest gap this audience can
   reliably detect (95% confidence, 80% power), from the workspace's own rate for the channel
   over the last 90 days, or a typical rate when there are fewer than 200 recent sends. With a
   test group it counts only the group. When it sends in batches it counts everyone, because every
   batch is part of the test.
5. **Send a test** of any version to an address you type (email only). It saves your edits first,
   puts `[Test]` in the subject, and fills in the sample preview profile.
6. Send. The confirmation says how many versions go out.

### Goals

Any broadcast, tested or not, can have a **goal**: a tracked event that counts as success when
a recipient does it within 1, 3, 7, 14 or 30 days of getting it, for example
`session_booked` within 7 days. Each person's window runs from when it was sent to them, so
someone reached on the second day gets as long as someone reached in the first minute. A
broadcast can't be sent until it has a goal or **No goal** is chosen. The delivery report counts conversions out of messages sent, per
version under a test, or as one line for an untested broadcast. A conversion isn't exclusive: someone who
books inside the windows of two broadcasts counts for both.

**The split is exact.** Weights are turned into exact head counts (largest remainder), so a
50/50 test on 9 people goes 5 and 4. Who gets which version is fixed when the broadcast is sent
and stored on each recipient (`broadcast_recipients.variant`), so retrying failed recipients
sends them the same version. People are ordered by a hash of their id and the broadcast's, so
the split doesn't depend on the order the segment returns them.

**Results.** The delivery report shows each version's sent, delivered, opened, clicked,
unsubscribed and (with a goal) converted counts, with rates out of messages sent. A version is
marked **leading** once every version has sends and one of them is strictly ahead on the chosen
rate. Opens, clicks and provider-reported unsubscribes come from the delivery webhooks, so a
provider that doesn't report them shows zero. Unsubscribes from the email's own unsubscribe
page are traced to the message that carried the link (`messages.unsubscribed_at`), and undoing
one takes it off the count.

**Can you trust the gap?** A two-proportion z-test compares the leader with the runner-up on
the chosen metric and gives a verdict:

| Verdict | When |
|---|---|
| `too_early` | A version has fewer than 30 sends, or nothing has been opened, clicked or converted yet |
| `not_clear` | The leader is ahead, but with less than 95% confidence |
| `clear` | 95% confidence or more |

Each version links to its own messages (`/messages?broadcast=<id>&variant=B`).

**Push opens.** Push providers don't report taps, so your app does: every push carries
`trigger_engage_message_id` in its data, and the app sends it to `POST /client/push-opens` when
the push is tapped (an embedded host can call `PushOpens::record()` from its own signed-in
endpoint instead). A tap counts as the push's open and its click, once. **Analytics → Push opens**
compares every push A/B test on open rate, broadcasts and journey A/B steps alike, next to how
soon people open, which tells you how long to wait before you pick a winner.

**MCP.** `get_broadcast` returns the results under `ab_test` (with `verdict` and `confidence`)
and the goal under `goal`. `update_broadcast_draft` takes `goal_event` (an event name; empty
string removes it) and `goal_window_days`, and `ab_test.leader_by` can be `converted` once there
is a goal. `send_test` takes a `variant`.

Liquid can read the version as `{{ broadcast.variant }}`, for example to tag links.

### Test on part of the audience, then send the winner

Tick **Test on part of the audience first** in the A/B test panel and set the **test group**,
for example 20%. When the broadcast sends:

- Only the test group gets a version, split between the versions by their weights as above. The
  group always has at least one person per version, and a group that would cover the whole
  audience holds no one back.
- Everyone else gets a recipient row with the status `held` and no version. Nothing is sent to
  them yet. Who is in the test group is fixed by a hash of their id and the broadcast's (a
  different hash from the one that picks versions, so the two choices are independent).
- The broadcast is marked **completed** once the test group has finished. The held people don't
  keep it in `sending`, so retrying failed test sends still works. The delivery report shows
  them as **Waiting for the winner**, in the outcome bar, the stats, a filter chip and the
  broadcast list.

**Sending the winner.** Under the A/B results the report shows how many people are waiting,
with a version picker (the leader is preselected, but any version can be chosen) and a
**Send version X to the remaining N** button. It asks you to confirm, because it can't be
undone. The held rows take that version, are marked `winner_send`, and go out like any other
send; the broadcast is back in `sending` until they're through. It runs once: a second send is
refused.

The A/B results stay the test group's own numbers after the winner goes out. The winner's send
is left out of them, because the rest of the audience would otherwise swamp that version's
rates. The report says which version went to the rest and when.

**Sending the winner automatically.** Choose **Send the winner after** and set the hours (1–168). `engage:tick` sends the leading version once that many hours have passed since
the broadcast started and the test group has finished, if it has **clearly won** (95% confidence,
the report's own verdict). If none has, nothing is sent on its own: the report says so,
`BroadcastNeedsAttention` fires, and the choice is left to you.

**Sending in batches.** The third choice sends to the waiting people bit by bit, with more of each
batch getting the version that is doing better. See
[Broadcast reports](broadcast-reports.md#sending-in-batches).

**Pausing.** Press **Pause** next to the send button to stop the winner going out on its own.
The held people get nothing while the broadcast is paused, and you can't send the winner by hand
until you unpause it. Time spent paused doesn't count towards the hours you set: a 24-hour wait
paused for 5 hours ends 29 hours after the start. Pausing while the test group is still sending
holds both the rest of the test group and the winner.

The MCP `get_broadcast` tool returns the held count under `counts.held` and the test group's
state under `ab_test.test_group`. The MCP draft tools (`create_broadcast_draft`,
`update_broadcast_draft`) set versions, the test group and the automatic winner through their
`ab_test` argument, and the live tool `send_broadcast_winner` sends the winner to the held people
after a preview and a confirmation; see [MCP](./mcp.md).

## Next

- [Building journeys](./automations.md) — the nodes a split lives among: delay, branch,
  wait-for-event, goal.
- [Analytics](./analytics.md) — workspace-wide metrics beyond a single experiment.
