import { router } from '@inertiajs/react';
import { useState } from 'react';
import { panelClass, secondaryButtonClass } from './Layout';
import { count, hourName, howLong, liftText, money, peopleText } from '../lib/broadcastCopy';
import { engagePath } from '../lib/engagePath';

const percent = (value) => (value === null || value === undefined ? null : `${value}%`);

/** Save the people behind a number as a segment that keeps itself up to date. */
function AudienceButton({ broadcast, result, link = null, children, className }) {
    const [saving, setSaving] = useState(false);
    const save = () => router.post(engagePath(`broadcasts/${broadcast.id}/audience`), { result, link }, {
        onStart: () => setSaving(true),
        onFinish: () => setSaving(false),
    });
    return <button type="button" disabled={saving} onClick={save} className={className ?? 'text-xs font-medium text-emerald-300 hover:text-emerald-200 disabled:opacity-50'}>{saving ? 'Saving…' : children}</button>;
}

export function ReportLoading() {
    return <section className={`${panelClass} mt-6`} aria-busy="true">
        <h2 className="font-semibold">What people did</h2>
        <p className="mt-2 text-sm text-slate-400">Counting opens, clicks and what came after…</p>
        <div className="mt-5 grid grid-cols-2 gap-4 sm:grid-cols-4">
            {[0, 1, 2, 3].map((index) => <div key={index} className="h-14 animate-pulse rounded-lg bg-white/5" />)}
        </div>
    </section>;
}

export default function BroadcastReport({ broadcast, insights, goal }) {
    return <>
        <Totals broadcast={broadcast} insights={insights} goal={goal} />
        <Difference lift={insights.lift} goal={goal} />
        <Money rows={insights.money} days={goal?.window_days ?? 7} lift={insights.lift} />
        <div className="mt-6 grid gap-6 xl:grid-cols-2">
            <Links broadcast={broadcast} links={insights.links} />
            <AfterClick after={insights.after_click} />
        </div>
        <Timing timing={insights.timing} broadcast={broadcast} />
        <Groups groups={insights.groups} goal={goal} broadcast={broadcast} />
        <Cost cost={insights.cost} totals={insights.totals} />
        <NextAudiences broadcast={broadcast} totals={insights.totals} goal={goal} />
    </>;
}

function Totals({ broadcast, insights, goal }) {
    const { totals, forecast } = insights;
    const email = broadcast.channel === 'email';
    const push = broadcast.channel === 'push';
    const expected = Object.fromEntries((forecast ?? []).map((row) => [row.key, row]));
    const automatic = totals.real_opened === null ? 0 : Math.max(0, totals.opened - totals.real_opened);

    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">What people did</h2>
        <p className="mt-1 text-xs text-slate-400">This is everyone we sent it to{broadcast.tested && ', no matter which version they got'}. The percentages are out of all the messages we sent.</p>
        <div className="mt-5 grid grid-cols-2 gap-x-4 gap-y-6 sm:grid-cols-3 xl:grid-cols-5">
            {email && <Tile label="Delivered" value={totals.delivered} rate={totals.delivery_rate} hint={totals.delivered === 0 && totals.sent > 0 ? 'No delivery reports yet' : null} />}
            {email && totals.real_opened !== null
                ? <Tile label="People who opened it" value={totals.real_opened} rate={totals.real_open_rate} hint={automatic > 0 ? `Another ${automatic.toLocaleString()} were opened by the mail app, not the person` : null} />
                : <Tile label={push ? 'Tapped' : 'Opened'} value={totals.opened} rate={totals.open_rate} hint={email ? 'Some of these were opened by the mail app, not the person' : null} />}
            {!push && <Tile label="Clicked" value={totals.clicked} rate={totals.click_rate} hint={expectedText(expected.clicked)} tone={expected.clicked?.verdict} />}
            {goal && <Tile label={goal.words.title} value={totals.converted} rate={totals.conversion_rate} hint={`Within ${count(goal.window_days, 'day')} of getting it`} />}
            {email && <Tile label="Replied" value={totals.replied} rate={totals.replied > 0 ? totals.reply_rate : null} />}
        </div>
    </section>;
}

