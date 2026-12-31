import { useState } from 'react';
import { FieldError, buttonClass, inputClass, panelClass, secondaryButtonClass } from './Layout';
import { missedText, nowIn, placeTime, scheduleText } from '../lib/broadcastCopy';

/** Choose the day and time. Used to schedule a draft and to move one that is waiting. */
export function SchedulePicker({ initial = '', timezone, note, error, busy, disabled, action, onSchedule, onClose }) {
    const [at, setAt] = useState(initial ?? '');
    return <div className="rounded-lg border border-white/10 bg-white/[0.03] p-4">
        <label className="block text-sm font-medium text-slate-100" htmlFor="scheduled-at">When should it go out?</label>
        {note && <p className="mt-1 text-xs leading-5 text-slate-400">{note}</p>}
        <div className="mt-3 flex flex-wrap items-center gap-3">
            {/* Its own form, which doesn’t exist: a time that has passed must not stop "Save draft". */}
            <input id="scheduled-at" form="scheduled-at-only" type="datetime-local" autoFocus className={`${inputClass.replace('w-full', 'w-60')} mt-0 [color-scheme:dark]`} min={nowIn(timezone)} value={at} onChange={(event) => setAt(event.target.value)} />
            <span className="text-xs text-slate-400">{placeTime(timezone)}</span>
        </div>
        <FieldError message={error} />
        <div className="mt-4 flex flex-wrap gap-3">
            <button type="button" className={buttonClass} disabled={busy || disabled || !at} onClick={() => onSchedule(at)}>{busy ? 'Saving…' : action}</button>
            <button type="button" className={secondaryButtonClass} onClick={onClose}>Close</button>
        </div>
    </div>;
}

/** What a scheduled broadcast shows in place of the send buttons, and where its time is changed. */
export function ScheduledPanel({ broadcast, timezone, segment, errors, busy, onSchedule, onCancel, onSendNow }) {
    const [moving, setMoving] = useState(false);
    return <section className={`${panelClass} mt-8 border-sky-400/30`}>
        <h2 className="text-lg font-semibold">This will go out {broadcast.scheduled_for}</h2>
        <p className="mt-1 text-sm leading-6 text-slate-400">That’s {placeTime(timezone)}. {scheduleText({ segment, bestHour: broadcast.best_hour })} To change the message, cancel the schedule first.</p>
        {moving
            ? <div className="mt-5"><SchedulePicker initial={broadcast.scheduled_at} timezone={timezone} error={errors.scheduled_at} busy={busy} action="Change time" onSchedule={(at) => onSchedule(at, () => setMoving(false))} onClose={() => setMoving(false)} /></div>
            : <div className="mt-5 flex flex-wrap gap-3">
                <button type="button" className={secondaryButtonClass} disabled={busy} onClick={() => setMoving(true)}>Change time</button>
                <button type="button" className={secondaryButtonClass} disabled={busy} onClick={onSendNow}>Send now</button>
                <button type="button" className={`${secondaryButtonClass} text-rose-200`} disabled={busy} onClick={onCancel}>Cancel schedule</button>
            </div>}
        <FieldError message={errors.broadcast || errors.goal} />
    </section>;
}

/** A scheduled send that didn't happen. The broadcast is a draft again. */
export function MissedSchedule({ broadcast }) {
    return <section role="alert" className="mt-8 rounded-xl border border-amber-400/30 bg-amber-400/8 px-4 py-3 text-sm text-amber-100">
        <p className="font-semibold text-amber-200">{missedText(broadcast.scheduled_for)}</p>
        <p className="mt-1.5 leading-relaxed text-amber-100/90">{broadcast.schedule_error}</p>
    </section>;
}
