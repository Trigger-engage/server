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
            ? `${versions} versions go to a ${broadcast.ab_test_percent}% test group first. Everyone else waits for the winner. `
            : `It goes out as ${versions} versions, each to its share of the audience. `;
    }
    const finality = split + "Sending starts immediately and can't be undone.";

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

    return `${verb} “${broadcast.name}” to ${audience.sendable} of ${audience.total} people in ${segmentName}?${skippedSentence} ${finality}`;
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
