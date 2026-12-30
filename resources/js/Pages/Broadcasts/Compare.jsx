import { Deferred, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import Layout, { EmptyState, PageHeader, inputClass, panelClass } from '../../components/Layout';
import { count, money } from '../../lib/broadcastCopy';
import { engagePath } from '../../lib/engagePath';

const CHANNELS = { email: 'Email', sms: 'SMS', push: 'Push' };

export default function Compare({ workspace, filters, segments, league }) {
    const change = (patch) => {
        const next = Object.fromEntries(Object.entries({ ...filters, ...patch }).filter(([, value]) => value));
        router.get(engagePath('broadcasts/compare'), next, { preserveScroll: true, preserveState: true });
    };

    return <Layout title="Compare broadcasts" workspace={workspace}>
        <Link href={engagePath('broadcasts')} className="text-xs text-slate-400 hover:text-slate-200">← Back to broadcasts</Link>
        <div className="mt-2"><PageHeader eyebrow="Campaigns" title="Compare broadcasts" description="See which of your messages people responded to, and what the good ones have in common." /></div>
        <div className="flex flex-wrap gap-3">
            <label className="text-xs text-slate-400">Channel<select className={`${inputClass} min-w-36`} value={filters.channel ?? ''} onChange={(e) => change({ channel: e.target.value })}><option value="">All channels</option>{Object.entries(CHANNELS).map(([key, name]) => <option key={key} value={key}>{name}</option>)}</select></label>
            <label className="text-xs text-slate-400">Sent to<select className={`${inputClass} min-w-48`} value={filters.segment ?? ''} onChange={(e) => change({ segment: e.target.value })}><option value="">Every segment</option>{segments.map((segment) => <option key={segment.id} value={segment.id}>{segment.name}</option>)}</select></label>
        </div>
        <Deferred data="league" fallback={<section className={`${panelClass} mt-6`} aria-busy="true"><p className="text-sm text-slate-400">Checking how each broadcast did…</p></section>}>
            <League league={league} />
        </Deferred>
    </Layout>;
}

function League({ league }) {
    if (league.broadcasts.length === 0) {
        return <section className={`${panelClass} mt-6`}><EmptyState title="Nothing to compare yet" description="After you send a broadcast, you’ll see how it did here." /></section>;
    }
    return <>
        <Lessons lessons={league.lessons} compared={league.compared} />
        {league.tests.length > 0 && <Tests tests={league.tests} />}
        <Table broadcasts={league.broadcasts} />
    </>;
}

function lessonText({ channel, kind, value, rate, rest_rate: rest }) {
    const what = {
        sender: [`When the message is from “${value}”`, 'When it’s from somebody else'],
        time: [`When we send in the ${{ morning: 'morning (5am to 11am)', afternoon: 'afternoon (12pm to 4pm)', evening: 'evening (5pm to 10pm)' }[value]}`, 'At other times'],
        weekend: ['When we send at the weekend', 'On weekdays'],
        subject: { question: ['When the subject is a question', 'When it’s not a question'], name: ['When the subject has the person’s name', 'When it doesn’t have it'], number: ['When the subject has a number in it', 'When it doesn’t have one'], short: ['When the subject is short', 'When it’s longer'] }[value],
    }[kind];
    return `${what[0]}, ${rate}% of people click. ${what[1]}, ${rest}% click.`;
}

function Lessons({ lessons, compared }) {
    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">What the best ones have in common</h2>
        {lessons.length === 0
            ? <p className="mt-2 text-sm leading-6 text-slate-400">{compared < 6
                ? `You have ${count(compared, 'broadcast')} we can learn from. We need at least 6, each sent to 50 people or more.`
                : 'Nothing stands out yet. Your broadcasts are all doing about the same, no matter who sends them or what time.'}</p>
            : <ul className="mt-4 space-y-3">{lessons.map((lesson) => <li key={`${lesson.channel}-${lesson.kind}-${lesson.value}`} className="flex items-start gap-3 text-sm leading-6 text-slate-200">
                <span className={`mt-0.5 shrink-0 rounded-full px-2 py-0.5 text-xs ${lesson.better ? 'bg-emerald-400/10 text-emerald-300' : 'bg-amber-400/10 text-amber-200'}`}>{lesson.better ? 'Better' : 'Worse'}</span>
                <span>{lessonText(lesson)} <span className="text-xs text-slate-400">This is from {count(lesson.broadcasts, 'broadcast')}</span></span>
            </li>)}</ul>}
        {lessons.length > 1 && <p className="mt-4 text-xs leading-5 text-slate-400">If one person always sends in the evening, we can’t tell if people click because of who sent it or because of the time. Run an A/B test to be sure.</p>}
    </section>;
}

function Tests({ tests }) {
    const verb = { opened: 'opened', clicked: 'clicked', converted: 'reached the goal' };
    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">A/B tests with a clear winner</h2>
        <div className="mt-4 grid gap-4 lg:grid-cols-2">{tests.map((test) => <div key={test.id} className="rounded-lg border border-white/10 bg-slate-950/40 p-4 text-sm">
            <Link href={engagePath(`broadcasts/${test.id}`)} className="text-xs text-slate-400 hover:text-slate-200">{test.name}</Link>
            <p className="mt-2 text-slate-100">{test.won.subject ?? `Version ${test.won.key}`} <span className="text-emerald-300">{test.won.rate}% {verb[test.metric]}</span></p>
            <p className="mt-1 text-slate-400">{test.lost.subject ?? `Version ${test.lost.key}`} <span>{test.lost.rate}%</span></p>
        </div>)}</div>
    </section>;
}

const COLUMNS = [
    { key: 'sent', label: 'Sent' },
    { key: 'open', label: 'Opened', value: (stats) => stats.real_open_rate ?? stats.open_rate, percent: true },
    { key: 'click_rate', label: 'Clicked', percent: true },
    { key: 'conversion_rate', label: 'Reached the goal', percent: true, needsGoal: true },
    { key: 'money', label: 'Money that came in', money: true },
    // Fewer is better.
    { key: 'unsubscribe_rate', label: 'Unsubscribed', percent: true, lowest: true },
];

function BroadcastName({ broadcast }) {
    return <>
        <Link href={engagePath(`broadcasts/${broadcast.id}`)} className="font-medium text-slate-100 hover:text-emerald-300">{broadcast.name}</Link>
        <span className="mt-0.5 block text-xs text-slate-400">{[CHANNELS[broadcast.channel], broadcast.segment?.name, broadcast.started_at && new Date(broadcast.started_at).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })].filter(Boolean).join(' · ')}</span>
    </>;
}

