// Copy for the send confirmation. Lives in lib/ (not a page module) because
// both the Broadcasts index and the composer use it.
//
// The headline number is total - sendable — the only overlap-safe figure the
// server provides. no_destination and suppressed can overlap on the same
// person (an unsubscribed profile with no email), so they are rendered as
// qualifiers, never summed.
export function sendConfirmText(broadcast, verb = 'Send') {
    const audience = broadcast.audience;
    const segmentName = broadcast.segment?.name ?? 'selected';
    const versions = broadcast.variants?.length ?? broadcast.variants_count ?? 0;
    let split = '';
    if (versions >= 2) {
        split = broadcast.ab_test_percent
            ? `${versions} versions go to a ${broadcast.ab_test_percent}% test group first. ${broadcast.steer_every_hours ? `Everyone else gets it in batches, every ${count(broadcast.steer_every_hours, 'hour')}.` : 'Everyone else waits for the winner.'} `
            : `It goes out as ${versions} versions, each to its share of the audience. `;
    }
    const holdout = broadcast.holdout_percent ? `We'll leave out ${audience ? `about ${Math.max(1, Math.round(audience.sendable * broadcast.holdout_percent / 100)).toLocaleString()} of them` : `${broadcast.holdout_percent}%`} so you can compare. ` : '';
    const finality = holdout + split + (broadcast.best_hour
        ? "It goes out over the next 24 hours, at the time each person usually opens our messages. Once it has gone out, you can't take it back."
        : "Sending starts immediately and can't be undone.");

    if (!audience) {
        return `${verb} “${broadcast.name}” to the current ${segmentName} audience? ${finality}`;
    }

    if (audience.sendable === 0) {
        return `No one in ${segmentName} can receive this ${broadcast.channel} broadcast — `
            + `all ${audience.total} ${audience.total === 1 ? 'person is' : 'people are'} missing a destination or unsubscribed. Send anyway?`;
    }

    const skipped = audience.total - audience.sendable;
    let skippedSentence = '';
    if (skipped > 0) {
        const noun = broadcast.channel === 'sms' ? 'phone number' : broadcast.channel === 'push' ? 'push destination' : 'email address';
        const causes = [];
        if (audience.no_destination > 0) causes.push(`no ${noun}`);
        if (audience.suppressed > 0) causes.push('unsubscribed or suppressed');
        if (audience.unsubscribed_from_topic > 0) causes.push('opted out of this topic');
        skippedSentence = ` ${skipped} will be skipped (${causes.join(', ')}).`;
    }

    return `${verb} “${broadcast.name}” to ${audience.sendable.toLocaleString()} of the ${audience.total.toLocaleString()} people in ${segmentName}?${skippedSentence} ${finality}`;
}

// "Lagos time", from "Africa/Lagos".
export const placeTime = (timezone) => `${(timezone || 'UTC').split('/').pop().replace(/_/g, ' ')} time`;

// The time now on that clock, as a datetime-local field takes it.
export function nowIn(timezone) {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: timezone || 'UTC', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' })
        .formatToParts(new Date()).map(({ type, value }) => [type, value]));
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

export const missedText = (when) => `This was supposed to go out ${when}, but it didn’t`;

// Who a scheduled broadcast reaches, and when each of them gets it.
export function scheduleText({ segment, bestHour }) {
    return `It will go to everyone who is in ${segment ? `“${segment}”` : 'the segment'} at that time`
        + (bestHour ? ', but not all at once. Each person will get it within 24 hours after that, at the time they usually open our messages.' : '.');
}

const people = (n) => `${n.toLocaleString()} ${n === 1 ? 'person' : 'people'}`;

// What a pause is keeping back. `queued` is people it was still going out to;
// `held` is people an A/B test keeps for the winner.
export function pausedText({ queued, held = 0 }) {
    if (queued > 0) {
        return `${people(queued)} ${queued === 1 ? "hasn't" : "haven't"} got it yet, and they won't until you unpause it.`;
    }
    if (held > 0) {
        return `The other ${people(held)} won't get the winning version until you unpause this broadcast.`;
    }
    return 'Nothing else goes out until you unpause it.';
}

