import { Link, router } from '@inertiajs/react';
import Layout, { EmptyState, PageHeader, panelClass } from '../components/Layout';
import AnalyticsTabs, { RangePicker } from '../components/AnalyticsTabs';
import { FunnelBars, TrendChart } from '../components/Charts';
import { engagePath } from '../lib/engagePath';

export default function PushOpens({ workspace, days, ranges, tracking_since, tracking_started_in_window, totals, series, timing, ab_tests, pushes }) {
    const setRange = (value) => router.get(engagePath('analytics/push-opens'), { days: value }, { preserveState: true, preserveScroll: true, replace: true });
    const windowLabel = `the last ${days} days`;

    return (
        <Layout title="Push opens" workspace={workspace}>
            <PageHeader eyebrow="Insights" title="Push opens" description="Which pushes people open on their phone or in their browser, how soon they open them, and which A/B version gets opened more." action={<RangePicker ranges={ranges} days={days} onChange={setRange} />} />
            <AnalyticsTabs current="push" days={days} />

            {!tracking_since && <div className="mb-6"><EmptyState title="No push opens yet" description="Opens come from your app and your website: when someone taps a push on their phone, or clicks one in their browser, the push's message id comes back here. Nothing has come in yet, so every push below shows no opens." /></div>}
            {tracking_since && tracking_started_in_window && <p className="mb-6 rounded-xl border border-sky-400/20 bg-sky-400/5 px-4 py-3 text-sm leading-6 text-sky-100">
                Opens are counted from {formatDate(tracking_since)}, when your app started reporting taps. Pushes sent before then show no opens, so rates for {windowLabel} read low.
            </p>}

            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <CountStat label="Pushes sent" total={totals.sent} />
                <CountStat label="Opened" total={totals.opened} tone="emerald" />
                <RateStat label="Open rate" rate={totals.open_rate} />
                <div className={panelClass}>
                    <p className="text-xs font-medium uppercase tracking-wider text-slate-500">Typical time to open</p>
                    <p className="mt-3 text-3xl font-bold text-white">{formatMinutes(totals.median_minutes_to_open)}</p>
                    <p className="mt-1 text-xs text-slate-500">{totals.median_minutes_to_open === null ? 'Shows once pushes get opened' : 'Half of opens come sooner than this'}</p>
                </div>
            </div>

            <OpenedIn openedIn={totals.opened_in} />

            <div className="mt-6 grid gap-6 lg:grid-cols-3">
                <section className={`${panelClass} lg:col-span-2`}>
                    <h2 className="font-semibold">Sent and opened, day by day</h2>
                    <p className="mt-1 text-sm text-slate-500">Opens show on the day of the tap (UTC).</p>
                    <div className="mt-4"><TrendChart primary={series.sent} secondary={series.opened} primaryLabel="Sent" secondaryLabel="Opened" accent="#60a5fa" accentSecondary="#34d399" /></div>
                </section>
                <section className={panelClass}>
                    <h2 className="font-semibold">How soon people open</h2>
                    <p className="mt-1 text-sm leading-6 text-slate-500">Time from send to tap. Wait until most opens are in before you pick an A/B winner.</p>
                    <div className="mt-5"><FunnelBars stages={timing.map((bucket) => ({ stage: bucket.label, value: bucket.value, rate: bucket.share }))} /></div>
                </section>
            </div>

            <section className="mt-6">
                <h2 className="font-semibold">A/B tests</h2>
                <p className="mt-1 text-sm text-slate-500">Each version's open rate, out of pushes sent. A lead counts once the gap is big enough to trust.</p>
                {ab_tests.length === 0
                    ? <p className="mt-4 rounded-xl border border-dashed border-white/10 px-4 py-6 text-sm text-slate-500">No push A/B tests sent in {windowLabel}. Add versions to a push broadcast, or an A/B step to a journey, to compare them here.</p>
                    : <div className="mt-4 grid gap-4 lg:grid-cols-2">{ab_tests.map((test) => <AbTestCard key={test.key} test={test} days={days} />)}</div>}
            </section>

            <section className="mt-6 overflow-hidden rounded-2xl border border-white/[0.08] bg-white/[0.03] shadow-2xl shadow-black/10">
                <div className="p-6 pb-4"><h2 className="font-semibold">Every push</h2><p className="mt-1 text-sm text-slate-500">Pushes sent in {windowLabel}, most sent first.</p></div>
                {pushes.length === 0
                    ? <p className="px-6 pb-6 text-sm text-slate-500">No pushes went out in {windowLabel}.</p>
                    : <div className="overflow-x-auto"><table className="w-full min-w-[760px] text-left text-sm">
                        <thead className="border-y border-white/[0.07] bg-white/[0.02] text-xs uppercase tracking-wider text-slate-500"><tr>
                            <th className="px-6 py-3 font-medium">Push</th><th className="px-3 py-3 font-medium">From</th><th className="px-3 py-3 text-right font-medium">Sent</th><th className="px-3 py-3 text-right font-medium">Opened</th><th className="px-3 py-3 font-medium">Open rate</th><th className="px-3 py-3 text-right font-medium">Typical time to open</th><th className="px-6 py-3 text-right font-medium">Last sent</th>
                        </tr></thead>
                        <tbody className="divide-y divide-white/[0.05]">{pushes.map((push) => <tr key={push.key} className="align-top">
                            <td className="max-w-xs px-6 py-3">
                                {push.path ? <Link href={engagePath(push.path)} className="font-medium text-slate-100 hover:text-emerald-300">{push.name}</Link> : <span className="font-medium text-slate-300">{push.name}</span>}
                                {push.ab_test && <span className="ml-2 rounded bg-violet-400/15 px-1.5 py-0.5 text-[10px] font-semibold text-violet-200">A/B</span>}
                                {push.detail && <p className="mt-0.5 truncate text-xs text-slate-500" title={push.detail}>{push.detail}</p>}
                            </td>
                            <td className="px-3 py-3 capitalize text-slate-400">{push.source === 'other' ? '—' : push.source}</td>
                            <td className="px-3 py-3 text-right tabular-nums text-slate-300">{push.sent.toLocaleString()}</td>
                            <td className="px-3 py-3 text-right tabular-nums text-slate-300">{push.opened.toLocaleString()}</td>
                            <td className="px-3 py-3"><RateBar rate={push.open_rate} /></td>
                            <td className="px-3 py-3 text-right text-slate-400">{formatMinutes(push.median_minutes_to_open)}</td>
                            <td className="whitespace-nowrap px-6 py-3 text-right text-slate-500">{formatDate(push.last_sent_at)}</td>
                        </tr>)}</tbody>
                    </table></div>}
            </section>
        </Layout>
    );
}

