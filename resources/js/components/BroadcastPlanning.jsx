import { Deferred } from '@inertiajs/react';
import { FieldError, inputClass, panelClass } from './Layout';
import { count, forecastBasis, peopleText, placeTime, sendingTime } from '../lib/broadcastCopy';

const labelClass = 'block text-xs font-medium uppercase tracking-wider text-slate-400';
const smallInput = `${inputClass.replace('w-full', 'w-20')} mt-0`;

// Events in plain words. Two that share the same words also show their own name.
function goalOptions(events) {
    const same = (title) => events.filter((event) => event.words.title === title).length > 1;
    return events.map(({ id, name, words }) => ({ id, label: same(words.title) ? `${words.title} (${name})` : words.title })).sort((a, b) => a.label.localeCompare(b.label));
}

/** What this broadcast is for. It can't be sent until this is answered. */
export function GoalPanel({ events, windows, eventId, windowDays, noGoal, onChange, onWindow, error, editable }) {
    const answered = Boolean(eventId) || noGoal;
    return <section className={`${panelClass} ${editable && !answered ? 'border-amber-400/40' : ''}`}>
        <h2 className="text-lg font-semibold">What do you want people to do?</h2>
        <p className="mt-1 text-sm text-slate-400">Choose one thing, like booking a session. The report will show how many people did it after getting this message.</p>
        <div className="mt-5 grid gap-4 sm:grid-cols-2">
            <label className={labelClass}>Goal<select className={inputClass} disabled={!editable} value={eventId ? String(eventId) : noGoal ? 'none' : ''} onChange={(e) => onChange(e.target.value === 'none' ? { goal: null, none: true } : { goal: e.target.value ? Number(e.target.value) : null, none: false })}>
                <option value="">Choose a goal</option>
                <option value="none">No goal, this is just for their information</option>
                {goalOptions(events).map(({ id, label }) => <option key={id} value={id}>{label}</option>)}
            </select></label>
            {eventId && <label className={labelClass}>Count people who do it within<select className={inputClass} disabled={!editable} value={windowDays ?? 7} onChange={(e) => onWindow(Number(e.target.value))}>{windows.map((days) => <option key={days} value={days}>{count(days, 'day')}</option>)}</select></label>}
        </div>
        {editable && !answered && <p className="mt-3 text-xs text-amber-200">You need to choose one before you can send this.</p>}
        {noGoal && !eventId && <p className="mt-3 text-xs text-slate-400">You’ll still see how many people opened and clicked, but you won’t know if the message made them do anything.</p>}
        {events.length === 0 && <p className="mt-3 text-xs text-slate-400">Nothing has come in from your app yet. When someone does something in the app, like booking a session, it will show here.</p>}
        <FieldError message={error} />
    </section>;
}

/** Who to leave out and when to send. */
export function SendingPanel({ data, onChange, errors, goal, timezone, editable }) {
    const hasGoal = Boolean(goal);
    const holding = data.holdout_percent !== null && data.holdout_percent !== undefined;
    return <section className={panelClass}>
        <h2 className="text-lg font-semibold">Who to leave out, and when to send</h2>
        <div className="mt-5 space-y-5">
            <Choice checked={holding} disabled={!editable || (!hasGoal && !holding)} onChange={(on) => onChange({ holdout_percent: on ? 10 : null })}
                title="Leave some people out to compare"
                text={hasGoal ? `Some people, picked at random, won’t get this message. Afterwards, the report compares them with the people who got it. If the people who got it ${goal.words.did} more often than the people who didn’t, the message worked.` : 'Choose a goal first. Without one, there is nothing to compare.'}>
                {holding && <label className="mt-3 flex flex-wrap items-center gap-2 text-xs text-slate-400">Leave out <input type="number" min="1" max="50" aria-label="Percent of people to leave out" disabled={!editable} className={smallInput} value={data.holdout_percent} onChange={(e) => onChange({ holdout_percent: e.target.value === '' ? '' : Number(e.target.value) })} />% of the people who are supposed to get it</label>}
                <FieldError message={errors.holdout_percent} />
            </Choice>
            <Choice checked={data.rest_tired} disabled={!editable} onChange={(on) => onChange({ rest_tired: on })}
                title="Skip people who may be tired of our messages"
                text="They got 3 or more messages from us in the last 7 days, or didn’t open any of the last 5 emails we sent them." />
            <Choice checked={data.best_hour} disabled={!editable} onChange={(on) => onChange({ best_hour: on })}
                title="Send to each person at the time they usually open our messages"
                text="It will go out over the next 24 hours. If we don’t know someone’s usual time, we’ll use the time most people open." />
            <div>
                <label className="text-sm font-medium text-slate-100" htmlFor="deadline">Is there a deadline in this message?</label>
                <p className="mt-0.5 text-xs leading-5 text-slate-400">For example, the day nominations close. The report will show how many people opened it in time. Leave it empty if there isn’t one.</p>
                <div className="mt-2 flex flex-wrap items-center gap-3">
                    <input id="deadline" type="datetime-local" disabled={!editable} className={`${inputClass.replace('w-full', 'w-60')} mt-0 [color-scheme:dark]`} value={data.deadline_at ?? ''} onChange={(e) => onChange({ deadline_at: e.target.value || null })} />
                    {data.deadline_at && <span className="text-xs text-slate-400">{placeTime(timezone)}</span>}
                </div>
                <FieldError message={errors.deadline_at} />
            </div>
        </div>
    </section>;
}