export function unpauseConfirmText({ name, queued, held = 0 }) {
    if (queued > 0) {
        return `Unpause “${name}”? It will go to the ${people(queued)} who ${queued === 1 ? "hasn't" : "haven't"} got it yet. Anyone who already got it won't get it again.`;
    }
    if (held > 0) {
        return `Unpause “${name}”? The other ${people(held)} will get the winning version once it is picked.`;
    }
    return `Unpause “${name}”?`;
}

export const count = (n, one, many = `${one}s`) => `${(n ?? 0).toLocaleString()} ${n === 1 ? one : many}`;
export const peopleText = people;

// An amount in the currency's smallest unit (kobo, cents), as people write it.
export function money(minor, currency = 'NGN') {
    const whole = Math.round(minor) % 100 === 0;
    return new Intl.NumberFormat('en-NG', { style: 'currency', currency, currencyDisplay: 'narrowSymbol', minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: whole ? 0 : 2 }).format(minor / 100);
}

export function howLong(seconds) {
    if (seconds < 90) return 'about a minute';
    if (seconds < 5400) return `${Math.round(seconds / 60)} minutes`;
    if (seconds < 172800) return count(Math.round(seconds / 3600), 'hour');
    return count(Math.round(seconds / 86400), 'day');
}

export const hourName = (hour) => `${hour % 12 === 0 ? 12 : hour % 12}${hour < 12 ? 'am' : 'pm'}`;

// Why a broadcast paused itself: what went wrong, then what to do about it.
export function brakeText(reason, goal = null) {
    const did = goal?.words?.did ?? 'did what you wanted';
    return {
        bounces: ['Too many emails were bouncing, so we paused it', 'More than 2% of these addresses don’t work. If we keep sending, Gmail and Yahoo may start putting all our emails in spam. Check where this list came from before you unpause it.'],
        complaints: ['People were marking this as spam, so we paused it', 'Gmail starts blocking a sender when 3 in every 1,000 people do this. Read the message again, and check that these people asked to hear from us.'],
        no_clicks: ['Nobody clicked anything, so we paused it', 'By now, some people should have clicked. The links may be broken. Send yourself a test and click every link.'],
        worse_than_nothing: ['This message may be discouraging people, so we paused it', `The people we left out ${did} more often than the people who got it. Read it again before you send it to anyone else.`],
    }[reason] ?? ['We paused this broadcast', 'Something looked wrong. Check the numbers below before you unpause it.'];
}

// What leaving people out told us. Null while there is nothing to say.
export function liftText(lift, words) {
    const goal = lift?.goal;
    if (!goal) return null;
    const { did, done } = words ?? { did: 'did it', done: 'done it' };
    const left = people(lift.people.holdout);
    if (goal.verdict === 'too_early') {
        return {
            title: lift.still_counting ? 'Too early to say if this message made a difference' : 'We can’t tell if this message made a difference',
            body: lift.still_counting
                ? `We left out ${left} to compare. Check again when more people have ${done}.`
                : `We left out ${left}, but too few people ${did} in the two groups to compare them. Leave out more people next time.`,
        };
    }
    if (goal.verdict === 'better') {
        return {
            title: `About ${people(goal.extra)} ${did} because of this message`,
            body: `It could be as few as ${goal.extra_low.toLocaleString()} or as many as ${goal.extra_high.toLocaleString()}. Everyone else who ${did} would have done it anyway.`,
        };
    }
    if (goal.verdict === 'worse') {
        return {
            title: `People who didn’t get this message ${did} more often than people who got it`,
            body: 'The message may have discouraged people. Find out why before you send something like it again.',
        };
    }
    return {
        title: 'We can’t say this message made a difference',
        body: 'The difference below could just be luck. To be sure, leave out more people next time.',
    };
}

export function forecastBasis(forecast) {
    const n = forecast.broadcasts;
    return {
        same_segment: `Based on the last ${count(n, 'broadcast')} to this segment.`,
        same_channel: `Based on your last ${count(n, 'broadcast')} on this channel.`,
        recent_messages: 'We don’t have many past broadcasts to check, so this is a rough guess.',
    }[forecast.based_on];
}

export function sendingTime(minutes) {
    if (minutes === null || minutes === undefined) return null;
    if (minutes <= 1) return 'about a minute';
    if (minutes < 90) return `about ${count(minutes, 'minute')}`;
    return `about ${count(Math.round(minutes / 60), 'hour')}`;
}
