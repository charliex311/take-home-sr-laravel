const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

const units: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86_400],
    ['hour', 3_600],
    ['minute', 60],
    ['second', 1],
];

/** "3 minutes ago", "in 5 hours", "now". */
export function relativeTime(iso: string, now: number = Date.now()): string {
    const seconds = Math.round((new Date(iso).getTime() - now) / 1000);

    if (Math.abs(seconds) < 10) {
        return 'just now';
    }

    for (const [unit, size] of units) {
        if (Math.abs(seconds) >= size || unit === 'second') {
            return relative.format(Math.trunc(seconds / size), unit);
        }
    }

    return '';
}

/** "2026-11-30 10:00 UTC": days matter for billing, and billing days are UTC. */
export function utcLabel(iso: string): string {
    return `${new Date(iso).toISOString().slice(0, 16).replace('T', ' ')} UTC`;
}

/** Seconds between two timestamps, e.g. "18s" or "1m 12s". */
export function duration(fromIso: string, toIso: string): string {
    const total = Math.max(
        0,
        Math.round(
            (new Date(toIso).getTime() - new Date(fromIso).getTime()) / 1000,
        ),
    );

    return total < 60
        ? `${total}s`
        : `${Math.floor(total / 60)}m ${total % 60}s`;
}
