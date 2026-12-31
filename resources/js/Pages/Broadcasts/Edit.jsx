import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Layout, { FieldError, StatusBadge, buttonClass, inputClass, panelClass, secondaryButtonClass } from '../../components/Layout';
import MessageComposer from '../../components/MessageComposer';
import SubscriptionTopicField from '../../components/SubscriptionTopicField';
import { engagePath } from '../../lib/engagePath';
import { ForecastPanel, GoalPanel, SendingPanel } from '../../components/BroadcastPlanning';
import { MissedSchedule, SchedulePicker, ScheduledPanel } from '../../components/BroadcastSchedule';
import { scheduleText, sendConfirmText } from '../../lib/broadcastCopy';

export default function EditBroadcast({ workspace, broadcast, preview, defaultSettings, topics = [], events = [], goalWindows = [1, 3, 7, 14, 30], forecast }) {
    const editable = broadcast.editable;
    const scheduled = broadcast.status === 'scheduled';
    const form = useForm({
        name: broadcast.name,
        channel: broadcast.channel,
        subject: broadcast.subject ?? '',
        preheader: broadcast.preheader ?? '',
        body: broadcast.body ?? '',
        layout: broadcast.layout ?? 'mytherapist',
        from_name: broadcast.from_name ?? '',
        from_address: broadcast.from_address ?? '',
        settings: broadcast.channel === 'email' ? { ...defaultSettings, ...(broadcast.settings ?? {}) } : broadcast.settings,
        subscription_topic_id: broadcast.subscription_topic_id ?? null,
        variants: (broadcast.variants ?? []).map(({ weight, subject, preheader, body }) => ({ weight, subject, preheader, body })),
        ab_metric: broadcast.ab_metric ?? (broadcast.channel === 'sms' ? 'clicked' : 'opened'),
        ab_test_percent: broadcast.ab_test_percent ?? null,
        ab_winner_after_hours: broadcast.ab_winner_after_hours ?? null,
        goal_event_id: broadcast.goal_event_id ?? null,
        goal_window_days: broadcast.goal_window_days ?? 7,
        no_goal: broadcast.no_goal ?? false,
        holdout_percent: broadcast.holdout_percent ?? null,
        deadline_at: broadcast.deadline_at ?? null,
        rest_tired: broadcast.rest_tired ?? false,
        best_hour: broadcast.best_hour ?? false,
        steer_every_hours: broadcast.steer_every_hours ?? null,
    });
    const goalChosen = Boolean(form.data.goal_event_id) || form.data.no_goal;
    const setGoal = ({ goal: eventId, none }) => form.setData({
        ...form.data,
        goal_event_id: eventId,
        no_goal: none,
        // Leaving people out only means something against a goal.
        holdout_percent: eventId ? form.data.holdout_percent : null,
        // A goal is the best way to pick a winner, so choosing one switches the
        // test to it; dropping the goal falls back to the channel's default.
        ab_metric: eventId ? 'converted' : (form.data.ab_metric === 'converted' ? (broadcast.channel === 'sms' ? 'clicked' : 'opened') : form.data.ab_metric),
    });

    // Which version the composer is showing. 0 is version A, the broadcast's
    // own content; B–D fall back to A's for any field they leave empty.
    const [active, setActive] = useState(0);
    const variants = form.data.variants;
    const testing = variants.length >= 2;
    const editingVariant = testing && active > 0 ? variants[active] : null;
    const composerData = editingVariant
        ? { ...form.data, subject: editingVariant.subject ?? form.data.subject, preheader: editingVariant.preheader ?? form.data.preheader, body: editingVariant.body ?? form.data.body }
        : form.data;
    const setComposerField = (field, value) => {
        if (editingVariant && ['subject', 'preheader', 'body'].includes(field)) {
            form.setData('variants', variants.map((variant, index) => (index === active ? { ...variant, [field]: value } : variant)));
            return;
        }
        form.setData(field, value);
    };

    const save = (event) => {
        event.preventDefault();
        form.put(engagePath(`broadcasts/${broadcast.id}`), { preserveScroll: true });
    };

    // "Save & send now" saves through the form, then posts the send on its
    // own, so a refused send comes back on the page and not on the form.
    const pageErrors = usePage().props.errors ?? {};
    const sendError = pageErrors.broadcast;
    const goalError = pageErrors.goal;

    const sendNow = () => {
        if (!window.confirm(sendConfirmText({ ...broadcast, name: form.data.name, variants, ab_test_percent: form.data.ab_test_percent, steer_every_hours: form.data.steer_every_hours, holdout_percent: form.data.holdout_percent, best_hour: form.data.best_hour }, 'Save your edits and send'))) return;
        form.put(engagePath(`broadcasts/${broadcast.id}`), {
            preserveScroll: true,
            onSuccess: () => router.post(engagePath(`broadcasts/${broadcast.id}/send`)),
        });
    };

    // Scheduling asks nothing first: it can be cancelled until it goes out,
    // and the picker has already said who will get it.
    const [picking, setPicking] = useState(false);
    const [scheduling, setScheduling] = useState(false);
    const visit = (after) => ({ preserveScroll: true, onStart: () => setScheduling(true), onFinish: () => setScheduling(false), onSuccess: after });
    const setTime = (at, done) => router.post(engagePath(`broadcasts/${broadcast.id}/schedule`), { scheduled_at: at }, visit(done));
    const saveAndSchedule = (at) => form.put(engagePath(`broadcasts/${broadcast.id}`), { preserveScroll: true, onSuccess: () => setTime(at, () => setPicking(false)) });
    const cancelSchedule = () => router.delete(engagePath(`broadcasts/${broadcast.id}/schedule`), visit());
    const sendScheduledNow = () => {
        if (window.confirm(sendConfirmText(broadcast))) router.post(engagePath(`broadcasts/${broadcast.id}/send`), {}, visit());
    };

    // Who the versions are shared between: everyone but the people left out to
    // compare, and those given a rest (known once the forecast is in).
    const resting = form.data.rest_tired ? (forecast?.fatigue?.tired ?? 0) : 0;
    const remaining = (people) => Math.max(0, Math.round((people - resting) * (1 - (Number(form.data.holdout_percent) || 0) / 100)));
    const planned = broadcast.audience ? { ...broadcast.audience, total: remaining(broadcast.audience.total), sendable: remaining(broadcast.audience.sendable) } : null;

    const audience = <section className={panelClass}>
        <div className="flex items-center justify-between gap-3"><h2 className="text-lg font-semibold">Audience &amp; delivery</h2><StatusBadge status={broadcast.status} /></div>
        <dl className="mt-4 grid gap-4 sm:grid-cols-3">
            <Detail label="Segment" value={broadcast.segment?.name ?? '—'} />
            <Detail label="Delivery channel" value={broadcast.delivery_channel ? `${broadcast.delivery_channel.name} · ${broadcast.delivery_channel.driver}` : '—'} />
            <Detail label="From template" value={broadcast.template?.name ?? '—'} />
        </dl>
        <div className="mt-5"><SubscriptionTopicField topics={topics} value={form.data.subscription_topic_id} onChange={(value) => form.setData('subscription_topic_id', value)} error={form.errors.subscription_topic_id} disabled={!editable} /></div>
        <p className="mt-4 text-xs text-slate-500">Content below started as a copy of the template. Edits here only affect this broadcast — the template stays untouched.</p>
        {broadcast.status !== 'draft' && !scheduled && <Link href={engagePath(`broadcasts/${broadcast.id}`)} className="mt-3 inline-block text-xs font-medium text-emerald-300 hover:text-emerald-200">View delivery report →</Link>}
    </section>;

    return <Layout title={`Broadcast · ${broadcast.name}`} workspace={workspace}>
        <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div><Link href={engagePath('broadcasts')} className="text-sm text-slate-400 hover:text-white">← Back to broadcasts</Link><h1 className="mt-4 text-3xl font-bold tracking-tight">Compose {broadcast.name}</h1><p className="mt-2 text-sm text-slate-400">{editable ? 'Edit the message for this send and preview the exact output before you send it.' : scheduled ? 'This broadcast is scheduled. This is the message people will get.' : 'This broadcast has been sent. Its content is shown read-only.'}</p></div>
            <span className="rounded-full bg-white/10 px-3 py-1 text-xs uppercase tracking-wider text-slate-300">{broadcast.channel}</span>
        </div>

        {scheduled && <ScheduledPanel broadcast={broadcast} timezone={workspace.timezone} segment={broadcast.segment?.name} errors={pageErrors} busy={scheduling} onSchedule={setTime} onCancel={cancelSchedule} onSendNow={sendScheduledNow} />}
        {broadcast.schedule_error && <MissedSchedule broadcast={broadcast} />}

        <form onSubmit={save} className="mt-8">
            <MessageComposer
                key={active}
                channel={form.data.channel}
                name={form.data.name}
                onNameChange={editable ? (value) => form.setData('name', value) : undefined}
                nameLabel="Broadcast name"
                data={composerData}
                setField={setComposerField}
                errors={form.errors}
                defaultSettings={defaultSettings}
                initialPreview={preview}
                disabled={!editable}
                leading={<>{audience}<GoalPanel events={events} windows={goalWindows} eventId={form.data.goal_event_id} windowDays={form.data.goal_window_days} noGoal={form.data.no_goal} onChange={setGoal} onWindow={(days) => form.setData('goal_window_days', days)} error={form.errors.goal_event_id || form.errors.goal_window_days || form.errors.no_goal || goalError} editable={editable} />{(editable || scheduled) && <ForecastPanel forecast={forecast} channel={broadcast.channel} dirty={form.isDirty} />}<SendingPanel data={form.data} onChange={(patch) => form.setData({ ...form.data, ...patch })} errors={form.errors} goal={events.find((event) => event.id === form.data.goal_event_id) ?? null} timezone={workspace.timezone} editable={editable} /><AbTestPanel channel={broadcast.channel} variants={variants} metric={form.data.ab_metric} hasGoal={Boolean(form.data.goal_event_id)} goalWords={form.data.holdout_percent ? events.find((event) => event.id === form.data.goal_event_id)?.words : null} audience={planned} baselines={broadcast.baselines} active={active} setActive={setActive} editable={editable} errors={form.errors}
                    onChange={(next) => { form.setData('variants', next); if (active >= next.length) setActive(Math.max(0, next.length - 1)); }}
                    onMetricChange={(value) => form.setData('ab_metric', value)}
                    testPercent={form.data.ab_test_percent} winnerAfterHours={form.data.ab_winner_after_hours} steerEveryHours={form.data.steer_every_hours} audienceTotal={planned?.total ?? null}
                    onTestGroupChange={(percent, hours, steer = null) => form.setData({ ...form.data, ab_test_percent: percent, ab_winner_after_hours: hours, steer_every_hours: steer })} /></>}
                footer={({ previewError }) => editable ? <>
                    {broadcast.channel === 'email' && <TestSend broadcast={broadcast} variants={variants} active={active} disabled={form.processing || Boolean(previewError)} saveFirst={(then) => form.put(engagePath(`broadcasts/${broadcast.id}`), { preserveScroll: true, onSuccess: then })} />}
                    {!goalChosen && <p className="text-right text-xs text-amber-200">Choose a goal at the top before you send this.</p>}
                    {picking && <SchedulePicker initial={broadcast.schedule_error ? '' : broadcast.scheduled_at} timezone={workspace.timezone} note={scheduleText({ segment: broadcast.segment?.name, bestHour: form.data.best_hour })} error={pageErrors.scheduled_at} busy={form.processing || scheduling} disabled={Boolean(previewError) || !goalChosen} action="Save &amp; schedule" onSchedule={saveAndSchedule} onClose={() => setPicking(false)} />}
                    <FieldError message={form.errors.broadcast || goalError || sendError || Object.entries(form.errors).find(([field]) => field !== 'scheduled_at')?.[1] || previewError} />
                    <div className="flex flex-wrap justify-end gap-3">
                        <button type="submit" className={secondaryButtonClass} disabled={form.processing || Boolean(previewError)}>{form.processing ? 'Saving…' : 'Save draft'}</button>
                        {broadcast.can_schedule && !picking && <button type="button" onClick={() => setPicking(true)} className={secondaryButtonClass} disabled={form.processing || Boolean(previewError) || !goalChosen}>Send later</button>}
                        <button type="button" onClick={sendNow} className={buttonClass} disabled={form.processing || Boolean(previewError) || !goalChosen}>Save &amp; send now</button>
                    </div>
                </> : scheduled ? null : <div className="rounded-lg border border-white/10 bg-white/[0.03] p-4 text-sm text-slate-400">This broadcast is {broadcast.status}. <Link href={engagePath('broadcasts')} className="text-emerald-300 hover:text-emerald-200">Return to broadcasts</Link>.</div>}
            />
        </form>
    </Layout>;
}

