import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Layout, { FieldError, StatusBadge, buttonClass, inputClass, panelClass, secondaryButtonClass } from '../../components/Layout';
import MessageComposer from '../../components/MessageComposer';
import SubscriptionTopicField from '../../components/SubscriptionTopicField';
import { engagePath } from '../../lib/engagePath';
import { sendConfirmText } from '../../lib/broadcastCopy';

export default function EditBroadcast({ workspace, broadcast, preview, defaultSettings, topics = [] }) {
    const editable = broadcast.editable;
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
        ab_metric: broadcast.ab_metric ?? (broadcast.channel === 'email' ? 'opened' : 'clicked'),
        ab_test_percent: broadcast.ab_test_percent ?? null,
        ab_winner_after_hours: broadcast.ab_winner_after_hours ?? null,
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

    const sendNow = () => {
        if (!window.confirm(sendConfirmText({ ...broadcast, name: form.data.name, variants, ab_test_percent: form.data.ab_test_percent }, 'Save your edits and send'))) return;
        form.put(engagePath(`broadcasts/${broadcast.id}`), {
            preserveScroll: true,
            onSuccess: () => router.post(engagePath(`broadcasts/${broadcast.id}/send`)),
        });
    };

    const audience = <section className={panelClass}>
        <div className="flex items-center justify-between gap-3"><h2 className="text-lg font-semibold">Audience &amp; delivery</h2><StatusBadge status={broadcast.status} /></div>
        <dl className="mt-4 grid gap-4 sm:grid-cols-3">
            <Detail label="Segment" value={broadcast.segment?.name ?? '—'} />
            <Detail label="Delivery channel" value={broadcast.delivery_channel ? `${broadcast.delivery_channel.name} · ${broadcast.delivery_channel.driver}` : '—'} />
            <Detail label="From template" value={broadcast.template?.name ?? '—'} />
        </dl>
        <div className="mt-5"><SubscriptionTopicField topics={topics} value={form.data.subscription_topic_id} onChange={(value) => form.setData('subscription_topic_id', value)} error={form.errors.subscription_topic_id} disabled={!editable} /></div>
        <p className="mt-4 text-xs text-slate-500">Content below started as a copy of the template. Edits here only affect this broadcast — the template stays untouched.</p>
        {broadcast.status !== 'draft' && <Link href={engagePath(`broadcasts/${broadcast.id}`)} className="mt-3 inline-block text-xs font-medium text-emerald-300 hover:text-emerald-200">View delivery report →</Link>}
    </section>;

    return <Layout title={`Broadcast · ${broadcast.name}`} workspace={workspace}>
        <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div><Link href={engagePath('broadcasts')} className="text-sm text-slate-400 hover:text-white">← Back to broadcasts</Link><h1 className="mt-4 text-3xl font-bold tracking-tight">Compose {broadcast.name}</h1><p className="mt-2 text-sm text-slate-400">{editable ? 'Edit the message for this send and preview the exact output before you send it.' : 'This broadcast has been sent. Its content is shown read-only.'}</p></div>
            <span className="rounded-full bg-white/10 px-3 py-1 text-xs uppercase tracking-wider text-slate-300">{broadcast.channel}</span>
        </div>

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
                leading={<>{audience}<AbTestPanel channel={broadcast.channel} variants={variants} metric={form.data.ab_metric} active={active} setActive={setActive} editable={editable} errors={form.errors}
                    onChange={(next) => { form.setData('variants', next); if (active >= next.length) setActive(Math.max(0, next.length - 1)); }}
                    onMetricChange={(value) => form.setData('ab_metric', value)}
                    testPercent={form.data.ab_test_percent} winnerAfterHours={form.data.ab_winner_after_hours} audienceTotal={broadcast.audience?.total ?? null}
                    onTestGroupChange={(percent, hours) => form.setData({ ...form.data, ab_test_percent: percent, ab_winner_after_hours: hours })} /></>}
                footer={({ previewError }) => editable ? <>
                    <FieldError message={form.errors.broadcast || Object.values(form.errors)[0] || previewError} />
                    <div className="flex flex-wrap justify-end gap-3">
                        <button type="submit" className={secondaryButtonClass} disabled={form.processing || Boolean(previewError)}>{form.processing ? 'Saving…' : 'Save draft'}</button>
                        <button type="button" onClick={sendNow} className={buttonClass} disabled={form.processing || Boolean(previewError)}>Save &amp; send now</button>
                    </div>
                </> : <div className="rounded-lg border border-white/10 bg-white/[0.03] p-4 text-sm text-slate-400">This broadcast is {broadcast.status}. <Link href={engagePath('broadcasts')} className="text-emerald-300 hover:text-emerald-200">Return to broadcasts</Link>.</div>}
            />
        </form>
    </Layout>;
}

const KEYS = ['A', 'B', 'C', 'D'];

