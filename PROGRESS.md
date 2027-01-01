# trigger-engage — Progress

## v0.1: Engine core — server + Laravel SDK (v0.1.0)

Founding milestone, shipped 2026-07-10. See [SPEC.md](SPEC.md) for architecture.

### Server (`server/`, Laravel 13)
- Schema: workspaces, api_keys, people, events, event_occurrences, automations,
  automation_versions, automation_runs, run_steps, run_event_waits,
  run_goal_subscriptions, templates, channels, messages, suppressions, segments,
  segment membership, broadcasts, and broadcast recipients.
- Ingestion API v1: `POST /events`, `PUT /people/{id}`, `DELETE /people/{id}`, `POST /batch`
  (≤500 items). Auth = combined workspace_id + api_key as HTTP Basic; keys stored sha256-hashed.
- Automation engine: versioned graphs (in-flight runs pin to their version), node types
  trigger / delay (duration or until-time in workspace tz) / wait_for_event / branch /
  send_email / send_sms / send_push / exit,
  re-entry policies (every_time, one_active_run_per_person, once_ever_per_person),
  pre-dispatch per-(run,node) send reservations, matcher idempotency and
  per-automation locking, suppression checks, configurable send retry/backoff,
  and `engage:tick` for durable delays, event-wait timeouts, and retry wakeups.
- Email channel: on-the-fly SMTP mailer from encrypted workspace credentials (ZeptoMail-ready),
  log/array drivers for dev/tests; rendered snapshot + status stored per message.
- Templating: Liquid filters/control flow with `{{ person.* }} / {{ event.* }}`
  context; missing variables render empty and are written to the run step. Email templates
  have editable content, sender, branding, colors, links and footer copy with the current
  Mytherapist.ng shell as the default, exact live preview, CSS inlining, and plain-HTML fallback.
- React + Inertia + React Flow UI: responsive SaaS app shell with dedicated Overview,
  Automations, Events, Templates, Channels and Runs pages; workspace-scoped setup,
  draggable automation editing, event correlation and timeout paths, immutable publish,
  per-run timelines, metrics, and pause controls.
- `engage:workspace` command + DemoSeeder (working sign-up → delay → welcome-email automation).
- 92 tests green, including full-loop, branch routing, event correlation and timeout races,
  automation-wide goal stopping and cancellation,
  delayed-worker precedence, re-entry, matcher/job replay,
  send retry/backoff, template warnings, UI workspace isolation, suppression,
  no-email skip, and version-pinning coverage.

### Laravel SDK (`laravel-sdk/`, `trigger-engage/laravel`)
- `TriggerEngage::identify()` / `::setProperties()` / `::event()` facade; queued by default, sync mode available.
- Initialization requires the combination of `TRIGGER_ENGAGE_WORKSPACE_ID` + `TRIGGER_ENGAGE_API_KEY`
  (Basic auth pair) plus endpoint; disabled ⇒ silent no-op.
- Fail-open transport: HTTP errors log and swallow — never throws into app code.
- Idempotency keys minted at call time so queue retries can't double-trigger automations.
- `TriggerEngage::fake()` with assertEventSent / assertIdentified / assertEventSentTimes /
  assertEventNotSent / assertNothingSent / assertPropertiesSet. 9 tests green (Testbench).

### Next (v0.2)

Completed production-hardening pass:
- Draggable React Flow canvas view plus delay/email/SMS/push step editing.
- Termii SMS and OneSignal push drivers with encrypted workspace credentials.
- Authenticated, idempotent delivery webhooks and message delivery/open/click/bounce state.
- Per-run timeline, 30-day workspace metrics, signed unsubscribe links, and suppression updates.
- Redis/Horizon, scheduler, Postgres and Nginx Docker deployment.
- Mytherapist `off` / `shadow` / `primary` adapter, defaulting to `off`.
- Durable wait-for-event nodes with correlated matching, explicit timeout paths,
  atomic match-vs-timeout claiming, and timeline visibility.
- Automation-wide goal/stop events with correlated matching, durable per-run
  subscriptions, retry/wait cancellation, and goal-aware run timelines.
- Customizable email-template editor and server-rendered preview with the current
  Mytherapist.ng email design as the default for new and existing templates.
- Polished WYSIWYG email composer with visual/HTML modes, rich formatting, links,
  email buttons, Liquid variable insertion, undo/redo, and live exact preview.
- Searchable People profiles with typed Customer.io-style properties, API/SDK merge and
  deletion operations, property-aware template context, activity counts, and segment history.
- Responsive sidebar navigation and focused management sub-pages, with authenticated
  workspace scoping verified across every section.
- Manual and event-driven segments, idempotent membership API/SDK operations, and
  one-time email/SMS/push broadcasts with audience snapshots, suppression checks,
  per-recipient status, and duplicate-send protection.
- A protected All people segment is provisioned for every workspace, backfills
  existing profiles, follows new identified and anonymous profiles, and can be
  selected directly for workspace-wide broadcasts.
- Segment management pages provide searchable member lists, manual add/remove,
  rename and description editing, protected defaults, and history-safe deletion.
- Dual distribution from one codebase: the standalone server remains deployable
  under `/app`, while `trigger-engage/server` installs into Laravel 10-13 with
  isolated migrations, published dashboard assets, host-authenticated routes,
  an in-process SDK dispatcher, and `engage:install` provisioning.

### Channel connection testing

- "Test connection" on the Channels page probes provider credentials before saving,
  via `POST /channels/test` → `ChannelConnectionTester`. SMTP opens and authenticates a
  live connection using the same Symfony transport the send path builds (nothing is sent);
  Termii checks the balance endpoint and OneSignal validates the app ID + REST API key.
- Results surface as flash success/error (new shared `flash.error` prop and Layout banner);
  no channel row is persisted by the probe.

### Broadcast composer — edit and preview at send time

- Broadcasts now own their message content. New `subject`, `body`, `layout`,
  `preheader`, `settings`, `from_name`, and `from_address` columns snapshot the chosen
  template when a draft is created, so per-campaign edits never mutate the shared template.
- New `Broadcasts/Edit` compose page (Customer.io-style): editable subject, body (WYSIWYG
  for email), branding, and sender, alongside an exact live preview. Creating a draft
  redirects straight into it; the broadcast list links drafts to "Edit & preview" and sent
  broadcasts to a read-only "View content".
- `GET /broadcasts/{id}/edit` + `PUT /broadcasts/{id}` (draft-only guard); the composer reuses
  the existing `POST /templates/preview` renderer. `BroadcastController` and `TemplateController`
  share a new `EditsMessageContent` trait (rules, normalization, preview), and the React editor
  UI is a shared `MessageComposer` component reused by both the template and broadcast editors.
- Send path renders `Broadcast::messageTemplate()` (the broadcast's own content, falling back to
  the template) instead of the live template, so edits ship exactly as previewed. 4 new feature
  tests cover snapshot-on-create, scoped composer + preview, content override on send, and the
  sent-broadcast read-only guard; full suite 70 green.

Credential-dependent gates remain documented in `PRODUCTION.md`: real provider
verification, shadow comparison, published SDK packaging, deployment and cutover.

## v0.5: Customer.io parity — segments, A/B, identity, analytics (v0.5.0)

Shipped 2026-07-11. Four capabilities closing the biggest gaps against Customer.io's
platform. Full suite 87 green (server) + 9 (SDK).

### Dynamic rule-based / attribute segments
- New segment `type=rule` with a boolean rule group (`{match: all|any, conditions:[…]}`).
  Conditions are attribute predicates (`plan equals premium`, using the full operator set:
  equals/not_equals/gt/gte/lt/lte/contains/exists/not_exists) or behavioural
  (`performed | did-not-perform <event> within N days`, 0 = ever). Expresses audiences like
  "booked but not attended in 30 days", "premium plan", "inactive 14 days".
- `SegmentRuleQuery` translates a rule group into a People query and is the single source of
  truth for both full recompute and single-person membership, so the two never disagree.
- Membership is materialized into `segment_person` (source=`rule`) so broadcasts and everything
  else keep working unchanged. It stays current three ways: incrementally per-person on new
  events (`ProcessEventOccurrence`) and profile edits (person API), and via a periodic
  `engage:tick` sweep that recomputes stale segments to catch time-based drift.