function expectedText(row) {
    if (!row) return null;
    const range = row.low === row.high ? row.low.toLocaleString() : `${row.low.toLocaleString()} to ${row.high.toLocaleString()}`;
    return `${{ below: 'Lower than usual', above: 'Better than usual', as_expected: 'As expected' }[row.verdict]}. We expected ${range}`;
}

function Tile({ label, value, rate, hint, tone }) {
    return <div>
        <div className="text-xs text-slate-400">{label}</div>
        <div className="mt-1 text-2xl font-semibold text-slate-100">{(value ?? 0).toLocaleString()}{percent(rate) && <span className="ml-2 text-sm font-normal text-slate-400">{percent(rate)}</span>}</div>
        {hint && <div className={`mt-1 text-xs ${tone === 'below' ? 'text-amber-200' : tone === 'above' ? 'text-emerald-300' : 'text-slate-400'}`}>{hint}</div>}
    </div>;
}

function Difference({ lift, goal }) {
    const text = liftText(lift, goal?.words);
    if (!text) return null;
    const tone = { better: 'border-emerald-400/30 bg-emerald-400/5', worse: 'border-rose-400/30 bg-rose-400/5' }[lift.goal.verdict] ?? 'border-white/10 bg-white/[0.03]';
    const top = Math.max(lift.goal.sent_rate ?? 0, lift.goal.holdout_rate ?? 0) || 1;

    return <section className={`mt-6 rounded-2xl border p-6 ${tone}`}>
        <h2 className="font-semibold">{text.title}</h2>
        <p className="mt-1 text-sm leading-6 text-slate-300">{text.body}</p>
        <div className="mt-4 max-w-xl space-y-3">
            <Bar label={`Got it (${lift.people.sent.toLocaleString()})`} value={`${lift.goal.sent_rate ?? 0}% ${goal?.words.did ?? 'did it'}`} share={(lift.goal.sent_rate ?? 0) / top} />
            <Bar label={`Left out (${lift.people.holdout.toLocaleString()})`} value={`${lift.goal.holdout_rate ?? 0}% ${goal?.words.did ?? 'did it'}`} share={(lift.goal.holdout_rate ?? 0) / top} muted />
        </div>
        <p className="mt-4 text-xs text-slate-400">{lift.still_counting ? 'Still counting' : 'Counted'} until {new Date(lift.counting_until).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })}.</p>
    </section>;
}

function Bar({ label, value, share, muted = false }) {
    return <div>
        <div className="flex items-baseline justify-between gap-3 text-xs"><span className="min-w-0 break-words text-slate-300">{label}</span><span className="shrink-0 text-slate-200">{value}</span></div>
        <div className="mt-1.5 h-2 overflow-hidden rounded bg-white/5"><div className={`h-full rounded ${muted ? 'bg-slate-500' : 'bg-emerald-400'}`} style={{ width: `${Math.max(share > 0 ? 1 : 0, Math.min(100, share * 100))}%` }} /></div>
    </div>;
}

// An average to the nearest naira or dollar: kobo would only look precise.
const average = (minor, currency) => money(Math.round(minor / 100) * 100, currency);