function AbTestPanel({ channel, variants, metric, active, setActive, editable, errors, onChange, onMetricChange, testPercent, winnerAfterHours, audienceTotal, onTestGroupChange }) {
    const testing = variants.length >= 2;
    const total = variants.reduce((sum, variant) => sum + (Number(variant.weight) || 0), 0) || 1;
    const share = (variant) => Math.round(((Number(variant.weight) || 0) / total) * 100);
    const add = () => onChange(testing ? [...variants, { weight: 50, subject: null, preheader: null, body: null }] : [{ weight: 50 }, { weight: 50, subject: null, preheader: null, body: null }]);
    const remove = (index) => onChange(variants.filter((_, i) => i !== index));
    const setWeight = (index, weight) => onChange(variants.map((variant, i) => (i === index ? { ...variant, weight } : variant)));
    const variantError = Object.entries(errors).find(([field]) => field.startsWith('variants'))?.[1];
    const thing = channel === 'email' ? 'subject line' : 'message';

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
                <label className="text-xs font-medium uppercase tracking-wider text-slate-400">Leader is picked by<select className={`${inputClass} max-w-44`} value={metric} onChange={(e) => onMetricChange(e.target.value)}><option value="opened">Open rate</option><option value="clicked">Click rate</option></select></label>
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
        {editable && variants.length < 4 && <button type="button" className={`${secondaryButtonClass} mt-4`} onClick={add}>Add version {KEYS[variants.length]}</button>}
        <TestGroupSettings channel={channel} versions={variants.length} percent={testPercent} hours={winnerAfterHours} audienceTotal={audienceTotal} editable={editable} onChange={onTestGroupChange} />
        <FieldError message={variantError || errors.ab_test_percent || errors.ab_winner_after_hours} />
    </section>;
}

// Test on a slice first, then send the winner to everyone else. The split
// mirrors BroadcastVariants::split(): at least one person per version, and
// a group that would cover everyone holds no one back.
// inputClass is full width; these sit inline with their labels.
const inlineInputClass = inputClass.replace('w-full', 'w-20');

function TestGroupSettings({ channel, versions, percent, hours, audienceTotal, editable, onChange }) {
    const on = percent !== null && percent !== undefined;
    const testing = on ? Math.min(audienceTotal ?? 0, Math.max(versions, Math.round(((audienceTotal ?? 0) * Number(percent || 0)) / 100))) : 0;
    const waiting = Math.max(0, (audienceTotal ?? 0) - testing);
    const people = (n) => `${n.toLocaleString()} ${n === 1 ? 'person' : 'people'}`;
    const auto = hours !== null && hours !== undefined;

    let summary = 'Everyone else waits for the winner.';
    if (audienceTotal) {
        summary = waiting > 0
            ? `${people(testing)} test the versions now. The other ${people(waiting)} wait for the winner.`
            : `That covers the whole audience of ${people(audienceTotal)}, so no one waits. Lower it to hold people back.`;
    }

    return <div className="mt-5 border-t border-white/10 pt-4">
        <label className="flex items-start gap-3">
            <input type="checkbox" className="mt-1 accent-emerald-400" disabled={!editable} checked={on} onChange={(e) => onChange(e.target.checked ? 20 : null, null)} />
            <span>
                <span className="text-sm font-medium text-slate-100">Test on part of the audience first</span>
                <span className="mt-0.5 block text-xs leading-5 text-slate-500">Send the versions to a slice of this audience. When you can see which one people {channel === 'email' ? 'open' : 'tap'}, send it to everyone else.</span>
            </span>
        </label>
        {on && <div className="ml-7 mt-3 space-y-3">
            <label className="flex flex-wrap items-center gap-3 text-xs text-slate-400">
                Test group
                <span className="flex items-center gap-1"><input type="number" min="1" max="99" aria-label="Test group, percent of the audience" disabled={!editable} className={`${inlineInputClass} mt-0`} value={percent} onChange={(e) => onChange(e.target.value === '' ? '' : Number(e.target.value), hours)} />%</span>
                <span>{summary}</span>
            </label>
            <label className="flex flex-wrap items-center gap-2 text-xs text-slate-400">
                <input type="checkbox" className="accent-emerald-400" disabled={!editable} checked={auto} onChange={(e) => onChange(percent, e.target.checked ? 4 : null)} />
                Send the leader automatically after
                <input type="number" min="1" max="168" aria-label="Hours to wait before sending the leader" disabled={!editable || !auto} className={`${inlineInputClass} mt-0`} value={auto ? hours : 4} onChange={(e) => onChange(percent, e.target.value === '' ? '' : Number(e.target.value))} />
                hours
            </label>
            <p className="text-[11px] leading-5 text-slate-500">{auto
                ? 'If no version is ahead by then, nothing goes out on its own. You pick the winner on the delivery report.'
                : 'You pick the winner on the delivery report, whenever you are ready.'}</p>
        </div>}
    </div>;
}

function Detail({ label, value }) {
    return <div><dt className="text-xs font-medium uppercase tracking-wider text-slate-500">{label}</dt><dd className="mt-1 truncate text-sm text-slate-200">{value}</dd></div>;
}
