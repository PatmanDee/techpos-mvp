import { instant } from '@pos/core';
import { t } from './i18n';

/**
 * Times as people read them, in the phone's own time zone (ADR 0025
 * section 8): "Today, 14:02", "Yesterday, 09:15", "Mon 7 Dec, 16:40".
 * Never an ISO string on screen.
 */
export function when(time: string | Date, now: Date = new Date()): string {
    const date = typeof time === 'string' ? new Date(instant(time)) : time;
    const clock = `${pad(date.getHours())}:${pad(date.getMinutes())}`;
    const days = dayNumber(now) - dayNumber(date);

    if (days === 0) {
        return t('when.today', { time: clock });
    }

    if (days === 1) {
        return t('when.yesterday', { time: clock });
    }

    return t('when.other', {
        weekday: t(`weekday.${date.getDay()}` as never),
        day: date.getDate(),
        month: t(`month.${date.getMonth()}` as never),
        time: clock,
    });
}

/** The heading for a day's sales: "Today", "Yesterday", "Mon 7 Dec". */
export function dayLabel(time: string | Date, now: Date = new Date()): string {
    const date = typeof time === 'string' ? new Date(instant(time)) : time;
    const days = dayNumber(now) - dayNumber(date);

    if (days === 0) {
        return t('day.today');
    }

    if (days === 1) {
        return t('day.yesterday');
    }

    return t('day.other', {
        weekday: t(`weekday.${date.getDay()}` as never),
        day: date.getDate(),
        month: t(`month.${date.getMonth()}` as never),
    });
}

/** The day a time falls on locally, for grouping ("Today", "Yesterday"). */
export function dayKey(time: string | Date): string {
    const date = typeof time === 'string' ? new Date(instant(time)) : time;

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** Local calendar days since 1970, ignoring daylight saving shifts. */
function dayNumber(date: Date): number {
    return Math.floor(
        Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()) /
            86_400_000,
    );
}

function pad(n: number): string {
    return String(n).padStart(2, '0');
}