function Money({ rows, days, lift }) {
    if (!rows?.length) return null;
    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">Money that came in</h2>
        <p className="mt-1 text-sm leading-6 text-slate-400">What people paid within {count(days, 'day')} of getting this message. Some of them would have paid anyway.{!lift && ' To know how many, leave some people out next time.'}</p>
        <div className="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            {rows.map((row) => {
                const compared = lift?.money?.find((entry) => entry.event === row.event && entry.currency === row.currency);
                return <div key={`${row.event}-${row.currency}`} className="rounded-lg border border-white/10 bg-slate-950/40 p-4">
                    <div className="text-2xl font-semibold text-slate-100">{money(row.amount, row.currency)}</div>
                    <div className="mt-1 break-words text-sm text-slate-300">{row.words.title}</div>
                    <div className="mt-2 text-xs text-slate-400">{count(row.times, 'payment')} from {peopleText(row.people)}</div>
                    {compared && <div className="mt-2 border-t border-white/10 pt-2 text-xs leading-5 text-slate-300">On average, people who got it paid {average(compared.sent_each, row.currency)} each. The people we left out paid {average(compared.holdout_each, row.currency)} each.</div>}
                </div>;
            })}
        </div>
        {rows.length > 1 && <p className="mt-3 text-xs text-slate-400">Don’t add these amounts together. If someone put money in their wallet and paid for a session with it, the same money is in both.</p>}
    </section>;
}

