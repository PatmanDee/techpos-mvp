/**
 * Dates for display. Licence days are plain calendar days ("2026-12-31",
 * Harare), so they are shown as that day wherever the browser is.
 */
export function formatDay(day: string): string {
    const [year, month, date] = day.split('-').map(Number);

    return new Date(year, month - 1, date).toLocaleDateString(undefined, {
        dateStyle: 'medium',
    });
}

/** A moment (ISO 8601) in the browser's time zone. */
export function formatMoment(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
}

/**
 * A moment (ISO 8601) in Harare time, where the shops are: exchange rates
 * are scheduled in Harare time (ADR 0018), whatever the browser's zone.
 */
export function formatHarare(iso: string): string {
    return new Date(iso).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Africa/Harare',
    });
}

/** The Harare day of a moment (ISO 8601): when a shop's day it happened on. */
export function formatHarareDay(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, {
        dateStyle: 'medium',
        timeZone: 'Africa/Harare',
    });
}