function OpenedIn({ openedIn }) {
    const app = openedIn?.app ?? 0;
    const browser = openedIn?.browser ?? 0;
    const total = app + browser;
    // The two shares always add up to 100: the browser takes what the app leaves.
    const appShare = total > 0 ? Math.round((app / total) * 100) : 0;
    const browserShare = total > 0 ? 100 - appShare : 0;

    return <section className={`${panelClass} mt-6`}>
        <div className="flex flex-wrap items-baseline justify-between gap-2">
            <h2 className="font-semibold">Phone or browser</h2>
            <p className="text-sm text-slate-500">A push that reached both counts once, wherever it was opened first.</p>
        </div>
        {total === 0
            ? <p className="mt-4 text-sm text-slate-500">Shows once pushes get opened.</p>
            : <>
                <div className="mt-4 flex h-2.5 overflow-hidden rounded-full bg-white/10">
                    <div className="h-full bg-emerald-400" style={{ width: `${appShare}%` }} />
                    <div className="h-full bg-sky-400" style={{ width: `${browserShare}%` }} />
                </div>
                <div className="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-sm">
                    <span className="text-slate-300"><span className="mr-2 inline-block h-2 w-2 rounded-full bg-emerald-400" />Tapped in the app <span className="tabular-nums text-slate-100">{app.toLocaleString()}</span> <span className="text-slate-500">({appShare}%)</span></span>
                    <span className="text-slate-300"><span className="mr-2 inline-block h-2 w-2 rounded-full bg-sky-400" />Clicked in a browser <span className="tabular-nums text-slate-100">{browser.toLocaleString()}</span> <span className="text-slate-500">({browserShare}%)</span></span>
                </div>
            </>}
    </section>;
}

