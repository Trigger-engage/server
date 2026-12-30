import { Deferred, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Layout, { EmptyState, PageHeader, StatusBadge, buttonClass, inputClass, panelClass, secondaryButtonClass } from '../../components/Layout';
import BroadcastReport, { Debrief, ReportLoading } from '../../components/BroadcastReport';
import { brakeText, pausedText, unpauseConfirmText } from '../../lib/broadcastCopy';
import { engagePath } from '../../lib/engagePath';

// Machine reasons written by SendBroadcastRecipient, translated for the
// marketer reading this page. Anything not in this map is an unexpected
// failure and gets shown with its raw error text.
const KNOWN_REASONS = {
    'Person has no delivery destination.': {
        email: 'No email address on this profile',
        sms: 'No phone number on this profile',
        push: 'No push destination on this profile',
    },
    'Person is suppressed for this channel.': 'Unsubscribed or suppressed',
    'Person unsubscribed from this topic.': 'Opted out of this topic',
    'Skipped because they may be tired of our messages.': 'Skipped because they may be tired of our messages',
};

function reasonLabel(error, channel) {
    const known = KNOWN_REASONS[error];
    if (!known) return null;
    return typeof known === 'string' ? known : (known[channel] ?? Object.values(known)[0]);
}

function removedText({ removed, total }) {
    if (removed === total) return total === 1 ? 'This address doesn’t exist, so we’ve stopped emailing it.' : 'These addresses don’t exist, so we’ve stopped emailing them.';
    return `We’ve stopped emailing ${removed.toLocaleString()} of them.`;
}

export default function Show({ workspace, broadcast, counts, abTest = null, goal = null, reasons, recipients, filters, insights }) {
    const { errors, emailHold } = usePage().props;
    // Email is held while its links would not open for the reader; the note at the top of the page says why.
    const onHold = Boolean(emailHold) && broadcast.channel === 'email';
    const paused = broadcast.status === 'paused';
    const braked = paused && broadcast.brake_reason && !broadcast.brakes_off ? brakeText(broadcast.brake_reason, goal) : null;
    const [changing, setChanging] = useState(false);
    const segments = [
        { key: 'sent', value: counts.sent, bar: 'bg-emerald-400/80' },
        { key: 'skipped', value: counts.skipped, bar: 'bg-amber-400/70' },
        { key: 'failed', value: counts.failed, bar: 'bg-rose-400/80' },
        { key: 'pending', value: counts.pending, bar: 'bg-slate-500/60' },
        { key: 'held', value: counts.held ?? 0, bar: 'bg-sky-400/40' },
        { key: 'holdout', value: counts.holdout ?? 0, bar: 'bg-violet-400/50' },
    ].filter((segment) => segment.value > 0);

    const retry = () => {
        const plural = counts.failed === 1 ? 'recipient' : 'recipients';
        if (!window.confirm(`Retry ${counts.failed} failed ${plural}? Skipped people are expected outcomes and won't be retried.`)) return;
        router.post(engagePath(`broadcasts/${broadcast.id}/retry-failed`), {}, { preserveScroll: true });
    };

    // Pausing asks nothing first: whoever presses it wants it stopped now, and
    // it can be undone. Unpausing sends to people, so it asks.
    const change = (action) => router.post(engagePath(`broadcasts/${broadcast.id}/${action}`), {}, {
        preserveScroll: true,
        onStart: () => setChanging(true),
        onFinish: () => setChanging(false),
    });
    const pause = () => change('pause');
    const unpause = () => {
        if (window.confirm(unpauseConfirmText({ name: broadcast.name, queued: counts.queued, held: counts.held }))) change('unpause');
    };

    const filterChip = (value, label, count) => {
        const active = (filters.status ?? '') === value;
        return <Link key={label} href={engagePath(`broadcasts/${broadcast.id}`) + (value ? `?status=${value}` : '')} preserveScroll
            className={`rounded-full px-3 py-1 text-xs ${active ? 'bg-emerald-400 text-slate-950' : 'bg-white/5 text-slate-400 hover:bg-white/10'}`}>
            {label}{typeof count === 'number' ? ` · ${count}` : ''}
        </Link>;
    };

    return <Layout title={`Broadcast · ${broadcast.name}`} workspace={workspace}>
        <Link href={engagePath('broadcasts')} className="text-xs text-slate-400 hover:text-slate-200">← Back to broadcasts</Link>
        <div className="mt-2 flex flex-wrap items-center gap-3">
            <PageHeader eyebrow="Delivery report" title={broadcast.name} description={`${broadcast.segment?.name ?? 'Segment'} · ${broadcast.channel} · ${broadcast.template?.name ?? 'template'} · via ${broadcast.delivery_channel?.name ?? 'channel'}`} />
        </div>
        <div className="mt-1 flex flex-wrap items-center gap-3 text-xs text-slate-400">
            <StatusBadge status={broadcast.status} />
            {broadcast.started_at && <span>Started {new Date(broadcast.started_at).toLocaleString()}</span>}
            {paused && broadcast.paused_at && <span>Paused {new Date(broadcast.paused_at).toLocaleString()}</span>}
            {broadcast.completed_at && !paused && <span>Finished {new Date(broadcast.completed_at).toLocaleString()}</span>}
            <Link href={engagePath(`broadcasts/${broadcast.id}/edit`)} className="font-medium text-emerald-300 hover:text-emerald-200">View message content →</Link>
            <Link href={engagePath(`messages?broadcast=${broadcast.id}`)} className="font-medium text-emerald-300 hover:text-emerald-200">Delivery per message →</Link>
        </div>

        <section className={`${panelClass} mt-6`}>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="font-semibold">Outcome</h2>
                {counts.failed > 0 && broadcast.status === 'completed'
                    && <button onClick={retry} className={secondaryButtonClass}>Retry {counts.failed} failed</button>}
                {broadcast.status === 'sending'
                    && <button type="button" onClick={pause} disabled={changing} className={secondaryButtonClass}>Pause</button>}
            </div>
            {paused && <div className="mt-4 flex flex-col gap-3 rounded-lg border border-amber-400/30 bg-amber-400/5 p-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p className="text-sm font-medium text-amber-100">{braked ? braked[0] : 'This broadcast is paused'}</p>
                    {braked && <p className="mt-1 text-sm leading-6 text-slate-200">{braked[1]}</p>}
                    <p className="mt-1 text-xs leading-5 text-slate-300">{pausedText({ queued: counts.queued, held: counts.held })}{braked && ' After that, we won’t pause it again, even if the problem is still there.'}</p>
                </div>
                <button type="button" onClick={unpause} disabled={changing} className={`${buttonClass} shrink-0`}>Unpause</button>
            </div>}
            {errors?.broadcast && <p role="alert" className="mt-3 text-xs text-rose-300">{errors.broadcast}</p>}
            {counts.total === 0
                ? <div className="mt-4"><EmptyState title="No recipients" description="This broadcast has no recipient records." /></div>
                : <>
                    <div className="mt-5 flex h-3 w-full overflow-hidden rounded-full bg-white/5" role="img"
                        aria-label={`${counts.sent} sent, ${counts.skipped} skipped, ${counts.failed} failed${counts.pending ? `, ${counts.pending} pending` : ''}${counts.held ? `, ${counts.held} waiting for the winner` : ''}${counts.holdout ? `, ${counts.holdout} left out to compare` : ''} of ${counts.total}`}>
                        {segments.map((segment) => <div key={segment.key} className={segment.bar} style={{ width: `${(segment.value / counts.total) * 100}%` }} />)}
                    </div>
                    <div className="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
                        <Stat label="Sent" value={counts.sent} tone="text-emerald-300" />
                        <Stat label="Skipped" value={counts.skipped} tone="text-amber-200" hint="Expected — no address or unsubscribed" />
                        <Stat label="Failed" value={counts.failed} tone="text-rose-300" hint={counts.failed > 0 ? 'Something broke — see reasons below' : undefined} />
                        {counts.pending > 0
                            ? <Stat label={paused ? 'Not sent yet' : onHold ? 'On hold' : 'Still sending'} value={counts.pending} tone={paused || onHold ? 'text-amber-200' : 'text-slate-300'} hint={paused ? 'Paused' : onHold ? 'Waiting for links that work' : undefined} />
                            : counts.held > 0
                                ? <Stat label="Waiting for the winner" value={counts.held} tone="text-sky-200" hint={`Of ${counts.total} in the audience`} />
                                : <Stat label="Total" value={counts.total} tone="text-slate-200" />}
                    </div>
                    {counts.holdout > 0 && <p className="mt-4 text-xs text-slate-400">We left out {counts.holdout.toLocaleString()} {counts.holdout === 1 ? 'person' : 'people'} on purpose, chosen at random, to compare with the people who got it.</p>}
                    {goal && <p className="mt-5 border-t border-white/[0.07] pt-4 text-sm text-slate-300">
                        <span className="font-semibold text-emerald-300">{goal.converted}</span> of {goal.sent} {goal.sent === 1 ? 'person' : 'people'}{goal.conversion_rate !== null && ` (${goal.conversion_rate}%)`} {goal.words.did} within {goal.window_days} {goal.window_days === 1 ? 'day' : 'days'}.
                        <span className="ml-1 text-xs text-slate-500">{goalClosing(goal)}</span>
                    </p>}
                </>}
        </section>

        <Debrief debrief={broadcast.debrief} writtenAt={broadcast.debriefed_at} />

        {insights !== null && <Deferred data="insights" fallback={<ReportLoading />}>
            <BroadcastReport broadcast={broadcast} insights={insights} goal={goal} />
        </Deferred>}

        {abTest && <AbResults abTest={abTest} broadcast={broadcast} error={errors?.variant} onPause={pause} pausing={changing} />}

        {reasons.length > 0 && <section className={`${panelClass} mt-6`}>
            <h2 className="font-semibold">Why people were skipped or failed</h2>
            <div className="mt-4 divide-y divide-white/[0.07]">
                {reasons.map((reason, index) => {
                    const label = reasonLabel(reason.error, broadcast.channel);
                    return <div key={index} className="flex flex-col gap-2 py-4 sm:flex-row sm:items-start sm:justify-between">
                        <div className="flex items-start gap-3">
                            <StatusBadge status={reason.status} />
                            <div>
                                <p className="max-w-xl break-words text-sm text-slate-200">{label ?? reason.plain ?? 'Something went wrong during delivery'}</p>
                                {broadcast.channel === 'email' && reason.removed > 0 && <p className="mt-1 text-xs text-slate-400">{removedText(reason)}</p>}
                                {!label && reason.error && reason.error !== reason.plain && <details className="mt-1 max-w-xl text-xs text-slate-400"><summary className="cursor-pointer hover:text-slate-200">Full error</summary><p className="mt-1 break-words font-mono">{reason.error}</p></details>}
                            </div>
                        </div>
                        <span className="text-xs text-slate-400">{reason.total} {reason.total === 1 ? 'person' : 'people'}</span>
                    </div>;
                })}
            </div>
        </section>}

        <section className={`${panelClass} mt-6`}>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="font-semibold">Recipients</h2>
                <div className="flex flex-wrap gap-2">
                    {filterChip('', 'All', counts.total)}
                    {filterChip('sent', 'Sent', counts.sent)}
                    {filterChip('skipped', 'Skipped', counts.skipped)}
                    {filterChip('failed', 'Failed', counts.failed)}
                    {counts.held > 0 && filterChip('held', 'Waiting for the winner', counts.held)}
                    {counts.holdout > 0 && filterChip('holdout', 'Left out to compare', counts.holdout)}
                </div>
            </div>
            {recipients.data.length === 0
                ? <div className="mt-4"><EmptyState title="No recipients match" description="Try a different status filter." /></div>
                : <div className="mt-4 overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead>
                            <tr className="text-xs uppercase tracking-wider text-slate-400">
                                <th className="pb-3 pr-4 font-medium">Person</th>
                                {abTest && <th className="pb-3 pr-4 font-medium">Version</th>}
                                <th className="pb-3 pr-4 font-medium">Status</th>
                                <th className="pb-3 pr-4 font-medium">Reason</th>
                                <th className="pb-3 font-medium">Sent</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-white/[0.07]">
                            {recipients.data.map((recipient) => {
                                const label = recipient.error ? reasonLabel(recipient.error, broadcast.channel) : null;
                                return <tr key={recipient.id}>
                                    <td className="py-3 pr-4">
                                        {recipient.person
                                            ? <Link href={engagePath(`people/${recipient.person.id}`)} className="text-slate-200 hover:text-emerald-300">
                                                <span className="font-medium">{recipient.person.external_id}</span>
                                                <span className="ml-2 text-xs text-slate-400">{recipient.person.email ?? recipient.person.phone ?? ''}</span>
                                            </Link>
                                            : <span className="text-slate-400">Deleted person</span>}
                                    </td>
                                    {abTest && <td className="py-3 pr-4 text-xs text-slate-300">{recipient.variant ?? '—'}</td>}
                                    <td className="py-3 pr-4"><StatusBadge status={recipient.status} /></td>
                                    <td className="max-w-md py-3 pr-4 text-xs text-slate-400">
                                        {recipient.error
                                            ? (label ?? <span className="break-words font-mono">{recipient.error}</span>)
                                            : '—'}
                                    </td>
                                    <td className="py-3 text-xs text-slate-400">
                                        {recipient.sent_at ? new Date(recipient.sent_at).toLocaleString() : '—'}
                                        {recipient.message_id && <Link href={engagePath(`messages/${recipient.message_id}`)} className="ml-2 font-medium text-emerald-300 hover:text-emerald-200">View message</Link>}
                                    </td>
                                </tr>;
                            })}
                        </tbody>
                    </table>
                </div>}
            {recipients.links.length > 3 && <div className="mt-5 flex flex-wrap gap-2 border-t border-white/[0.07] pt-5">
                {recipients.links.map((link, index) => link.url
                    ? <Link key={index} href={link.url} preserveScroll className={`rounded-lg px-3 py-1.5 text-xs ${link.active ? 'bg-emerald-400 text-slate-950' : 'bg-white/5 text-slate-400 hover:bg-white/10'}`} dangerouslySetInnerHTML={{ __html: link.label }} />
                    : <span key={index} className="rounded-lg px-3 py-1.5 text-xs text-slate-400" dangerouslySetInnerHTML={{ __html: link.label }} />)}
            </div>}
        </section>
    </Layout>;
}

const METRIC = {
    opened: { name: 'open rate', rate: 'open_rate' },
    clicked: { name: 'click rate', rate: 'click_rate' },
    converted: { name: 'goal conversion rate', rate: 'conversion_rate' },
};

function goalClosing(goal) {
    if (!goal.closes_at) return '';
    const closes = new Date(goal.closes_at);
    return closes > new Date() ? `Still counting until ${closes.toLocaleString()}.` : `Counted until ${closes.toLocaleString()}.`;
}

function verdictText(abTest) {
    const metric = METRIC[abTest.metric];
    const lead = abTest.leading ? `Version ${abTest.leading} is ahead on ${metric.name}` : null;
    if (abTest.verdict === 'clear' && lead) return `${lead}, and the gap is big enough to trust (${abTest.confidence}% confidence).`;
    if (abTest.verdict === 'not_clear' && lead) return `${lead}, but the gap could still be chance (${abTest.confidence}% confidence). Give it more time, or treat the versions as about even.`;
    if (abTest.verdict === 'too_early') return `${lead ? `${lead}, but it's` : "It's"} too early to call. Each version needs at least 30 sends, and some results coming in, before the gap means much.`;
    return `The versions are level on ${metric.name} so far.`;
}

function AbResults({ abTest, broadcast, error, onPause, pausing }) {
    const metric = METRIC[abTest.metric];
    const group = abTest.test_group;
    const withGoal = Boolean(abTest.goal);
    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">A/B results</h2>
        <p className="mt-1 text-sm leading-6 text-slate-300">{verdictText(abTest)}</p>
        <p className="mt-1 text-xs leading-5 text-slate-400">
            {withGoal && <>Goal: {abTest.goal.words.title.toLowerCase()} within {abTest.goal.window_days} {abTest.goal.window_days === 1 ? 'day' : 'days'} of the send. {goalClosing(abTest.goal)} </>}
            {group && `These numbers are from the ${group.percent}% test group. `}
            {broadcast.channel === 'push'
                ? 'An open is a tap on the push, reported by your app, so opens keep coming in as people get to their phones. '
                : "Opens and clicks come from your provider's tracking, so they keep coming in for a few days. "}
            Rates are out of messages sent.
            {abTest.metric === 'opened' && broadcast.channel === 'email' && (broadcast.tells_real_opens ? ' Only opens by a person count here, not the ones mail apps make on their own.' : ' Open rates run high because Apple Mail opens emails on its own.')}
        </p>
        {group && <WinnerSend abTest={abTest} group={group} broadcast={broadcast} error={error} onPause={onPause} pausing={pausing} />}
        <div className="mt-4 grid gap-3 md:grid-cols-2">
            {abTest.variants.map((variant) => {
                const byPeople = variant.real_opened !== null && variant.real_opened !== undefined;
                const openRate = byPeople ? variant.real_open_rate : variant.open_rate;
                const rate = abTest.metric === 'opened' ? openRate : variant[metric.rate];
                return <div key={variant.key} className={`rounded-lg border p-4 ${abTest.leading === variant.key ? 'border-emerald-400/50 bg-emerald-400/5' : 'border-white/10 bg-slate-950/40'}`}>
                    <div className="flex items-center justify-between gap-3 text-sm">
                        <span className="font-medium">Version {variant.key}{abTest.leading === variant.key && <span className="ml-2 rounded bg-emerald-400/15 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-200">leading</span>}</span>
                        <span className="text-slate-200" title={metric.name}>{rate === null ? '—' : `${rate}%`}</span>
                    </div>
                    {variant.subject && <p className="mt-1 truncate text-xs text-slate-400" title={variant.subject}>{variant.subject}</p>}
                    <div className="mt-3 h-1.5 overflow-hidden rounded-full bg-white/10"><div className="h-full rounded-full bg-emerald-400" style={{ width: `${Math.min(100, rate ?? 0)}%` }} /></div>
                    <dl className="mt-3 grid grid-cols-3 gap-x-2 gap-y-3 text-xs">
                        <Mini label="Sent" value={variant.sent} />
                        <Mini label="Delivered" value={variant.delivered} />
                        <Mini label="Opened" value={byPeople ? variant.real_opened : variant.opened} hint={openRate !== null ? `${openRate}%` : null} />
                        {broadcast.channel !== 'push' && <Mini label="Clicked" value={variant.clicked} hint={variant.click_rate !== null ? `${variant.click_rate}%` : null} />}
                        <Mini label="Unsubscribed" value={variant.unsubscribed} hint={variant.unsubscribe_rate ? `${variant.unsubscribe_rate}%` : null} warn={variant.unsubscribed > 0} />
                        {withGoal && <Mini label="Converted" value={variant.converted} hint={variant.conversion_rate !== null ? `${variant.conversion_rate}%` : null} />}
                    </dl>
                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500">
                        <span>{(variant.skipped > 0 || variant.failed > 0) ? `${variant.skipped} skipped · ${variant.failed} failed of ${variant.recipients}` : ''}</span>
                        <Link href={engagePath(`messages?broadcast=${broadcast.id}&variant=${variant.key}`)} className="font-medium text-emerald-300 hover:text-emerald-200">Version {variant.key}'s messages →</Link>
                    </div>
                </div>;
            })}
        </div>
    </section>;
}

// The rest of the audience, held back while the test group decides. Until a
// version goes to them this offers the send (the leader by default); after,
// it says which version went and how that send is going.
function WinnerSend({ abTest, group, broadcast, error, onPause, pausing }) {
    const [choice, setChoice] = useState(abTest.leading ?? abTest.variants[0]?.key ?? 'A');
    const [sending, setSending] = useState(false);
    const paused = broadcast.status === 'paused';
    const people = (n) => `${n.toLocaleString()} ${n === 1 ? 'person' : 'people'}`;
    const when = (iso) => new Date(iso).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

    if (group.winner) {
        return <div className="mt-4 rounded-lg border border-emerald-400/30 bg-emerald-400/5 p-4 text-sm">
            <p className="font-medium text-emerald-100">Version {group.winner} went to the other {people(group.winner_recipients)}.</p>
            <p className="mt-1 text-xs text-slate-400">
                Sent {when(group.winner_sent_at)}.{' '}
                {group.winner_pending > 0 ? `${group.winner_sent} sent so far, ${group.winner_pending} ${paused ? 'not sent yet' : 'still sending'}.` : `${group.winner_sent} sent. The outcome above includes them.`}
            </p>
        </div>;
    }

    if (group.held === 0) return null;

    const send = () => {
        const confirmText = `Send version ${choice} to the other ${people(group.held)} in “${broadcast.name}”?`
            + (abTest.leading && choice !== abTest.leading ? ` Version ${abTest.leading} is the one ahead right now.` : '')
            + " It goes out now and can't be undone. The test results above stay as they are.";
        if (!window.confirm(confirmText)) return;
        router.post(engagePath(`broadcasts/${broadcast.id}/send-winner`), { variant: choice }, {
            preserveScroll: true,
            onStart: () => setSending(true),
            onFinish: () => setSending(false),
        });
    };

    let timing = 'Look at the results, then choose the version they get.';
    if (paused) {
        timing = "This broadcast is paused, so they won't get anything for now. Unpause it before you send the winner.";
    } else if (group.auto_skipped_at) {
        timing = `No version had clearly won when the ${group.auto_after_hours}-hour wait ended, so we didn't send anything. Choose the version they get.`;
    } else if (group.steer_every_hours) {
        timing = group.next_wave_at
            ? `The next batch goes out at ${when(group.next_wave_at)}. Each time, more people get the version that is doing better. If you don't want to wait, you can send one version to all of them now.`
            : "We send it one batch at a time. Each time, more people get the version that is doing better. If you don't want to wait, you can send one version to all of them now.";
    } else if (group.auto_due_at) {
        timing = `If a version has clearly won by ${when(group.auto_due_at)}, it goes to them then. You can send one sooner.`;
    }

    return <div className="mt-4 rounded-lg border border-sky-400/30 bg-sky-400/5 p-4">
        <p className="text-sm font-medium text-sky-100">{people(group.held)} {group.steer_every_hours ? `${group.held === 1 ? "hasn't" : "haven't"} got it yet` : `${group.held === 1 ? 'is' : 'are'} waiting for the winner`}</p>
        <p className="mt-1 text-xs leading-5 text-slate-400">{!group.steer_every_hours && "They weren't in the test group. "}{timing}</p>
        <Waves waves={group.waves} when={when} />
        {!paused && <div className="mt-3 flex flex-wrap items-center gap-3">
            <label className="sr-only" htmlFor="winner-version">Version to send</label>
            <select id="winner-version" className={`${inputClass.replace('w-full', 'w-auto')} mt-0`} value={choice} onChange={(e) => setChoice(e.target.value)}>
                {abTest.variants.map((variant) => <option key={variant.key} value={variant.key}>Version {variant.key}{abTest.leading === variant.key ? ' (leading)' : ''}</option>)}
            </select>
            <button type="button" className={buttonClass} disabled={sending} onClick={send}>Send version {choice} to the remaining {group.held.toLocaleString()}</button>
            {broadcast.status === 'completed' && broadcast.can_pause
                && <button type="button" className={secondaryButtonClass} disabled={pausing} onClick={onPause}>Pause</button>}
        </div>}
        {error && <p role="alert" className="mt-2 text-xs text-rose-300">{error}</p>}
    </div>;
}

// What each wave of a self-steering send did, newest last.
function Waves({ waves, when }) {
    if (!waves?.length) return null;
    return <ol className="mt-3 space-y-1 text-xs text-slate-300">{waves.map((wave, index) => <li key={index}><span className="text-slate-400">{when(wave.at)}:</span> {Object.entries(wave.people ?? {}).map(([key, total]) => `${total.toLocaleString()} got version ${key}`).join(', ')}</li>)}</ol>;
}

function Mini({ label, value, hint, warn = false }) {
    return <div><dt className="uppercase tracking-wider text-slate-500">{label}</dt><dd className={`mt-0.5 ${warn ? 'text-amber-200' : 'text-slate-200'}`}>{value}{hint && <span className="ml-1 text-slate-500">{hint}</span>}</dd></div>;
}

function Stat({ label, value, tone, hint }) {
    return <div>
        <div className="text-xs uppercase tracking-wider text-slate-400">{label}</div>
        <div className={`mt-1 text-2xl font-semibold ${tone}`}>{value}</div>
        {hint && <div className="mt-1 text-xs text-slate-400">{hint}</div>}
    </div>;
}