- Rule builder UI on the Segments page (match all/any + attribute/behaviour condition rows),
  editable after creation via `PUT /segments/{id}` with immediate recompute. Manual/event
  segments and the membership API are unchanged; the API still rejects non-manual edits.

### A/B testing — split node with per-variant results
- New `split` step (2–4 weighted variants, each its own channel + template). At publish it
  compiles to a `split` node plus one generated send node per variant, wired with per-variant
  branch edges that converge to the next step — reusing all existing send + branch-routing
  logic. The linear editor round-trips it via `config.variants`.
- `RunEngine` assigns variants deterministically (hash of person + node id) so a person always
  lands on the same variant and retries never reshuffle the experiment; assignment is recorded
  on the run step.
- Live per-variant results on the automation editor: entered, converted, and rate, where
  conversion is the automation goal (or journey completion when there is no goal), with a
  "leading" badge for the front-runner. Flow canvas renders the split with labelled A/B
  branches and variant nodes.

### Anonymous → identified profile merge
- `people.anonymous_id` (+ nullable `external_id`) and `event_occurrences.anonymous_id`. Events
  and profiles can now be recorded against a device/session `anonymous_id` before signup;
  anonymous profiles accumulate attributes and contact info.
- On `identify` with an `anonymous_id`, the anonymous profile is folded into the known person:
  its events, messages, runs, goal subscriptions, suppressions and segment memberships are
  reassigned (respecting unique constraints), attributes merged underneath the known ones
  (identity wins), and the empty shell deleted — all in one transaction. Late anonymous events
  still attribute to the person via a claimed device id.
- API: events accept `person_id` **or** `anonymous_id` (`required_without`); `PUT /people/{id}`
  and `/batch` accept `anonymous_id`. SDK contract extended with optional `anonymousId` on
  `identify()` and `event()` across the HTTP, embedded, and fake dispatchers (backward compatible).

### Time-series analytics & charts
- New Analytics page + nav item with a 7/14/30/90-day range selector. Stat tiles (messages,
  delivered, failed, runs, events) each show a period-over-period delta.
- Zero-filled daily series (portable day-bucket expression per DB driver) drive dependency-free
  inline-SVG charts: a sent-vs-delivered area trend with hover crosshair, runs/day and
  events/day trends, a delivery funnel (sent → delivered → opened → clicked), and a per-channel
  delivered/failed breakdown. `AnalyticsController` is fully workspace-scoped.

### Mytherapist.ng lifecycle workspace seeder
- `database/seeders/MytherapistLifecycleSeeder.php` (`php artisan db:seed --class=MytherapistLifecycleSeeder`)
  seeds the production-shaped "Mytherapist.ng" workspace (Africa/Lagos): the full 38-event
  lifecycle taxonomy, nine templates with the approved copy from the engagement/lifecycle
  messaging recommendation, log-email + OneSignal channels (credentials to be filled in
  Channels before launch), and six active journeys — new-user activation, interrupted
  booking, payment recovery, first-session continuity, therapist readiness, and Wellness
  Step reminders (goal correlated per `wellness_step_id`).
- Design note encoded in the activation journey: event waits only match occurrences recorded
  after the wait registers, so the timed_out path re-checks the synced
  `person.email_verified` attribute before sending the verification nudge.
- Prints the workspace id + API key for the backend `TRIGGER_ENGAGE_*` env block; re-running
  is guarded (delete the workspace to re-seed).

### Segment management parity (v0.6.0)
- Rule engine: nested AND/OR groups (3 levels, recursive `SegmentRuleValidator` shared by
  store/update/preview), event count comparisons (`count_operator` gte/lte/eq + `count`), and
  segment-membership conditions evaluated against materialized `segment_person` rows (self-
  reference rejected; chained rule segments converge via bounded multi-pass person sync).
- Management: audience preview endpoint (count + sample, nothing saved), duplicate (rule copies
  recompute, manual copies snapshot members), streamed CSV export, and CSV import into manual
  segments (external_id/email matching, optional create-missing, 5000-row cap, source `import`).
- Automations: confirmed membership changes emit `segment_entered`/`segment_left` occurrences
  (All people excluded by design — creation noise), trigger nodes take optional payload
  `filters` checked by the matcher, and a new `segment` node branches on membership; the
  builder gained Segment filter steps + a Trigger filters panel, and the segments builder
  gained groups/counts/segment rows + live preview.
- 17 new feature tests (SegmentManagementTest, SegmentAutomationTest); full suite 109 green.
  Gotcha fixed along the way: a stale `bootstrap/cache/config.php` leaks the dev env into
  phpunit (CSRF 419s everywhere + RefreshDatabase wiping the dev sqlite) — `php artisan
  config:clear` before testing.

### Expo push channel (v0.6.0)
- Second push driver alongside OneSignal, with a different addressing model: OneSignal is
  given a user *alias* and owns the device tokens; Expo is given the *tokens*, so profiles
  carry them on `expo_push_tokens` (list) or `expo_push_token` (string). A send fans out to
  every token in one `/--/api/v2/push/send` call. Non-Expo values are filtered out so a stray
  FCM token cannot poison the batch, and a profile with no usable token skips the send
  entirely (no message row), matching how SmsChannel treats a missing phone.
- `PushChannel` refactored from hardcoded-OneSignal into driver dispatch; the OneSignal path
  and its webhook are untouched. Credentials: optional `access_token` (only needed when the
  Expo project enforces one), plus `priority`, `sound`, and `android_channel_id`.
- Delivery feedback is *pulled*, not pushed — Expo publishes no webhook. A send stores its
  per-token ticket ids in the new `messages.pending_receipts` column; `PollExpoPushReceipts`
  (queued per workspace from `engage:tick`) drains them via `/--/api/v2/push/getReceipts` and
  settles each message. Expo only retains receipts ~24h, so older rows are abandoned rather
  than polled forever.
- Partial fan-out failures still count as `sent` — one dead tablet must not hide a delivered
  phone; the rejections land on `message.error`. Only a total rejection fails the message.
- `DeviceNotRegistered` (at ticket or receipt time) prunes that token from the profile rather
  than writing a suppression: suppressions are a permanent channel-wide gate, and a reinstall
  issues a fresh token, so suppressing would silently mute a reachable person forever.
- Channel connection test probes with an empty receipt lookup — free, sends nothing, and still
  exercises the access token when enhanced security is on.
- 10 new feature tests (`ExpoPushTest`); full suite 120 green.

## Broadcast delivery reports — failure made legible

Shipped 2026-08-03. Born from a real embedded-production incident: a send reported
"8 skipped/failed · 8 total" and the causes sat unread in `broadcast_recipients.error`,
reachable only over SQL.

- `GET broadcasts/{broadcast}` — the delivery report: segmented outcome bar; sent, skipped,
  and failed as three separate counts (skipped = expected, no address or unsubscribed;
  failed = something broke); reasons grouped by distinct error so a crash hitting 200
  people reads as one row; status-filterable, paginated recipient table linking each
  person. Known machine reasons render in plain language; unexpected errors show raw text.