function Table({ broadcasts }) {
    const [sort, setSort] = useState('click_rate');
    const read = (broadcast, column) => {
        if (column.needsGoal && !broadcast.goal) return null;
        return column.value ? column.value(broadcast.stats) : (broadcast.stats[column.key] ?? null);
    };
    const by = COLUMNS.find((column) => column.key === sort);
    const worst = by.lowest ? Infinity : -1;
    const rows = [...broadcasts].sort((a, b) => {
        const [x, y] = [read(a, by) ?? worst, read(b, by) ?? worst];
        return x === y ? 0 : (by.lowest ? x > y : x < y) ? 1 : -1;
    });
    const show = (broadcast, column) => {
        const value = read(broadcast, column);
        if (value === null) return <span className="text-slate-500">–</span>;
        if (column.money) return value > 0 ? money(value, broadcast.stats.money_currency ?? 'NGN') : <span className="text-slate-500">–</span>;
        return column.percent ? `${value}%` : value.toLocaleString();
    };

    return <section className={`${panelClass} mt-6`}>
        <h2 className="font-semibold">Every broadcast</h2>
        <p className="mt-1 text-xs text-slate-400"><span className="hidden md:inline">Click the top of any column to see the best ones first. </span>For older emails, we also counted the ones the mail app opened by itself, so compare clicks when you can.</p>
        <label className="mt-4 block text-xs text-slate-400 md:hidden">Show the best ones first by<select className={`${inputClass} mt-1`} value={sort} onChange={(event) => setSort(event.target.value)}>{COLUMNS.map((column) => <option key={column.key} value={column.key}>{column.label}</option>)}</select></label>
        {/* Seven columns don't fit a phone, so there each broadcast lists its own numbers. */}
        <ul className="mt-4 divide-y divide-white/[0.07] md:hidden">{rows.map((broadcast) => <li key={broadcast.id} className="py-4">
            <BroadcastName broadcast={broadcast} />
            <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-xs">{COLUMNS.map((column) => <div key={column.key} className="flex items-baseline justify-between gap-2">
                <dt className={sort === column.key ? 'text-emerald-300' : 'text-slate-400'}>{column.label}</dt>
                <dd className="tabular-nums text-slate-200">{show(broadcast, column)}</dd>
            </div>)}</dl>
        </li>)}</ul>
        <div className="mt-4 hidden overflow-x-auto md:block"><table className="w-full min-w-[52rem] text-left text-sm">
            <thead><tr className="text-xs text-slate-400"><th className="pb-3 pr-4 font-medium">Broadcast</th>{COLUMNS.map((column) => <th key={column.key} aria-sort={sort === column.key ? (column.lowest ? 'ascending' : 'descending') : undefined} className="pb-3 pl-4 text-right font-medium"><button type="button" onClick={() => setSort(column.key)} className={sort === column.key ? 'text-emerald-300' : 'hover:text-slate-200'}>{column.label}{sort === column.key && (column.lowest ? ' ↑' : ' ↓')}</button></th>)}</tr></thead>
            <tbody className="divide-y divide-white/[0.07]">{rows.map((broadcast) => <tr key={broadcast.id}>
                <td className="max-w-xs py-3 pr-4">
                    <BroadcastName broadcast={broadcast} />
                </td>
                {COLUMNS.map((column) => <td key={column.key} className="py-3 pl-4 text-right tabular-nums text-slate-200">{show(broadcast, column)}</td>)}
            </tr>)}</tbody>
        </table></div>
    </section>;
}