function Links({ broadcast, links }) {
    if (broadcast.channel === 'push') return null;
    const top = Math.max(1, ...links.map((link) => link.people));
    return <section className={panelClass}>
        <h2 className="font-semibold">Clicks on each link</h2>
        {links.length === 0
            ? <p className="mt-3 text-sm text-slate-400">{broadcast.tells_real_opens ? 'Nobody has clicked a link yet.' : 'This broadcast went out before we started counting clicks on each link.'}</p>
            : <div className="mt-4 space-y-4">
                {links.map((link) => <div key={link.key}>
                    <Bar label={<span className="break-all font-mono">{link.url.replace(/^https?:\/\//, '')}</span>} value={peopleText(link.people)} share={link.people / top} />
                    <div className="mt-1.5 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-400">
                        <span>{count(link.clicks, 'click')}{link.automatic > 0 && `. Another ${link.automatic.toLocaleString()} came from email security checks, not people.`}</span>
                        {link.people > 0 && <AudienceButton broadcast={broadcast} result="clicked" link={link.key}>Save these people as a segment</AudienceButton>}
                    </div>
                </div>)}
            </div>}
    </section>;
}

function AfterClick({ after }) {
    const top = Math.max(1, ...after.events.map((event) => event.people));
    return <section className={panelClass}>
        <h2 className="font-semibold">What they did after clicking</h2>
        {after.events.length === 0
            ? <p className="mt-3 text-sm leading-6 text-slate-400">{after.people === 0 ? 'Nobody has clicked yet.' : `${peopleText(after.people)} clicked, but we didn’t see them do anything in the next ${after.hours} hours. If they did something on a page that is not connected to Trigger Engage, it won’t show here.`}</p>
            : <>
                <p className="mt-1 text-xs text-slate-400">{peopleText(after.people)} clicked. This is what they did in the next {after.hours} hours.</p>
                <div className="mt-4 space-y-4">{after.events.map((event) => <Bar key={event.event} label={event.words.title} value={`${peopleText(event.people)} · ${event.rate}%`} share={event.people / top} />)}</div>
            </>}
    </section>;
}

function Timing({ timing, broadcast }) {
    if (!timing) return null;
    const verb = broadcast.channel === 'push' ? 'tapped' : 'opened';
    const deadline = timing.deadline;
    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">When people {verb}</h2>
        <p className="mt-1 text-sm text-slate-400">Out of the people who {verb} it, half {verb} it within {howLong(timing.median_seconds)}.</p>
        {deadline && <p className={`mt-3 rounded-lg border p-3 text-sm leading-6 ${deadline.late > 0 ? 'border-amber-400/30 bg-amber-400/5 text-amber-100' : 'border-white/10 bg-white/[0.03] text-slate-300'}`}>
            {deadline.passed
                ? `${peopleText(deadline.opened)}${deadline.opened_rate !== null ? ` (${deadline.opened_rate}%)` : ''} ${verb} it before the deadline, and ${deadline.clicked.toLocaleString()} clicked in time.`
                : `${peopleText(deadline.opened)} have ${verb} it so far. The deadline is ${new Date(deadline.at).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' })}.`}
            {deadline.late > 0 && ` ${peopleText(deadline.late)} got it after the deadline had passed.`}
        </p>}
        <div className="mt-5 grid gap-8 lg:grid-cols-2">
            <div className="space-y-3">{timing.within.map((bucket) => <Bar key={bucket.label} label={bucket.label} value={`${bucket.rate}% · ${bucket.people.toLocaleString()}`} share={bucket.rate / 100} />)}</div>
            <HourBars hours={timing.hours} verb={verb} />
        </div>
    </section>;
}

// One series, one hue: how many opened in each hour of the day.
function HourBars({ hours, verb }) {
    const max = Math.max(1, ...hours);
    const peak = hours.indexOf(Math.max(...hours));
    return <figure>
        <figcaption className="text-xs text-slate-400">Time of day they {verb} it. Most did around {hourName(peak)}.</figcaption>
        <div className="mt-3 flex h-36 items-end gap-0.5 border-b border-white/10" role="img" aria-label={hours.map((total, hour) => (total > 0 ? `${hourName(hour)}: ${total}` : null)).filter(Boolean).join(', ')}>
            {hours.map((total, hour) => <div key={hour} className="group relative flex h-full flex-1 items-end">
                <div className={`w-full rounded-t ${hour === peak ? 'bg-emerald-300' : 'bg-emerald-400/60 group-hover:bg-emerald-300'}`} style={{ height: `${total > 0 ? Math.max(2, (total / max) * 100) : 0}%` }} />
                <span className={`pointer-events-none absolute bottom-full z-10 mb-1 hidden whitespace-nowrap rounded bg-slate-800 px-2 py-1 text-xs text-slate-100 group-hover:block ${hour > 16 ? 'right-0' : 'left-0'}`}>{hourName(hour)}: {peopleText(total)}</span>
            </div>)}
        </div>
        <div className="mt-1 flex justify-between text-[11px] text-slate-400" aria-hidden="true">{[0, 6, 12, 18].map((hour) => <span key={hour} className="flex-1">{hourName(hour)}</span>)}</div>
    </figure>;
}

function Groups({ groups, goal, broadcast }) {
    const [chosen, setChosen] = useState(0);
    if (!groups?.length) return null;
    const group = groups[Math.min(chosen, groups.length - 1)];
    const push = broadcast.channel === 'push';
    const opened = (row) => (row.real_opened !== null && row.real_opened !== undefined ? row.real_open_rate : row.open_rate);
    return <section className={`${panelClass} mt-6`}>
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="font-semibold">Who it worked for</h2>
            <div className="flex flex-wrap gap-2">{groups.map((entry, index) => <button key={entry.key} type="button" aria-pressed={entry === group} onClick={() => setChosen(index)} className={`rounded-full px-3 py-1 text-xs ${entry === group ? 'bg-emerald-400 text-slate-950' : 'bg-white/5 text-slate-400 hover:bg-white/10'}`}>{entry.label}</button>)}</div>
        </div>
        <p className="mt-1 text-xs text-slate-400">Each person stays in the group they were in on the day we sent it, even if that has changed since.</p>
        <div className="mt-4 overflow-x-auto"><table className="w-full min-w-[34rem] text-left text-sm">
            <thead><tr className="text-xs text-slate-400"><th className="pb-3 pr-4 font-medium">{group.label}</th><th className="pb-3 pr-4 text-right font-medium">Sent</th><th className="pb-3 pr-4 text-right font-medium">{push ? 'Tapped' : 'Opened'}</th>{!push && <th className="pb-3 pr-4 text-right font-medium">Clicked</th>}{goal && <th className="pb-3 pr-4 text-right font-medium">{goal.words.title}</th>}<th className="pb-3 text-right font-medium">Unsubscribed</th></tr></thead>
            <tbody className="divide-y divide-white/[0.07]">{group.rows.map((row) => <tr key={row.name}>
                <td className="py-3 pr-4 text-slate-200">{row.name}{row.sent < 50 && <span className="ml-2 text-xs text-slate-500">too few to judge</span>}</td>
                <Cell value={row.sent} />
                <Cell value={row.real_opened ?? row.opened} rate={opened(row)} />
                {!push && <Cell value={row.clicked} rate={row.click_rate} />}
                {goal && <Cell value={row.converted} rate={row.conversion_rate} />}
                <Cell value={row.unsubscribed} rate={row.unsubscribe_rate} last />
            </tr>)}</tbody>
        </table></div>
    </section>;
}

function Cell({ value, rate, last = false }) {
    return <td className={`py-3 text-right tabular-nums text-slate-200 ${last ? '' : 'pr-4'}`}>{(value ?? 0).toLocaleString()}{percent(rate) && <span className="ml-1.5 text-xs text-slate-400">{percent(rate)}</span>}</td>;
}

function Cost({ cost, totals }) {
    const support = cost.support_after;
    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">People we may have lost or disturbed</h2>
        <div className="mt-5 grid grid-cols-2 gap-x-4 gap-y-6 sm:grid-cols-4">
            <Tile label="Unsubscribed" value={cost.unsubscribed} rate={cost.unsubscribed > 0 ? totals.unsubscribe_rate : null} />
            <Tile label="Marked as spam" value={cost.complained} rate={cost.complained > 0 ? totals.complaint_rate : null} hint="Gmail can start blocking us if this gets to 0.3%" />
            <Tile label="Bounced" value={cost.bounced} rate={cost.bounced > 0 ? totals.bounce_rate : null} hint="Keep it under 2%" />
            {support !== null && <Tile label="Wrote to support" value={support} hint={`In the ${cost.support_hours} hours after we sent it. In the ${cost.support_hours} hours before, it was ${cost.support_before.toLocaleString()}`} />}
        </div>
    </section>;
}

function NextAudiences({ broadcast, totals, goal }) {
    const opened = totals.real_opened ?? totals.opened;
    const choices = [
        goal && totals.clicked > 0 && ['clicked_no_goal', `Clicked but haven’t ${goal.words.done}`],
        broadcast.channel !== 'push' && opened > totals.clicked && ['opened_not_clicked', 'Opened but didn’t click'],
        opened < totals.sent && ['not_opened', broadcast.channel === 'push' ? 'Didn’t tap' : 'Didn’t open'],
        goal && totals.converted > 0 && ['goal', goal.words.title],
        totals.replied > 0 && ['replied', 'Replied'],
    ].filter(Boolean);
    if (choices.length === 0) return null;
    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">Who do you want to message next?</h2>
        <p className="mt-1 text-sm text-slate-400">Save any of these groups as a segment. The list keeps updating itself.</p>
        <div className="mt-4 flex flex-wrap gap-3">{choices.map(([result, label]) => <AudienceButton key={result} broadcast={broadcast} result={result} className={secondaryButtonClass}>{label}</AudienceButton>)}</div>
    </section>;
}

export function Debrief({ debrief, writtenAt }) {
    if (!debrief) return null;
    return <section className="mt-6 rounded-2xl border border-emerald-400/20 bg-emerald-400/[0.04] p-6">
        <div className="flex flex-wrap items-baseline justify-between gap-2"><h2 className="font-semibold">How it went</h2><span className="text-xs text-slate-400">Written {new Date(writtenAt).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })}, two days after it finished</span></div>
        <p className="mt-3 text-base text-slate-100">{debrief.headline}</p>
        {debrief.lines.length > 0 && <ul className="mt-3 space-y-1.5 text-sm leading-6 text-slate-300">{debrief.lines.map((line) => <li key={line}>{line}</li>)}</ul>}
        {debrief.next.length > 0 && <div className="mt-4 border-t border-white/10 pt-4"><h3 className="text-sm font-medium text-emerald-200">What to do now</h3><ul className="mt-2 list-disc space-y-1.5 pl-5 text-sm leading-6 text-slate-300">{debrief.next.map((line) => <li key={line}>{line}</li>)}</ul></div>}
    </section>;
}