- `POST broadcasts/{broadcast}/retry-failed` — re-queues only the failed rows under the
  sender's lock; refuses mid-send; skipped rows are excluded by design. The send job was
  already idempotent for re-dispatch (reuses the recipient's message row).
- Pre-send audience preview on drafts (one conditional-aggregation query each): the send
  confirmation now reads "Send to 3 of 8 — 5 will be skipped (no email address)" before
  the surprise. Destination predicates mirror the send job exactly: empty strings are
  missing, and push resolves `onesignal_external_id ?? external_id`, so anonymous
  profiles with neither count as unreachable.
- Hardening found by adversarial review: both dispatch loops (send + retry) now
  swallow-and-report per-recipient throws — on the sync queue one throwing job would
  otherwise strand every recipient after it as `queued` with the broadcast wedged in
  `sending` and no recovery path in the UI.
- One shared `StatusBadge` (completed rendered emerald on two pages and grey on a third);
  send-confirm copy moved to `lib/broadcastCopy` and says "unsubscribed or suppressed" —
  bounce-suppressed is not unsubscribed.
- 15 new feature tests (`BroadcastReportTest`); full suite 139 green.

## Editor fidelity guard — the editor can no longer silently rewrite a journey

Shipped 2026-08-03. Born from the second founding incident: republishing the seeded
"New user activation" journey from the editor silently deleted its verification branch
and merged its timeout paths, and the failed attempts before it rendered no error at all.

- `Engine\EditorFidelity` — answers "can the editor round-trip this stored graph without
  changing behaviour?" Validates each node's complete out-edge SET against buildGraph()'s
  shapes (missing edges matter as much as wrong ones: a dead-end step would be spliced
  back onto the spine), rejects unlabeled edges that `Graph::after()` would let answer for
  every branch outcome, and checks config the rebuild can't reproduce: correlation rules
  without editor-level scalar mirrors on waits AND goals, timeout_action contradicting the
  timed-out edge, split variants desynced from their generated send nodes, custom retry
  backoffs, duplicate node ids.
- The editor opens such journeys with a banner naming each issue and holds Publish behind
  an explicit acknowledgement; `publish()` enforces the same server-side, before
  validation. An acknowledged publish submits only expressible steps, with payload-index →
  card-index mapping so errors still paint the right card.
- Failed publishes are finally visible: step errors re-key to `steps.{index}`, prefix
  "Step N", paint the offending card, and summarise in the Publish panel — which also now
  warns that publishing a paused automation reactivates it.
- `inferTimeoutAction()` recognises exit nodes by TYPE (seeded journeys name theirs
  'done'); a stop-on-timeout used to round-trip as "continue".
- Adversarial review of the first version produced 12 confirmed counterexamples
  (empirically, against this codebase — including the seeded Wellness Step goal, whose
  correlation a republish would have emptied, making any completed step complete every
  pending run). The rewrite covers all 12, each pinned by a test.
- 18 feature tests (`EditorFidelityTest`); full suite 157 green.

## Mixed-fleet push: Expo skip semantics + OneSignal key compatibility

Shipped 2026-08-03 for the Mytherapist.ng deployment (users on OneSignal, Caregiver App
therapists on Expo). OneSignal sends and the connection tester now try "Key" auth and
fall back to "Basic" on 401/403, so legacy REST keys deliver instead of failing every
send. Broadcast skip semantics are driver-aware via the shared
`PushChannel::destinationFor()`: an Expo broadcast to a token-less person is an expected
skip (not a failure), and the pre-send audience preview counts token presence rather
than external ids. The seeder ships a second push channel ("Caregiver App push (Expo)")
alongside OneSignal. Suite 159 green.

## Runs survive a lost advance job

Fixed 2026-10-01. A run is `running` only while a worker walks it, but nothing ever
looked at one that stayed `running`. `AdvanceAutomationRun` drops itself when its
WithoutOverlapping lock is refused (`dontRelease()`), and `engage:tick` only woke
`waiting` runs, so a lost job stranded its run for good. On Mytherapist.ng the
production cache store was dropping writes: every run since setup sat on its trigger,
thousands of them, and nothing was sent. `engage:tick` now re-dispatches runs left
`running` and idle for 15 minutes (past the lock's 10-minute expiry), at most 500 a
tick. Each attempt is claimed in a new `automation_runs.recovery_attempted_at` column
and not repeated within the same idle period, so a backed-up queue rotates through the
backlog instead of stacking duplicate jobs on the lowest ids. `updated_at` is left
alone, because it drives the give-up deadline. It skips runs with a `processing` send, which the existing reconciliation
settles against the message ledger. A run idle for more than 72 hours is failed with
a reason in `context.failure` instead of sending days late. All three are
configurable under `stalled_runs`. `AdvanceAutomationRun::failed()` fails its run
with the exception message once the queue gives up (on the sync queue, the first
exception). The tick catches and reports per run, so one broken run no longer stops
the sweep for everyone after it. The run page shows `context.failure`; `dist/build`
was rebuilt.

Resuming runs exposed a second gap, found in review. Delay, branch, segment and split
nodes recorded their step and then updated the run in two separate writes, and on
re-advance a node with a step record was simply walked past. A worker that died
between the writes left a delay that would be skipped (a three-hour wait sent after
15 minutes) or a branch whose answer was lost (no labelled edge matches, so the run
ended silently). `RunEngine::checkpoint()` now writes both in one transaction, and
`resumeFromStep()` restores a half-written node from its step: a delay re-parks until
the wake time it recorded, and a branch, segment or split gets its recorded answer
back. `StalledRunRecoveryTest` has nine tests (eight fail without the fix), run on
SQLite and on MySQL 9.5; suite 177 green on SQLite. On MySQL, 8 older tests in
audience preview, broadcast composer and attribute order fail, on `main` too.

## Until-time delays follow the host application's clock

Fixed 2026-09-30. `RunEngine::wakeAt()` returned an until-time target converted to UTC,
while `engage:tick` compares `wake_at` against `now()` in the host app's timezone. On a
UTC host that is the same instant; on Mytherapist.ng (Africa/Lagos) every 10:00 email and
12:30 push left at 09:00 and 11:30. The target is now converted to `config('app.timezone')`,
so a Lagos host stores 12:30 and wakes at 12:30, and a UTC host embedding a Lagos workspace
still stores 11:30. Surfaced by a mock-environment run of the Letters from Ify journeys
(real MySQL, real queue worker, MailHog, faked OneSignal). Three tests in
`UntilTimeHostTimezoneTest` (two fail without the fix); suite 162 green.
## Push deep links, email reply-to, delivery settings that survive the editor

Shipped 2026-09-27 for the Mytherapist.ng "Letters from Ify" journeys. A push template
can now carry `settings.url` (the deep link the tap opens; OneSignal `url`, Expo
`data.url`) and `settings.data` (extra key/values merged under the reserved message-id
key). Both render through Liquid, so a journey can point at the therapist in the
trigger payload: `mytherapistng://book/{{ event.therapist_id }}`. An email template can
carry `settings.reply_to` / `settings.reply_to_name`, set on the envelope by
`TemplatedMail`, so a message written in a person's voice can send replies to a
mailbox a human reads. `EditsMessageContent` keeps these delivery keys apart from the
layout keys: validated, blanks dropped, preserved on every save (non-email templates
used to be normalised to `settings = null`, which would have wiped a deep link on the
first edit), and handed back to the editor via `editorSettings()`. The composer gained a
"Where the tap goes" panel for push and reply-to fields under the sender override;
`dist/build` rebuilt with `npm run build:package`. Six new feature tests; suite 165 green.

### Letters from Ify: the two journeys, seeded

**Bottom line:** `IfyJourneysSeeder` publishes the welcome (both tracks) and the
after-first-session journeys with Ify's copy, pauses the two unsigned journeys
they replace, and gates entry behind a 5/95 canary split. Nothing sends until
the workspace's email channel leaves the `log` driver and OneSignal has keys.

- **Why.** The approved "Letters from Ify" sequences needed to exist as graphs
  the embedded engine runs, not as a page. The seeder is the deploy artefact:
  `php artisan db:seed --class=IfyJourneysSeeder` on the droplet, after
  `MytherapistLifecycleSeeder` (it reuses that workspace and channels).
- **Shape.** Welcome: `user_registered`, once ever → 15-min settle → `split`
  (send 5 / hold 95, deterministic per person) → `person.email_communication
  equals true` gate → `person.onboarding_intent equals self_help` picks the
  tools track, everything else the therapy track. Seven messages over
  fourteen days, emails at 10:00 and pushes at 12:30 Lagos, each step a relative
  delay plus an `until_time` node (that node snaps to the *next* wall-clock
  time, so a 12:30 push followed by "1 day + 10:00" lands two days later — the
  delays are sized for that). Track B's Prime steps sit behind an
  `email_marketing` gate. Goals: `appointment_booked`, `prime_subscribed`.
  After first session: `first_session_completed`, once ever → canary → gate →
  +3 h email → day 2 10:00 branch on `person.first_session_rating` (gte 4 →
  rebook track, exists → switch track, else the unrated blend). Goals:
  `next_session_booked`, `appointment_booked`, `session_invitation_sent`,
  `wellness_step_completed`.
- **Templates.** 25, named `Ify · …`: 14 emails from "Ify from Mytherapist.ng"
  <care@> with Reply-To support@ and the pen-name line in the footer note; 11
  pushes each with a `settings.url` deep link, titles ≤ 10 words, bodies ≤ 120
  characters, no therapist names on a lock screen. Liquid conditionals carry the
  sponsored and student lines. Re-runs never overwrite edited copy.
- **Two CRM hooks the graphs depend on.** `first_session_rating` is now an
  identify trait (first star rating, synced the moment the first review lands)
  so the day-2 branch reads the person instead of racing an event wait; and
  `prime_subscribed` fires from `PrimeSubscriptionService` on a new membership
  (checkout with welcome, invite, reward creation — never a renewal or a family
  extension) followed by a sync so `has_prime` is fresh.
- **Package.** Needs `trigger-engage/server` with push deep links, reply-to and
  delivery settings that survive the editor (its PROGRESS, 2026-09-27); the
  vendor copy here was patched by hand to run the tests until that lands via
  `composer update trigger-engage/server -w -m`.
- **Tests.** `IfyJourneysSeederTest`: both journeys active with the right
  triggers and the retired ones paused; every edge, branch label, split
  variant, template and goal resolves; every email replies to support and every
  push has a deep link within budget; the branches evaluate the intended
  attributes; the conditional lines and the rebooking deep link render; a
  re-run adds nothing; and one real welcome through the embedded engine sends
  Ify's first email on the tools track fifteen minutes after `user_registered`
  while a held-back person gets nothing. CRM tests cover the rating trait and
  the Prime event.

**Needs:** the package release, `vendor:publish --tag=trigger-engage-assets
--force`, the email channel on SMTP with ZeptoMail credentials,
`engage:setup-push`, both backfills, then republish the split at 90/10.

## Segments at scale: chunked recompute, cards that fit

- **Recompute no longer binds every member.** `SegmentManager::recompute()` deleted stale rule rows
  with `whereNotIn('person_id', <every matching id>)`, and MySQL caps a statement at 65,535
  placeholders, so a segment past that size could no longer be recomputed. Stale rows are now
  worked out in PHP and deleted `SegmentManager::WRITE_CHUNK` (500) at a time; inserts already
  were. Entered/left events are recorded exactly as before.
  `test_recompute_deletes_in_chunks_however_many_people_match` fails on the old code (one
  delete bound 1,202 ids).
- **Segment cards fit their column.** The footer (public id, Duplicate, Edit rules, Broadcast,
  Manage →) was one row that could not wrap, so in the three-column grid it ran into the next
  card and widened the page (1,382px at a 1,280px viewport, 514px on a 390px phone). It wraps
  now, links never break mid-label, the member-count pill stays on one line, and one member
  reads "1 person".

## Messages log: what was sent, to whom, and what happened

- **A Messages page.** Every email, SMS and push message in the workspace, newest first, with
  the person, the subject (or the start of the text), where it came from (automation and run,
  or broadcast) and its status plus the delivered/opened/clicked signals the provider reported.
  Filters: status (sent, delivered, failed or bounced, still sending, each with a count),
  channel, automation, broadcast, period, and a search over address, subject and person id.
  Email rows never load their rendered HTML; SMS and push rows load a 160-character excerpt.
- **A page per message.** The exact content that went out (email in a sandboxed frame whose
  links cannot navigate, so the live unsubscribe link in it is inert), the error, attempts,
  template, provider id, and a delivery timeline that says "Not reported" rather than implying
  a step didn't happen.
- **Everything links to it.** The Overview's Messages / Delivered / Failed-or-bounced tiles open
  the matching 30-day view; the person page lists recent messages and runs and its Runs and
  Messages counts link to filtered lists; run timelines link each send and show its error;
  broadcast reports link each recipient's message and the broadcast's whole message list.
- **Runs can be filtered** by status (including "a step failed": a failed send is skipped by
  default, so the run still completes green), automation and person, and show
  "1 step failed" next to the status. Automation and person names are links.
- 7 feature tests (`MessagesLogTest`).

## Subscription topics and a real unsubscribe page

- **Topics.** A workspace defines subscription topics ("Care reminders", "Product news") on a new
  Subscriptions page, each either everyone-until-they-opt-out or opt-in only. A template or a
  broadcast names its topic (a broadcast copies its template's and can change it); the engine
  and the broadcast sender skip anyone who opted out ("person unsubscribed from Care
  reminders" on the run step, "Opted out of this topic" in the delivery report), and the
  broadcast send confirmation counts them. Messages record their topic.
- **A topic can follow a profile property.** Name a true/false property (Mytherapist.ng's
  `email_communication`) and the host app's setting is the preference, so broadcasts finally
  respect the same opt-outs the Ify journeys check with gate steps. Changing such a topic writes
  the property back and fires `SubscriptionChanged`; an embedded host listens for it to save the
  choice in its own settings, or its next profile sync puts the old value back.
- **One store per layer.** Channel-level unsubscribes stay `suppressions` rows (channel or
  'all') plus the legacy `people.unsubscribed_at`; `Services\Subscriptions` is the only code that
  reads or changes either. Resubscribing one channel after "everything" leaves the other channels
  off. A bounce or spam complaint can only be lifted from the dashboard, after a warning.
- **The unsubscribe page** is branded (logo, colours, support address from the message's
  template), names the topic ("Stop “Care reminders” emails?"), offers "stop all emails instead",
  confirms with an undo, and links to a **preference centre** (signed, per person) with every topic
  and every channel the person can be reached on. It no longer says "workspace" or "sms".
- **One-click unsubscribe (RFC 8058).** Every email carries `List-Unsubscribe` and
  `List-Unsubscribe-Post`; mailbox providers POST to a signed route outside the web middleware
  group (no session, no CSRF). Gmail and Yahoo require this of bulk senders.
- **Person page** has a Subscriptions panel with a switch per channel and per topic.
  **API:** `GET|PUT /api/v1/people/{id}/subscriptions` with `{"topics": {"key": bool}, "channels": {"sms": bool}}`.
- New tables are prefixed (`engage_subscription_topics`, `engage_subscription_preferences`) like
  `engage_api_keys`, so they cannot collide with a host's tables. 12 feature tests
  (`SubscriptionPreferencesTest`).

## Channels can be edited, re-tested and deleted

- **Edit in place.** Rename a channel, change its credentials, or move it to another driver of
  the same type (the seeded log email channel onto SMTP is now an edit, not SQL). Automations and
  broadcasts keep pointing at the same channel id, so they pick the change up on the next send.
  Secrets (passwords, API keys, tokens) are never sent to the browser: the page only says which
  are saved, and a secret left blank on edit keeps the stored one. A stored secret is never
  carried into a different driver.
- **Test what is saved.** Each card has a Test button that probes the stored credentials; the edit
  form's "Test these settings" probes the form, filling blank secrets from the saved channel.
- **Delete, safely.** A channel still named by an automation's published version, by an older
  version a run is still on, or by a broadcast cannot be deleted, and the error names where it is
  used. A send step with no channel uses its type's default, so it counts against the default.
  Deleting the default promotes the next channel of that type. "Make default" moves it.
- **Each card explains delivery tracking**: Termii and OneSignal cards show their webhook URL with
  a copy button, SMTP says it has no delivery receipts, Expo says receipts are polled, and a log
  channel carries an amber "no one receives these" warning.
- 10 feature tests (`ChannelManagementTest`).

## One brand per workspace

- **A Brand page** sets the logo, name, tagline, links, colours, app badges and footer copy for
  every branded email in the workspace, with a live preview rendered through the real layout.
  It stores only what differs from `config('email_templates')`, and "Reset to defaults" clears it.
- **Templates and broadcasts store only their overrides.** The composer still shows every brand
  setting (filled from the workspace brand), but saving keeps just the keys that differ from it,
  so a new logo reaches every email that didn't pick its own. The composer says how many
  settings differ and "Use workspace brand" resets them; "Restore Mytherapist.ng", the host's
  brand hard-coded into the open-source UI, is gone. The Brand page lists templates that
  override part of it, and which parts.
- **Resolution** is one function, `EmailLayoutRenderer::normalizeSettings($settings, $workspace)`:
  configured defaults, then the workspace brand, then the message's overrides. Sends, previews,
  the template editor and the broadcast composer all go through it.
- **Migration** `2026_11_06_000018` adds `workspaces.brand` and slims every email template's and
  broadcast's stored settings to the keys that differ from the defaults they were edited
  against (hex colours compared case-insensitively). With no brand set yet, every email renders
  exactly as before; delivery settings (reply-to, push URL and data) are untouched.
- The unsubscribe page and preference centre use the workspace brand too.
- 8 feature tests (`WorkspaceBrandTest`, including the migration on old-style rows); two older
  tests now assert that brand keys are filled in the editor rather than stored on the template.

## Client keys: events straight from browser and mobile apps

- **Publishable client keys** (`pk_…`), issued on a new **Connect your app** page together with an
  identity secret shown once. A client key only works on `/api/v1/client/*`; the Basic-auth API
  now also refuses revoked keys and any client key, so a key shipped in an app can't read or
  delete people.
- **Identity is signed by the host.** An app acts as a person only with `X-TE-Person` plus
  `X-TE-Identity` = HMAC-SHA256(person id, identity secret), computed on the host's server
  (`Support\ClientIdentity::token()` when embedded). A wrong token is a 401, never a silent
  anonymous fallback. Without a person, events go to an anonymous device profile, merged on
  identify.
- **Endpoints:** `POST /client/events` (idempotency keys namespaced per client key; a key can be
  limited to named events), `POST /client/identify` (merges the device, sets the app's own
  properties but never email, phone, push tokens or last-seen), `POST|DELETE /client/push-tokens`
  (newest 10 Expo tokens kept). CORS preflights are answered, and a key can be limited to origins.
- **Last seen.** Every identified client request stamps `last_seen_at` and `last_seen_platform` on
  the person, at most every five minutes.
- **Connect your app** also shows the workspace id and endpoint with copy buttons, lists every
  key with when it was last used, creates server keys (shown once) and revokes keys. A
  standalone dashboard won't revoke its last server key, which it signs in with.
- The browser and React Native SDK is a separate package, `@trigger-engage/js` (`js-sdk/` in the
  monorepo). API reference in `docs/API.md`. 10 feature tests (`ClientApiTest`).

## MCP server for AI agents (read-only)

- **`POST /mcp`** (embedded: `/trigger-engage/mcp`, opt-in with `TRIGGER_ENGAGE_MCP_ENABLED`) is a
  stateless Streamable-HTTP MCP server, authenticated with a server key as a Bearer token or the
  API's Basic pair. Client keys and revoked keys are refused. It has 23 read-only tools covering the
  workspace, events, attributes, channels, topics, people, segments (with live rule previews),
  templates (rendered for a real person), automations as plain-language steps with per-step
  outcomes, runs, messages, broadcasts, analytics, and `diagnose_delivery`, which says why a person
  did or didn't get an automation's or broadcast's message.
- **Privacy:** emails and phones are masked unless `TRIGGER_ENGAGE_MCP_REVEAL_CONTACT_DETAILS` is on.
  Push tokens, secret-named fields and signed-link signatures are always redacted.
- The Analytics numbers and the broadcast audience estimate moved into `Services\Analytics` and
  `Services\BroadcastAudience`, which the dashboard and the MCP server share. Guide:
  `docs/guides/mcp.md`. 30 feature tests (`McpServerTest`, `McpToolsTest`, `McpDiagnoseDeliveryTest`).

## MCP drafting: agents draft, people publish

- **11 drafting tools**, offered only when the caller may write (`TRIGGER_ENGAGE_MCP_WRITES`, or a host's
  `trigger-engage.mcp.can-write`): create/update/duplicate templates, create/update segments, broadcast
  drafts, journey drafts (create, update, discard) and `send_test` to the caller's own address. Write
  tools are annotated as such, so clients ask before calling them. `get_workspace` shows the latest changes.
- **Nothing reaches a person.** Templates a live journey sends (or people are still moving towards) and
  segments a live journey or another segment depends on are refused. Agent segments fill without
  `segment_entered` events (`SegmentManager::recompute(quiet: true)`). Broadcasts stay drafts. Test sends
  log no message.
- **Journey drafts** (`automations.draft_graph`) sit beside the live version. The editor opens them under an
  "Unpublished draft" banner with Publish draft / Discard draft. Publishing clears the draft. The editor's step
  rules, reader and graph builder moved into `Engine\JourneySteps`, shared with the tools.
- Every write lands in `engage_audit_events`. 12 feature tests (`McpDraftingTest`).

## MCP live actions: preview, then confirm

- **4 live tools**, offered only when the caller may act (`TRIGGER_ENGAGE_MCP_LIVE` or a host's
  `trigger-engage.mcp.can-act`): `publish_automation` (publishes a draft, or resumes a paused journey),
  `pause_automation`, `send_broadcast` and `retry_broadcast_failures`. Annotated destructive.
- **Two calls each.** The first changes nothing and returns a preview plus a confirmation
  (`Mcp\Support\Confirmation`: HMAC over caller, action, record and a fingerprint of the previewed state, 10 minutes).
  It dies on expiry, another caller, another record, any change to what was previewed, and after use.
  Nothing is stored.
- Publishing rebuilds the draft through `JourneySteps` first, so a deleted template stops it. A broadcast
  nobody could receive is refused.
- Retry moved from `BroadcastController` into `BroadcastSender::retryFailed()`. Both send paths can
  dispatch after the response (`afterResponse: true`), so an MCP send on a sync queue doesn't time the
  client out. 9 feature tests (`McpLiveActionsTest`).


## A default template for broadcasts (v0.2.0)

- Each workspace has one **default broadcast template** per channel (`templates.is_default`, like
  `channels.is_default`). The create form opens with it selected, and switching channel picks that
  channel's default, so a broadcast no longer waits for someone to write a template first.
- A workspace without one gets a plain starter the first time the Broadcasts page loads
  (`Services\BroadcastTemplates`): "Broadcast starter (email|SMS|push)", greeting
  `{{ person.first_name | default: "there" }}`. The email starter keeps the workspace brand.
- The Templates page marks the defaults and has **Use for broadcasts** on the rest (`POST templates/{template}/default`,
  one per channel). `POST broadcasts` without `template_id` starts from the channel's default.
- Needs `php artisan migrate`. The MCP `create_broadcast_draft` tool still takes a `template_id`.
  4 feature tests (`DefaultBroadcastTemplateTest`).

## Hosts hear about dead Expo tokens (v0.2.0)

- When Expo reports a token as DeviceNotRegistered, at send time or in the receipt poll, `PushChannel::forgetExpoToken()` now dispatches `TriggerEngage\Server\Events\ExpoPushTokenForgotten` with the person and the token.
- An embedded host that keeps its own token list listens for it and deletes the token there. Without this, the host's next profile sync wrote the dead token back and every later push to that person failed on it again.

## A/B tests on broadcasts (v0.2.0)

- A draft broadcast can test 2–4 versions (`broadcast_variants`). Version A is the broadcast's own content and its row holds only a weight. B–D hold the subject, preheader and body they change, and blanks fall back to A's. Layout, brand, sender and audience are shared.
- `BroadcastSender::send()` assigns versions with `Services\BroadcastVariants::assign()`: exact shares by largest remainder, people ordered by `crc32(person id | broadcast id)`. The version is stored on `broadcast_recipients.variant`, so a retry resends the same one. Liquid sees `{{ broadcast.variant }}`.
- The composer has an A/B test panel (weights, version picker, leader by open or click rate, `broadcasts.ab_metric`). The delivery report shows sent, delivered, opened and clicked per version from the message tracking columns, plus a Version column. MCP `get_broadcast` returns `ab_test`.
- Holding part of the audience back and sending the winner to the rest: see the next section. MCP draft tools: see the section after it.
- Needs `php artisan migrate`. 6 feature tests (`BroadcastAbTestTest`).

## A/B test groups and the winner send (v0.2.0)

- An A/B broadcast can test on part of its audience first (`broadcasts.ab_test_percent`, 1–99). `BroadcastSender::send()` calls `BroadcastVariants::split()`: only the test group is passed to `assign()`, and everyone else gets a `held` recipient row with no version. The group has at least one person per version and is drawn in its own hash order (`crc32(id|test-group:broadcast)`).
- Completion: the broadcast completes when the test group finishes; held rows don't count as pending. The report shows them as "Waiting for the winner" (outcome bar, stat, filter chip, broadcast list), and `counts.held` in MCP `get_broadcast`.
- The report's A/B panel has "Send version X to the remaining N" (leader preselected, any version allowed, confirm first). `POST /broadcasts/{id}/send-winner` → `BroadcastSender::sendWinner()` sets the version on the held rows, marks them `winner_send`, queues and dispatches them, and records `ab_winner` and `ab_winner_sent_at`. It runs once.
- A/B results leave out `winner_send` rows, so they stay the test group's numbers.
- Optional automatic winner: `ab_winner_after_hours` (1–168). `engage:tick` calls `BroadcastSender::sendDueWinners()`, which sends the leader once the wait is over and the test group is done. With no leader it sends nothing and stamps `ab_winner_auto_skipped_at`, and the report hands the choice back to a person.
- Needs `php artisan migrate`. 6 more feature tests in `BroadcastAbTestTest` (12 in all).

## A/B tests through the MCP draft tools (v0.2.0)

- `create_broadcast_draft` and `update_broadcast_draft` take `ab_test`: `versions` (2–4, A first and weight only), `leader_by`, `test_group_percent`, `send_winner_after_hours`. Shared in `Mcp/Tools/Drafts/Concerns/DraftsAbTests`, stored with `BroadcastVariants::sync()` like the composer.
- On update, keys left out keep their values; `ab_test: null` turns the test off. Each version's Liquid is checked through `checkedContent()` before anything saves, and content plus test are written in one transaction, so a bad version changes nothing.
- Both return `ab_test` with each version's share, subject and changed fields, plus `tested_now` / `held_for_winner` from `BroadcastVariants::testGroupSize()` (now also used by `split()`).
- `send_broadcast`'s preview shows the split and how the winner is picked. Its fingerprint now covers the version rows and test settings, since editing a version doesn't touch `broadcasts.updated_at`.
- Live tool `send_broadcast_winner` (broadcast_id, optional version): preview of who's waiting, each version's test results and the chosen version's content, then `BroadcastSender::sendWinner()` on the confirmed call. Defaults to the leader and refuses when there is none unless a version is named. The fingerprint includes the chosen version, so a leader change after the preview voids a "send the leader" confirmation.
- 7 feature tests (`McpBroadcastAbTestTest`).

## Broadcast A/B: goals, confidence, unsubscribes, test sends (v0.2.0)

- **Goals.** `broadcasts.goal_event_id` + `goal_window_days` (1/3/7/14/30). Conversions = sent recipients with an occurrence of the event between `started_at` and `started_at + window` (one window per broadcast, so it is fair across versions and the SQL stays portable). Shown per version, or as one line on an untested broadcast's report. `ab_metric` gains `converted`, the default once a goal is set.
- **Confidence.** `BroadcastVariants::results()` adds `verdict` (`too_early` under 30 sends per version or no results, `not_clear` under 95%, `clear`) and `confidence`, from a two-proportion z-test of leader vs runner-up. The composer estimates the smallest detectable gap (95%/80%) from the workspace's 90-day rate for the channel (`baselines()`, typical rates under 200 sends).
- **Open-rate note.** Picking open rate for email shows that Apple Mail inflates opens.
- **Unsubscribes.** `messages.unsubscribed_at`, set by the unsubscribe page (cleared on undo) and by provider `unsubscribed` webhooks. Counted per version.
- **Test sends.** `POST broadcasts/{broadcast}/test` emails one version to a typed address, `[Test]` subject, sample profile. Email only.
- **Message filter.** `/messages?broadcast=<id>&variant=B`; each version card links to it.
- **Push titles.** The composer shows "Notification title" for push (the push channel already sent `subject` as the heading but nothing let anyone set it), and the preview shows it.
- **MCP.** `update_broadcast_draft` takes `goal_event` and `goal_window_days`, and `ab_test.leader_by` accepts `converted`; `send_test` takes `variant`; `get_broadcast` returns `goal` and the verdict.
- Needs `php artisan migrate` (`2026_12_19_000024`). 8 feature tests (`BroadcastAbInsightsTest`).

## A link back to the host app (v0.2.0)

- New `back_link` setting (`url`, `label`; env `TRIGGER_ENGAGE_BACK_URL`, `TRIGGER_ENGAGE_BACK_LABEL`). With a url, the sidebar shows "Back to {label}" above the navigation, as a full page load out of the dashboard. Shared to every page as `backLink`. Off when no url is set. 1 feature test (`BackLinkTest`).

## Broadcasts finish on a sync queue (v0.2.0)

Fixed 2026-12-22. On a sync queue every `SendBroadcastRecipient` ran inside the dashboard request
that pressed Send, and the web server killed that request after about 100 emails. The rest stayed
`queued`, the one in progress stayed `sending`, and the broadcast stayed `sending` for good: retry
refuses a broadcast that hasn't completed, and nothing in `engage:tick` looked at broadcasts. On
Mytherapist.ng three broadcasts stopped this way (96 of 117, 133 of 456, 109 of 114) and had to be
finished by hand on the server.

- **Hand-off.** On a sync (or deferred) queue, a send, retry or winner send to more than
  `broadcasts.sync_inline_max` (20) people now only records its recipients and returns. Smaller
  ones still go out at once, and stop after `sync_inline_seconds` (20) if the provider is slow.
- **`BroadcastSender::resumeStalled()`, called from `engage:tick`.** On a sync queue it sends what
  is still queued, `per_tick` (100) at a time and never past `tick_seconds` (40), so a run ends
  before the next one starts: a 456-person broadcast takes about five minutes. On a worker queue it
  only re-dispatches a broadcast whose recipients haven't moved for `stalled_after_minutes` (10),
  touching the rows so a backed-up queue gets one re-dispatch per idle window, not one per tick.
- **Cut-off sends.** A recipient left `sending` past that window is marked sent if its message
  reached the provider, otherwise failed with "Cut off mid-send…". It is never re-sent on its own,
  because the provider may have taken it before the process died. Then the broadcast completes and
  its failures can be retried.
- **Give-up window.** A broadcast stalled for over `give_up_after_hours` (24) is not resumed: its
  queued recipients fail with a reason, so month-old news isn't sent unless a person retries it.
- **Claim.** `SendBroadcastRecipient` now claims a queued row with a conditional update before
  sending, so a re-dispatched duplicate or an overlapping tick can't send the same person twice. A
  row already `sending` is left to the job that claimed it (only its own retry carries on).
- Tests: `BroadcastResumeTest` (8). Suite 319 green.

## Broadcast tick works on a host with immutable dates (v0.2.0)

Fixed 2026-12-22. `BroadcastSender::settleInterruptedSends()` took an `Illuminate\Support\Carbon`,
but a host that calls `Date::use(CarbonImmutable::class)` (Mytherapist.ng does) hands `now()` back
as a `CarbonImmutable`. Every `engage:tick` threw a TypeError at the start of `resumeStalled()`,
and the tick swallows it so its other work carries on. So nothing in the broadcast step ran: a
114-person broadcast sent on a sync queue sat at 0 sent, and a broadcast stalled since November
was never given up on. Same trap as `RunEngine::wakeAt()` in August.

- The parameter is now `CarbonInterface`. It was the only parameter or return type in `app/` tied
  to the mutable class.
- 1 test in `BroadcastResumeTest` runs the tick under immutable dates: it sends the queued, fails the
  cut-off one and gives up on the stale one. The whole suite also passes with immutable dates
  switched on in `TestCase`, though that switch is not committed. Suite 320 green.

## A stalled broadcast's clock is read before cut-off sends are settled (v0.2.0)

Fixed 2026-12-22. `resumeStalled()` settled cut-off sends first and only then read each
broadcast's stall clock (the latest recipient `updated_at`). Settling writes to the cut-off row,
so a broadcast stalled for weeks looked as if it had just moved. It was resumed instead of given
up on. On Mytherapist.ng, a licensure notice stalled since 23 November reached its last 20
therapists on 22 December, three weeks after the date it announced.

- The broadcasts and their `last_moved_at` are now read before `settleInterruptedSends()` runs.
  Settling, resuming and giving up are otherwise unchanged.
- 1 test in `BroadcastResumeTest` recreates that broadcast. Before the fix its queued recipients
  were sent, and now they fail as stalled. Suite 321 green, and also green with immutable dates
  switched on in `TestCase` (not committed).
- Not changed: on a worker queue, each re-dispatch touches the queued rows, which also restarts
  the stall clock. So a broadcast whose jobs keep getting lost is re-dispatched every
  `stalled_after_minutes` and is never given up on. Sync-queue hosts (Mytherapist.ng) aren't
  affected.

## Push opens: the app reports taps, and a report compares them (v0.2.0)

Built 2026-12-22 for Mytherapist.ng, who A/B test pushes and could not see which version people
opened. Expo has no engagement webhook, so every push showed zero opens and push A/B tests had
nothing to lead on.

- **Recording.** `PushOpens::record()` stamps a push's first tap on `opened_at` and `clicked_at`
  (a push's tap is both its open and its click). With a person id it only counts that person's
  own push, so a guessed message id records nothing; a late report keeps its time, clamped
  between the send and now. Apps call `POST /client/push-opens` with the
  `trigger_engage_message_id` every push already carries; an embedded host can call the
  service from its own signed-in endpoint. A OneSignal `clicked` webhook on a push now sets the
  open too.
- **Report.** Analytics → Push opens (`/analytics/push-opens`, 7/14/30/90 days): pushes sent,
  opened, open rate (delta in points) and the median time to open against the window before;
  sent vs opened per day; how soon opens come; every push A/B test compared on open rate with
  the existing z-test verdict (a broadcast over its whole send or test group, a journey A/B step
  over the window); and every push source, a broadcast or a journey step, with its own numbers.
  A banner says when tracking began inside the window, and an empty state explains where opens
  come from. Analytics gets Overview / Push opens tabs.
- **A/B.** Push broadcasts lead on open rate by default (SMS stays on clicks). The push A/B card
  explains what an open is and drops the duplicate click figure. Push A/B sample-size hints use
  only pushes sent since the first recorded open, and a typical push open rate of 5%.
- **MCP.** `get_push_opens` returns the same report.
- 11 tests in `PushOpensTest`; suite 332 green, and the new and A/B tests green on MySQL.

## Email opens, clicks and delivery are recorded (v0.2.0)

Email open and click rates were always zero, so A/B tests on opens or clicks never reached a verdict.
- Every email sent gets a 1x1 open image and links pointed at a signed redirect
  (`EmailTracking`, `EmailTrackingController`). A click also records an open. Unsubscribe,
  preference, `mailto:`, anchor and unrendered-placeholder links are left alone. The stored
  body stays untracked, so the dashboard never counts as an open. Both on by default;
  `TRIGGER_ENGAGE_TRACK_OPENS` / `TRIGGER_ENGAGE_TRACK_CLICKS` turn them off.
- `POST /api/v1/webhooks/zeptomail/{channel}` takes ZeptoMail's delivered, open, click, bounce
  and spam-complaint events (`ZeptoMailEvents`), verified by `producer-signature` or an
  `Authorization` key: the channel's webhook key, else `TRIGGER_ENGAGE_EMAIL_WEBHOOK_KEY`.
  Matched by request id, a `te-<id>` client reference, then recipient + subject of the latest
  send; the first match stores the request id. Unmatched events (the host app's own mail) are
  noted, not retried. Hard bounces suppress with reason `bounce`, complaints with `complaint`;
  soft bounces change nothing.
- Channels page: every non-log email channel shows its ZeptoMail webhook URL and which key to
  use; SMTP channels gain a webhook key field.
- Tests: `EmailTrackingTest` (10).

## Delivery webhooks answer before they process (v0.2.0)

ZeptoMail's test event kept failing with "internal server error": production runs jobs on the
sync queue, so the event was matched and saved inside the request and ZeptoMail hung up first
(nginx 499). `DeliveryWebhookController::accept()` now saves the event row and replies 202, and
`ProcessDeliveryWebhook` runs after the response (`dispatchAfterResponse`). Applies to Termii,
OneSignal and ZeptoMail.

## Pushes reach browsers, and a browser click counts as an open (v0.2.0)

Built 2026-12-22 for Mytherapist.ng, whose user web app and therapist dashboard already take
browser push, but journeys and broadcasts could only reach the phone apps.

- **Delivery.** A new `webpush` push driver sends to the `web_push_subscriptions` on a profile
  with `minishlink/web-push`, signed with the channel's VAPID keys (TTL and urgency per channel).
  An Expo channel that holds VAPID keys reaches the person's phones and browsers in the same
  send, as one message, so existing journeys, broadcasts and A/B tests reach web-only people with
  no edits and a person on both is counted once. The browser payload is
  `{title, body, url, data}` with `data.trigger_engage_message_id`. Only endpoints on known push
  services are contacted (`TRIGGER_ENGAGE_WEB_PUSH_HOSTS` overrides), with no redirects.
  A 404/410 drops the subscription from the profile and fires `WebPushSubscriptionForgotten` for
  the host. A browser that fails while the phone is reached leaves a "Partially delivered" note.
- **Links.** `WebPushLinks` maps a template's link to a browser page. The default passes
  `https://` links and `/paths` and drops app deep links; a host binds its own mapping.
- **Channels page.** Web Push (browsers only) driver; an optional "Reach their browsers too"
  section on Expo channels. The VAPID pair is checked on save and by Test connection (offline:
  sign with the private key, verify with the public one). The private key is a secret: never
  sent back to the page, kept when left blank, and clearing the public key turns browsers off.
- **Audience and diagnosis.** Broadcast audience estimates, the broadcast skip check and
  `diagnose_delivery` count browsers for channels that reach them; `list_channels` says which
  push channels reach browsers. MCP output redacts `web_push_subscriptions` and VAPID private keys.
- **Push opens.** `messages.opened_via` records `app` or `browser`; `POST /client/push-opens` and
  `PushOpens::record()` take `via`. The Push opens report adds "Phone or browser".
- Tests: `WebPushTest` (12).

## A broadcast to a large audience starts instead of failing (v0.2.0)

Fixed 2026-12-23. Sending a broadcast to 26,582 people failed with a 500 and the broadcast stayed
a draft.

- **Cause.** `BroadcastSender::send()` wrote every recipient row in one `insert ignore`, six
  bound values a person. MySQL refuses a prepared statement with more than 65,535 placeholders
  (error 1390), so any audience over 10,922 people could not be sent. The insert sits in the
  send's transaction, so nothing was written and nobody was emailed.
- **Fix.** The rows go in batches of `BroadcastSender::WRITE_CHUNK` (1,000), still inside the
  one transaction. Segment membership writes already did this (`SegmentManager::WRITE_CHUNK`).
- **Not affected.** Retrying failures and sending an A/B winner pass recipient ids through
  `whereKey()`, which writes integer keys into the SQL rather than binding them.
- Tests: `BroadcastLargeAudienceTest` (2), 11,000 people with and without a test group. SQLite's
  limit is lower than MySQL's (32,766), so both fail there without the fix.

## Email waits when its links would only open on the server (v0.2.0)

Fixed 2026-12-23. A broadcast went out with every button, the open image and the unsubscribe
link pointing at `http://localhost/api.example.com/...`.

- **Cause.** Links in an email come from Laravel's URL generator. A web request links from the
  address it came in on. A worker or the scheduler has no request, so Laravel builds one from
  `APP_URL`, and a value with no scheme (`api.example.com`) is read as a path on localhost. Test
  sends and small sends from the dashboard looked right while everything `engage:tick` sent was
  wrong.
- **Fix.** `EmailLinks` answers one question: would links built here open for the reader. While
  they would not:
  - a send, a retry of failures and an A/B winner are refused before anyone is queued, in the
    dashboard and in the live MCP tools, so a draft stays a draft;
  - `SendBroadcastRecipient` leaves an email recipient `queued`, and `resumeStalled()` skips
    email broadcasts;
  - an automation email step waits (`retrying`, run `waiting`). It looks again after a minute,
    then every five, and spends none of its retry attempts. Past
    `stalled_runs.give_up_after_hours` it fails with the reason;
  - `EmailChannel::send()` fails the message rather than hand it to the provider, for a caller
    that skips the checks above;
  - the dashboard says why on every page, and the log gets one error a minute.

  SMS and push keep going. Held email sends by itself once the address is right.
- **A developer's machine.** `local` and `testing` may link to localhost.
  `TRIGGER_ENGAGE_ALLOW_LOCAL_LINKS` decides it for any other environment.
- **Requests that arrive on localhost.** With the calling app on the same machine and a sync
  queue, an event posted to `http://localhost/api/v1/events` built localhost links into the
  email it set off. That email now waits for the next scheduler run and goes out with the
  `APP_URL` address. The same holds for a send from a dashboard opened on localhost.
- **Dashboard.** A refused send shows its reason on the broadcasts list and in the composer;
  neither page had anywhere to show one. A held step on the run page reads "on hold · not tried
  yet" in amber. The broadcast report's pending figure reads "On hold".
- Tests: `EmailLinkGuardTest` (14) and one in `McpLiveActionsTest`.

## Delivery, open and click reports find their message through an index (v0.2.0)

Fixed 2026-12-25. While a large broadcast was sending, the provider's reports about it could take
the host down.

- **Cause.** Each report looks its message up by `provider_message_id`, and the first report about
  an email by `lower(to_address)`. Neither was indexed, so every lookup read the whole `messages`
  table. Reports from a large send arrive together, and each held a PHP worker until it finished.
- **Fix.** Two indexes, `messages_provider_message_id_index` and `messages_to_address_lower_index`.
  Measured on MySQL 9.5 with 300,000 messages: about 300 ms a lookup before, 1 to 6 ms after.
- **Added by hand already?** The migration skips an index that exists under the same name.
- **MariaDB, and MySQL before 8.0.13,** can't index an expression. They get the first index only,
  so the first report about each email still reads the table there.
- Building the address index blocks writes to `messages` while it runs (about a second for both
  indexes at 300,000 rows on a laptop). Run it when no broadcast is sending.
- Tests: `MessageLookupIndexTest` (2).

## Lookups on tables that only grow use an index (v0.2.0)

Added 2026-12-25. Events, messages, runs and steps are never deleted, and several lookups read all
of one table to find a few rows, so they got slower every week.

- **Starting a run** that waits for an event or has a goal finds the newest event in the workspace.
- **`engage:tick`** looks for unfinished sends and finished runs' goals every minute.
- **The dashboard and Analytics** count the last few days.

Six indexes cover them. `Analytics` also names the index for its event counts on MySQL and MariaDB:
MySQL costs that query wrongly and reads every event otherwise. So run the migration in the same
deploy, or Analytics fails with "Key doesn't exist".

- **Measured** on MySQL 9.5 with 200,000 events, 16,000 messages, 12,000 runs and 40,000 steps:
  Analytics for 30 days goes from 1,032 ms to 112, finding the newest event from 24 ms to 0.1, and
  the tick's search for unfinished sends from 16 ms to 0.2.
- **Rolling back on MySQL.** Creating the `automation_runs` index makes MySQL drop the one it had
  made for the `workspace_id` foreign key, so `down()` puts that one back first.
- Tests: `GrowingTableIndexTest` (4).

## Broadcasts can be paused and unpaused (v0.2.0)

Added 2026-12-28. Once a broadcast started there was no way to stop it.

- **Pause** is on the delivery report and the broadcast list. It asks nothing first, because every
  minute more people get the message. Everyone not reached yet stays `queued`.
- **Unpause** confirms, then carries on with the people still queued. Nobody gets it twice. The
  message and the audience are the ones from when it was first sent.
- **Paused in the database before this?** A broadcast whose status was set to `paused` by hand has no
  `paused_at`. Unpause works on it, and adds no paused time to an A/B winner's wait.
- **What pausing can't do.** Messages already sent stay sent, and one on its way to the provider
  when you press Pause still goes.
- **A/B tests.** An automatic winner can be paused while it waits. The paused time is added to the
  wait, and the winner can't be sent by hand until the broadcast is unpaused.
- **`engage:tick`** gives up on a send that hasn't moved for 24 hours. That clock restarts when a
  broadcast is unpaused, so a pause of a day or more doesn't lose the people still waiting.
- **Goals** still count from when the broadcast first started, so people sent to after a long pause
  have less of the window left.
- **MCP.** `pause_broadcast` and `unpause_broadcast` are live tools (preview, then confirm).
  `get_broadcast` returns `paused_at`, and `diagnose_delivery` says when a person is waiting because
  the broadcast is paused.
- **Migration.** `paused_at`, `unpaused_at` and `paused_seconds` on `broadcasts`. Pausing needs it;
  sends already going out finish without it.
- Tests: `BroadcastPauseTest` (18) and one in `McpLiveActionsTest`.

## Broadcast reports say what a send did, and sends look after themselves (v0.2.0)

Added 2026-12-30.

- **The report** now has opens (real ones apart from the ones a mail app makes by itself), clicks per
  link, what people did after clicking, money per event, results by group, time to open, and what the
  send cost: unsubscribes, spam reports, bounces, support chats and replies. Any result can be saved as
  a segment. The broadcast list and **Compare broadcasts** show the same numbers side by side.
- **Before sending**, every broadcast needs a goal or a "No goal". The composer forecasts opens and
  clicks and says when an A/B test is too small. It can leave some people out to compare with, skip
  people who may be tired of messages, and send at each person's usual hour.
- **While sending**, a broadcast pauses itself on bounces, spam reports or no clicks at all, or when the
  people left out do better. The rest of an A/B test can go out in batches that favour the version
  doing better. An automatic winner is only sent when it has clearly won.
- **Two days after**, a debrief is written on the report and `BroadcastDebriefed` fires.
- **Fixed:** ZeptoMail receipts were read as local time when they are UTC, so a delivery could land on
  the wrong email. Goals now count from each person's own send. The same failure with a different
  request id is one row, not hundreds.
- **After upgrading:** migrate, then `php artisan engage:replay-receipts --dry-run` and again without
  the flag to put past receipts on the right messages.
- Tests: `BroadcastInsightsTest`, `BroadcastControlTest`, `BroadcastSafeguardsTest`. Guide: `docs/guides/broadcast-reports.md`.

## Dead email addresses come off the list by themselves (v0.2.0)

Added 2026-12-30.

- **An address comes off email** when an email to it bounces for good (`bounce`) or the provider refuses
  it because it isn't a real address (`invalid`). Before this a refused address stayed on and failed again
  on every send. Soft bounces, spam or policy blocks and provider outages take nobody off.
- A hard bounce counts even when the host app sent that email, and everyone with the address comes off.
- **A new address brings email back.** An unsubscribe or a spam complaint is never lifted or overwritten.
- **Subscriptions** shows how many are off for this and links to them. It warns when 1,000 or more emails
  went out in 90 days and no bounce was reported.
- `engage:replay-receipts` also takes off the addresses that were dead before this. `--dry-run` says how
  many, and whether any hard bounce has ever been reported.
- New columns, in the same migration as broadcast reports: `suppressions.address`, `people.email_ok_at`.
- Tests: `DeadAddressTest`. Guide: `docs/guides/subscriptions.md`.

## Broadcasts can be scheduled (v0.2.0)

Added 2026-12-31.

- **Send later** in the composer sets a date and time on the workspace's clock, for email, SMS and push.
  `engage:tick` starts it, so it goes out within a minute of its time. It goes to whoever is in the
  segment then, not when it was scheduled.
- **Until it goes out** its page and the broadcast list say when, and anyone can change the time, send it
  at once or cancel. Its content is locked; cancelling makes it a draft again.
- **If it can't go out**, nobody gets it. It becomes a draft again, its page says why, and
  `BroadcastNeedsAttention` fires with the reason `not_sent`. The reasons are an empty segment, a deadline
  that has passed, emails on hold, and being found more than an hour late
  (`TRIGGER_ENGAGE_BROADCAST_SCHEDULE_GRACE_MINUTES`).
- The forecast's deadline warning counts from the scheduled time.
- **MCP.** `schedule_broadcast` and `cancel_broadcast_schedule` are live tools (preview, then confirm).
  `get_broadcast` returns `scheduled_for` and `missed_schedule`. The drafting tools can't change a
  scheduled broadcast, its segment's rules or its template.
- **Migration.** `scheduled_at` and `schedule_error` on `broadcasts`. "Send later" stays hidden until it
  has run; everything else works without it.
- Tests: `BroadcastScheduleTest` (20) and two in `McpLiveActionsTest`.
