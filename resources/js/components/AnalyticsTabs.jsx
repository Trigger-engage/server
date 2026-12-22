import { Link } from '@inertiajs/react';
import { engagePath } from '../lib/engagePath';

const TABS = [
    { key: 'overview', label: 'Overview', path: 'analytics' },
    { key: 'push', label: 'Push opens', path: 'analytics/push-opens' },
];

/** The Analytics pages, side by side. Keeps the chosen range when switching. */
export default function AnalyticsTabs({ current, days }) {
    return <nav aria-label="Analytics reports" className="mb-6 flex gap-1 border-b border-white/[0.07]">
        {TABS.map((tab) => <Link key={tab.key} href={engagePath(tab.path)} data={days ? { days } : {}} preserveScroll aria-current={current === tab.key ? 'page' : undefined}
            className={`-mb-px border-b-2 px-3 py-2 text-sm font-medium transition ${current === tab.key ? 'border-emerald-400 text-emerald-300' : 'border-transparent text-slate-400 hover:text-slate-200'}`}>{tab.label}</Link>)}
    </nav>;
}

/** The 7d / 14d / 30d / 90d switch both Analytics pages share. */
export function RangePicker({ ranges, days, onChange }) {
    return <div className="inline-flex rounded-lg border border-white/10 bg-white/[0.03] p-1">
        {ranges.map((range) => <button key={range} type="button" onClick={() => onChange(range)} className={`rounded-md px-3 py-1.5 text-xs font-medium transition ${days === range ? 'bg-emerald-400 text-slate-950' : 'text-slate-400 hover:text-slate-200'}`}>{range}d</button>)}
    </div>;
}