function AbTestCard({ test, days }) {
    const scope = test.scope === 'test_group' ? 'Test group, whole send' : test.scope === 'whole_send' ? 'Whole send' : `Sent in the last ${days} days`;
    return <div className={panelClass}>
        <div className="flex items-start justify-between gap-3">
            <div className="min-w-0">
                {test.path ? <Link href={engagePath(test.path)} className="font-semibold text-slate-100 hover:text-emerald-300">{test.name}</Link> : <span className="font-semibold">{test.name}</span>}
                <p className="mt-0.5 text-xs text-slate-500"><span className="capitalize">{test.source}</span> · {scope}</p>
            </div>
            <VerdictBadge test={test} />
        </div>
        <p className="mt-3 text-sm leading-6 text-slate-300">{verdictText(test)}</p>
        <div className="mt-4 space-y-3">{test.versions.map((version) => {
            const leading = test.leading === version.key;
            return <div key={version.key} className={`rounded-lg border p-3 ${leading ? 'border-emerald-400/50 bg-emerald-400/5' : 'border-white/10 bg-slate-950/40'}`}>
                <div className="flex items-center justify-between gap-3 text-sm">
                    <span className="min-w-0 truncate"><span className="font-medium">Version {version.key}</span>{leading && <span className="ml-2 rounded bg-emerald-400/15 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-200">leading</span>}</span>
                    <span className="shrink-0 tabular-nums text-slate-200">{version.open_rate === null ? '—' : `${version.open_rate}%`}</span>
                </div>
                {version.title && <p className="mt-1 truncate text-xs text-slate-400" title={version.title}>{version.title}</p>}
                <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-white/10"><div className="h-full rounded-full bg-emerald-400" style={{ width: `${Math.min(100, version.open_rate ?? 0)}%` }} /></div>
                <p className="mt-2 text-[11px] text-slate-500">{version.opened.toLocaleString()} opened of {version.sent.toLocaleString()} sent</p>
            </div>;
        })}</div>
    </div>;
}

function verdictText(test) {
    const lead = test.leading ? `Version ${test.leading} gets opened more` : null;
    if (test.verdict === 'clear' && lead) return `${lead}, and the gap is big enough to trust (${test.confidence}% confidence).`;
    if (test.verdict === 'not_clear' && lead) return `${lead}, but the gap could still be chance (${test.confidence}% confidence). Give it more time, or treat the versions as about even.`;
    if (test.verdict === 'too_early') return `${lead ? `${lead} so far, but it's` : "It's"} too early to call. Each version needs at least 30 sends, and some opens, before the gap means much.`;
    return 'The versions are level so far.';
}

function VerdictBadge({ test }) {
    const styles = { clear: 'bg-emerald-400/10 text-emerald-300', not_clear: 'bg-amber-400/10 text-amber-200', too_early: 'bg-slate-400/10 text-slate-300' };
    const labels = { clear: 'Clear winner', not_clear: 'Not clear yet', too_early: 'Too early' };
    return <span className={`shrink-0 rounded-full px-2 py-0.5 text-xs ${styles[test.verdict] ?? styles.too_early}`}>{labels[test.verdict] ?? 'Too early'}</span>;
}

function RateBar({ rate }) {
    return <div className="flex items-center gap-2">
        <div className="h-1.5 w-20 overflow-hidden rounded-full bg-white/10"><div className="h-full rounded-full bg-emerald-400" style={{ width: `${Math.min(100, rate ?? 0)}%` }} /></div>
        <span className="tabular-nums text-slate-300">{rate === null ? '—' : `${rate}%`}</span>
    </div>;
}

function CountStat({ label, total, tone }) {
    const delta = total.delta;
    const deltaColor = delta === 0 ? 'text-slate-500' : delta > 0 ? 'text-emerald-400' : 'text-rose-400';
    return <div className={panelClass}>
        <p className="text-xs font-medium uppercase tracking-wider text-slate-500">{label}</p>
        <p className={`mt-3 text-3xl font-bold ${tone === 'emerald' ? 'text-emerald-300' : 'text-white'}`}>{total.current.toLocaleString()}</p>
        <p className={`mt-1 text-xs ${deltaColor}`}>{delta > 0 ? '↑' : delta < 0 ? '↓' : '·'} {Math.abs(delta)}% vs prior period</p>
    </div>;
}

function RateStat({ label, rate }) {
    const delta = rate.delta;
    const deltaColor = !delta ? 'text-slate-500' : delta > 0 ? 'text-emerald-400' : 'text-rose-400';
    return <div className={panelClass}>
        <p className="text-xs font-medium uppercase tracking-wider text-slate-500">{label}</p>
        <p className="mt-3 text-3xl font-bold text-white">{rate.current === null ? '—' : `${rate.current}%`}</p>
        <p className={`mt-1 text-xs ${deltaColor}`}>{delta === null ? 'Nothing to compare with yet' : `${delta > 0 ? '↑' : delta < 0 ? '↓' : '·'} ${Math.abs(delta)} points vs prior period`}</p>
    </div>;
}

function formatMinutes(minutes) {
    if (minutes === null || minutes === undefined) return '—';
    if (minutes < 1) return 'Under a minute';
    if (minutes < 60) return `${minutes} min`;
    if (minutes < 1440) {
        const hours = Math.floor(minutes / 60);
        const rest = minutes % 60;
        return rest ? `${hours} h ${rest} min` : `${hours} h`;
    }
    const daysCount = Math.round(minutes / 1440);
    return `${daysCount} ${daysCount === 1 ? 'day' : 'days'}`;
}

function formatDate(iso) {
    return iso ? new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '—';
}