function Choice({ checked, disabled, onChange, title, text, children }) {
    return <div>
        <label className="flex items-start gap-3">
            <input type="checkbox" className="mt-1 accent-emerald-400" disabled={disabled} checked={Boolean(checked)} onChange={(e) => onChange(e.target.checked)} />
            <span><span className={`text-sm font-medium ${disabled && !checked ? 'text-slate-400' : 'text-slate-100'}`}>{title}</span><span className="mt-0.5 block text-xs leading-5 text-slate-400">{text}</span></span>
        </label>
        {children && <div className="ml-7">{children}</div>}
    </div>;
}

/** What it will probably do, from what past broadcasts did. */
export function ForecastPanel({ forecast, channel, dirty }) {
    if (forecast === null) return null;
    return <section className={panelClass}>
        <h2 className="text-lg font-semibold">What will probably happen</h2>
        <Deferred data="forecast" fallback={<p className="mt-2 text-sm text-slate-400">Checking how your past broadcasts did…</p>}>
            <Forecast forecast={forecast} channel={channel} dirty={dirty} />
        </Deferred>
    </section>;
}

function Forecast({ forecast, channel, dirty }) {
    const { expected, fatigue, ab_test: test } = forecast;
    const range = (row) => (row.low === row.high ? row.low.toLocaleString() : `${row.low.toLocaleString()} to ${row.high.toLocaleString()}`);
    const time = sendingTime(forecast.minutes);
    const warnings = [
        forecast.misses_deadline && 'Some people will get this after the deadline. Send it to fewer people, or move the deadline.',
        fatigue.level !== 'low' && fatigueText(fatigue),
        test && test.big_enough === false && testText(test),
    ].filter(Boolean);

    return <>
        <p className="mt-1 text-sm text-slate-400">{forecastBasis(forecast)}{dirty && ' Save your changes to update these numbers.'}</p>
        <div className="mt-5 grid grid-cols-2 gap-x-4 gap-y-5 sm:grid-cols-4">
            <Guess label="Will get it" value={forecast.reach.toLocaleString()} hint={leftOut(forecast)} />
            {expected.opened && <Guess label={channel === 'push' ? 'Will tap' : 'Will open'} value={range(expected.opened)} hint={channel === 'email' ? 'Some of these will be opened by the mail app, not the person' : null} />}
            {channel !== 'push' && expected.clicked && <Guess label="Will click" value={range(expected.clicked)} />}
            {expected.unsubscribed && <Guess label="Will unsubscribe" value={range(expected.unsubscribed)} />}
        </div>
        {time && <p className="mt-4 text-xs text-slate-400">It will take {time} to go out to everyone.</p>}
        {warnings.length > 0 && <ul className="mt-4 space-y-2">{warnings.map((text) => <li key={text} className="rounded-lg border border-amber-400/20 bg-amber-400/5 p-3 text-xs leading-5 text-amber-100">{text}</li>)}</ul>}
    </>;
}

function leftOut({ resting, holdout }) {
    const parts = [holdout > 0 && `${holdout.toLocaleString()} left out to compare`, resting > 0 && `${resting.toLocaleString()} skipped because they may be tired of our messages`].filter(Boolean);
    return parts.length ? parts.join(', ') : null;
}

function fatigueText({ people, crowded, ignoring, tired }) {
    const why = [
        crowded > 0 && `${crowded.toLocaleString()} of them got 3 or more messages from us in the last 7 days`,
        ignoring > 0 && `${ignoring.toLocaleString()} didn’t open any of the last 5 we sent them`,
    ].filter(Boolean).join(', and ');
    return `${tired.toLocaleString()} of these ${peopleText(people)} may be tired of hearing from us. ${why}. You can skip them below.`;
}

function testText(test) {
    if (!test.needed_per_version) return `Only ${peopleText(test.per_version)} will get each version, which is too few to know which one is better.`;
    return `This test is too small. ${peopleText(test.per_version)} will get each version, but you need about ${test.needed_per_version.toLocaleString()} each to know which one is better.`;
}

function Guess({ label, value, hint }) {
    return <div><div className="text-xs text-slate-400">{label}</div><div className="mt-1 text-xl font-semibold text-slate-100">{value}</div>{hint && <div className="mt-1 text-xs text-slate-400">{hint}</div>}</div>;
}