const KEYS = ['A', 'B', 'C', 'D'];

function AbTestPanel({ channel, variants, metric, hasGoal, goalWords, audience, baselines, active, setActive, editable, errors, onChange, onMetricChange, testPercent, winnerAfterHours, steerEveryHours, audienceTotal, onTestGroupChange }) {
    const testing = variants.length >= 2;
    const total = variants.reduce((sum, variant) => sum + (Number(variant.weight) || 0), 0) || 1;
    const share = (variant) => Math.round(((Number(variant.weight) || 0) / total) * 100);
    const add = () => onChange(testing ? [...variants, { weight: 50, subject: null, preheader: null, body: null }] : [{ weight: 50 }, { weight: 50, subject: null, preheader: null, body: null }]);
    const remove = (index) => onChange(variants.filter((_, i) => i !== index));
    const setWeight = (index, weight) => onChange(variants.map((variant, i) => (i === index ? { ...variant, weight } : variant)));
    const variantError = Object.entries(errors).find(([field]) => field.startsWith('variants'))?.[1];
    const thing = channel === 'email' ? 'subject line' : channel === 'push' ? 'notification' : 'message';

    if (!testing) {
        if (!editable) return null;
        return <section className={panelClass}>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div><h2 className="text-lg font-semibold">A/B test</h2><p className="mt-1 text-sm text-slate-500">Not sure which {thing} will land? Send up to four versions, each to a share of this audience, and see which one people {channel === 'email' ? 'open' : 'tap'}.</p></div>
                <button type="button" className={secondaryButtonClass} onClick={add}>Test another version</button>
            </div>
        </section>;
    }

    return <section className={panelClass}>
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div><h2 className="text-lg font-semibold">A/B test</h2><p className="mt-1 text-sm text-slate-500">Each person gets one version. Pick a version to edit it below. Layout, brand and sender are shared by all of them.</p></div>
            <div className="flex items-end gap-4">
                <label className="text-xs font-medium uppercase tracking-wider text-slate-400">Leader is picked by<select className={`${inputClass} max-w-44`} value={metric} onChange={(e) => onMetricChange(e.target.value)}><option value="opened">Open rate</option>{(channel !== 'push' || metric === 'clicked') && <option value="clicked">Click rate</option>}<option value="converted" disabled={!hasGoal}>{hasGoal ? 'Goal conversions' : 'Goal conversions (set a goal)'}</option></select></label>
                {editable && <button type="button" onClick={() => onChange([])} className="pb-2 text-xs text-slate-500 hover:text-rose-300">Turn off test</button>}
            </div>
        </div>
        <div className="mt-5 grid gap-3 sm:grid-cols-2">
            {variants.map((variant, index) => <div key={KEYS[index]} className={`rounded-lg border p-3 ${index === active ? 'border-emerald-400/60 bg-emerald-400/5' : 'border-white/10 bg-slate-950/40'}`}>
                <div className="flex items-center justify-between gap-2">
                    <button type="button" onClick={() => setActive(index)} className="text-sm font-medium text-slate-100 hover:text-emerald-200" aria-pressed={index === active}>Version {KEYS[index]}{index === active && <span className="ml-2 rounded bg-emerald-400/15 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-200">editing</span>}</button>
                    {editable && index > 0 && variants.length > 2 && <button type="button" onClick={() => remove(index)} className="text-xs text-slate-500 hover:text-rose-300">Remove</button>}
                </div>
                <label className="mt-3 flex items-center gap-3 text-xs text-slate-400">Weight<input type="number" min="1" max="100" aria-label={`Weight for version ${KEYS[index]}`} className={`${inputClass} mt-0 w-20`} value={variant.weight ?? 50} onChange={(e) => setWeight(index, Number(e.target.value))} /><span>{share(variant)}% of the audience</span></label>
                {index > 0 && <p className="mt-2 text-[11px] text-slate-500">Starts as version A. Change only what you're testing.</p>}
            </div>)}
        </div>
        {metric === 'opened' && channel === 'email' && <p className="mt-4 rounded-lg border border-amber-400/20 bg-amber-400/5 p-3 text-xs leading-5 text-amber-100">Some mail apps open emails on their own. We leave those out where we can tell, but clicks or your goal will show you the real winner better.</p>}
        <GapHint variants={variants} metric={metric} audience={audience} baselines={baselines} testPercent={steerEveryHours ? null : testPercent} />
        {editable && variants.length < 4 && <button type="button" className={`${secondaryButtonClass} mt-4`} onClick={add}>Add version {KEYS[variants.length]}</button>}
        <TestGroupSettings versions={variants.length} percent={testPercent} hours={winnerAfterHours} steer={steerEveryHours} goalWords={goalWords} audienceTotal={audienceTotal} editable={editable} onChange={onTestGroupChange} />
        <FieldError message={variantError || errors.ab_test_percent || errors.ab_winner_after_hours || errors.steer_every_hours} />
    </section>;
}

// Test on a slice first, then send the winner to everyone else. The split
// mirrors BroadcastVariants::split(): at least one person per version, and
// a group that would cover everyone holds no one back.
// inputClass is full width; these sit inline with their labels.
const inlineInputClass = inputClass.replace('w-full', 'w-20');

function TestGroupSettings({ versions, percent, hours, steer, goalWords, audienceTotal, editable, onChange }) {
    const on = percent !== null && percent !== undefined;
    const testing = on ? Math.min(audienceTotal ?? 0, Math.max(versions, Math.round(((audienceTotal ?? 0) * Number(percent || 0)) / 100))) : 0;
    const waiting = Math.max(0, (audienceTotal ?? 0) - testing);
    const people = (n) => `${n.toLocaleString()} ${n === 1 ? 'person' : 'people'}`;
    const auto = hours !== null && hours !== undefined;
    const steering = steer !== null && steer !== undefined;
    const mode = steering ? 'steer' : auto ? 'auto' : 'manual';

    let summary = 'Everyone else waits for the winner.';
    if (audienceTotal) {
        summary = waiting > 0
            ? `${people(testing)} test the versions now. The other ${people(waiting)} ${steering ? 'get it in batches' : 'wait for the winner'}.`
            : `That covers all ${people(audienceTotal)}, so no one waits. Lower it to hold people back.`;
    }

    return <div className="mt-5 border-t border-white/10 pt-4">
        <label className="flex items-start gap-3">
            <input type="checkbox" className="mt-1 accent-emerald-400" disabled={!editable} checked={on} onChange={(e) => onChange(e.target.checked ? 20 : null, null)} />
            <span>
                <span className="text-sm font-medium text-slate-100">Test on part of the audience first</span>
                <span className="mt-0.5 block text-xs leading-5 text-slate-500">Try the versions on some of these people first, before the rest get it.</span>
            </span>
        </label>
        {on && <div className="ml-7 mt-3 space-y-3">
            <label className="flex flex-wrap items-center gap-3 text-xs text-slate-400">
                Test group
                <span className="flex items-center gap-1"><input type="number" min="1" max="99" aria-label="Test group, percent of the audience" disabled={!editable} className={`${inlineInputClass} mt-0`} value={percent} onChange={(e) => onChange(e.target.value === '' ? '' : Number(e.target.value), hours, steer)} />%</span>
                <span>{summary}</span>
            </label>
            <fieldset className="space-y-2 text-xs text-slate-400">
                <legend className="mb-1 text-slate-300">Then, for everyone else</legend>
                <label className="flex items-start gap-2"><input type="radio" name="winner-mode" className="mt-0.5 accent-emerald-400" disabled={!editable} checked={mode === 'manual'} onChange={() => onChange(percent, null, null)} /><span>I’ll check the report and pick the winner myself</span></label>
                <label className="flex flex-wrap items-center gap-2"><input type="radio" name="winner-mode" className="accent-emerald-400" disabled={!editable} checked={mode === 'auto'} onChange={() => onChange(percent, 4, null)} />Send the winner after
                    <input type="number" min="1" max="168" aria-label="Hours to wait before sending the winner" disabled={!editable || mode !== 'auto'} className={`${inlineInputClass} mt-0`} value={auto ? hours : 4} onChange={(e) => onChange(percent, e.target.value === '' ? '' : Number(e.target.value), null)} />
                    hours, if one has clearly won</label>
                <label className="flex flex-wrap items-center gap-2"><input type="radio" name="winner-mode" className="accent-emerald-400" disabled={!editable} checked={mode === 'steer'} onChange={() => onChange(percent, null, 6)} />Send it in batches, every
                    <input type="number" min="1" max="72" aria-label="Hours between each part of the send" disabled={!editable || mode !== 'steer'} className={`${inlineInputClass} mt-0`} value={steering ? steer : 6} onChange={(e) => onChange(percent, null, e.target.value === '' ? '' : Number(e.target.value))} />
                    hours</label>
            </fieldset>
            <p className="text-[11px] leading-5 text-slate-500">{{
                manual: 'The rest won’t get anything until you choose.',
                auto: 'If no version has clearly won by then, we won’t send anything. Open the report and choose one yourself.',
                steer: `We send it one batch at a time. Most people in each new batch get the version that’s doing better.${goalWords ? ` If we see that the people you left out ${goalWords.did} more often than the people who got the message, we’ll pause the broadcast and tell you.` : ''}`,
            }[mode]}</p>
        </div>}
    </div>;
}

const METRIC_NAMES = { opened: 'open rate', clicked: 'click rate', converted: 'goal conversion rate' };

// Batches keep testing until everyone has it, so there the whole audience counts.
// Before a send, how big a gap this audience can pick up: the smallest
// difference a test detects at 95% confidence and 80% power, from the
// workspace's own recent rate (or a typical one). It tells people when a
// test on a small list can only find a big difference.
function GapHint({ variants, metric, audience, baselines, testPercent }) {
    if (!audience || !baselines || metric === 'converted' || variants.length < 2) return null;
    const total = variants.reduce((sum, variant) => sum + (Number(variant.weight) || 0), 0) || 1;
    const smallest = Math.min(...variants.map((variant) => (Number(variant.weight) || 0) / total));
    // With a test group, only that share is split between the versions.
    const tested = testPercent ? Math.round((audience.sendable * Number(testPercent)) / 100) : audience.sendable;
    const perVersion = Math.floor(tested * smallest);
    const base = baselines[metric] ?? 0;
    if (perVersion < 1 || base <= 0) return null;
    const gap = Math.min(100, (1.96 + 0.84) * Math.sqrt((2 * base * (1 - base)) / perVersion) * 100);
    const name = METRIC_NAMES[metric];
    const basis = baselines.source === 'history' ? `Your recent ${name} is ${(base * 100).toFixed(1)}%` : `A typical ${name} is about ${(base * 100).toFixed(0)}%`;
    return <p className="mt-4 text-xs leading-5 text-slate-400">The smallest version reaches about {perVersion.toLocaleString()} {perVersion === 1 ? 'person' : 'people'}, so this test can reliably pick up a gap of {gap.toFixed(gap < 10 ? 1 : 0)} points in {name} or more. {basis}.{gap >= (base * 100) && ' On a list this size, only a big difference will show. A larger segment would tell you more.'}</p>;
}

function TestSend({ broadcast, variants, active, disabled, saveFirst }) {
    const [email, setEmail] = useState(() => window.localStorage?.getItem('te.testEmail') ?? '');
    const [version, setVersion] = useState(null);
    const [sending, setSending] = useState(false);
    const error = usePage().props.errors?.test || usePage().props.errors?.email;
    const testing = variants.length >= 2;
    const chosen = testing ? (version ?? KEYS[active] ?? 'A') : null;
    const send = () => {
        if (!email) return;
        window.localStorage?.setItem('te.testEmail', email);
        setSending(true);
        saveFirst(() => router.post(engagePath(`broadcasts/${broadcast.id}/test`), { email, variant: chosen }, { preserveScroll: true, onFinish: () => setSending(false) }));
    };
    return <div className="rounded-lg border border-white/10 bg-white/[0.03] p-4">
        <div className="text-sm font-medium text-slate-200">Send a test</div>
        <p className="mt-1 text-xs text-slate-500">See it in a real inbox before anyone else does. It saves your edits first, and the sample profile fills in the {'{{ person }}'} fields.</p>
        <div className="mt-3 flex flex-wrap items-end gap-3">
            <label className="block min-w-56 flex-1 text-xs font-medium uppercase tracking-wider text-slate-400">Send to<input type="email" className={inputClass} value={email} onChange={(e) => setEmail(e.target.value)} placeholder="you@example.com" /></label>
            {testing && <label className="block text-xs font-medium uppercase tracking-wider text-slate-400">Version<select className={inputClass} value={chosen} onChange={(e) => setVersion(e.target.value)}>{variants.map((_, index) => <option key={KEYS[index]} value={KEYS[index]}>Version {KEYS[index]}</option>)}</select></label>}
            <button type="button" className={secondaryButtonClass} disabled={disabled || sending || !email} onClick={send}>{sending ? 'Sending…' : 'Send test'}</button>
        </div>
        <FieldError message={error} />
    </div>;
}

function Detail({ label, value }) {
    return <div><dt className="text-xs font-medium uppercase tracking-wider text-slate-500">{label}</dt><dd className="mt-1 truncate text-sm text-slate-200">{value}</dd></div>;
}
