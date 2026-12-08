import { CalendarDays, ChevronLeft, ChevronRight, X } from 'lucide-react';
import type { KeyboardEvent } from 'react';
import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';

/** A day as the server sends and takes it: "2026-12-08". */
type Day = string;

type Parts = { y: number; m: number; d: number };

const LOCALE = 'en-GB';

const parse = (day: Day | null | undefined): Parts | null => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day ?? '');

    return match
        ? { y: Number(match[1]), m: Number(match[2]) - 1, d: Number(match[3]) }
        : null;
};

// Dates are worked out in UTC so a day never shifts with the browser's zone.
const toDate = ({ y, m, d }: Parts): Date => new Date(Date.UTC(y, m, d));

const key = (date: Date): Day => date.toISOString().slice(0, 10);

const addDays = (day: Day, days: number): Day => {
    const date = toDate(parse(day) as Parts);
    date.setUTCDate(date.getUTCDate() + days);

    return key(date);
};

const addMonths = (day: Day, months: number): Day => {
    const { y, m, d } = parse(day) as Parts;
    const last = new Date(Date.UTC(y, m + months + 1, 0)).getUTCDate();

    return key(new Date(Date.UTC(y, m + months, Math.min(d, last))));
};

const today = (): Day => {
    const now = new Date();

    return key(new Date(Date.UTC(now.getFullYear(), now.getMonth(), now.getDate())));
};

const format = (day: Day, options: Intl.DateTimeFormatOptions): string =>
    new Intl.DateTimeFormat(LOCALE, { ...options, timeZone: 'UTC' }).format(
        toDate(parse(day) as Parts),
    );

/** Monday first, as calendars in Zimbabwe are printed. */
const WEEKDAYS = Array.from({ length: 7 }, (_, i) =>
    format(key(new Date(Date.UTC(2024, 0, 1 + i))), { weekday: 'short' }).slice(
        0,
        2,
    ),
);

/**
 * The days shown for a month: six weeks from the Monday on or before the
 * first, so the grid never changes height.
 */
const monthGrid = (month: Day): Day[] => {
    const { y, m } = parse(month) as Parts;
    const first = new Date(Date.UTC(y, m, 1));
    const start = key(first);
    const offset = (first.getUTCDay() + 6) % 7;

    return Array.from({ length: 42 }, (_, i) => addDays(start, i - offset));
};

/**
 * A date field with a calendar, in Sneat's style (ADR 0024): the field
 * shows the date in words ("8 Dec 2026"); the calendar opens below it with
 * the month, arrows to move, today ringed and the chosen day filled, and
 * Today and Clear. Days outside `min` and `max` cannot be chosen. Values
 * are "YYYY-MM-DD" strings, or null for none.
 *
 * Keyboard: arrows move a day or a week, PageUp and PageDown a month, Home
 * and End the week, Enter chooses, Escape closes.
 */
export function DatePicker({
    id,
    value,
    onChange,
    min,
    max,
    placeholder,
    clearable = true,
    invalid = false,
    className,
    test,
}: {
    id?: string;
    value: Day | null;
    onChange: (value: Day | null) => void;
    min?: Day | null;
    max?: Day | null;
    placeholder?: string;
    clearable?: boolean;
    invalid?: boolean;
    className?: string;
    test?: string;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [above, setAbove] = useState(false);
    const [alignEnd, setAlignEnd] = useState(false);
    const [focused, setFocused] = useState<Day>(value ?? today());
    const wrapper = useRef<HTMLDivElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const grid = useRef<HTMLDivElement>(null);
    const titleId = useId();

    const allowed = (day: Day): boolean =>
        (!min || day >= min) && (!max || day <= max);

    const close = (refocus: boolean): void => {
        setOpen(false);

        if (refocus) {
            trigger.current?.focus();
        }
    };

    const choose = (day: Day | null): void => {
        if (day !== null && !allowed(day)) {
            return;
        }

        onChange(day);
        close(true);
    };

    // A click anywhere else closes the calendar.
    useEffect(() => {
        if (!open) {
            return;
        }

        const onPointer = (event: PointerEvent): void => {
            if (!wrapper.current?.contains(event.target as Node)) {
                close(false);
            }
        };

        document.addEventListener('pointerdown', onPointer);

        return () => document.removeEventListener('pointerdown', onPointer);
    }, [open]);

    // Opens below the field, or above it when there is no room below.
    useLayoutEffect(() => {
        if (open && trigger.current) {
            const rect = trigger.current.getBoundingClientRect();
            setAbove(
                window.innerHeight - rect.bottom < 380 && rect.top > 380,
            );
            // 19rem wide: line up with the field's right edge near the screen's.
            setAlignEnd(rect.left + 320 > window.innerWidth);
        }
    }, [open]);

    // Keyboard focus follows the focused day.
    useEffect(() => {
        if (open) {
            grid.current
                ?.querySelector<HTMLButtonElement>(`[data-day="${focused}"]`)
                ?.focus();
        }
    }, [open, focused]);

    const toggle = (): void => {
        if (!open) {
            setFocused(value ?? (allowed(today()) ? today() : (min ?? max ?? today())));
        }

        setOpen(!open);
    };

    const onGridKey = (event: KeyboardEvent<HTMLDivElement>): void => {
        const weekday = (toDate(parse(focused) as Parts).getUTCDay() + 6) % 7;
        const moves: Record<string, () => Day> = {
            ArrowLeft: () => addDays(focused, -1),
            ArrowRight: () => addDays(focused, 1),
            ArrowUp: () => addDays(focused, -7),
            ArrowDown: () => addDays(focused, 7),
            PageUp: () => addMonths(focused, -1),
            PageDown: () => addMonths(focused, 1),
            Home: () => addDays(focused, -weekday),
            End: () => addDays(focused, 6 - weekday),
        };

        if (moves[event.key]) {
            event.preventDefault();
            setFocused(moves[event.key]());
        } else if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            choose(focused);
        }
    };

    const onPanelKey = (event: KeyboardEvent<HTMLDivElement>): void => {
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            close(true);
        }
    };

    const month = `${focused.slice(0, 7)}-01`;
    const now = today();

    return (
        <div ref={wrapper} className={cn('relative w-full', className)}>
            <button
                ref={trigger}
                id={id}
                type="button"
                onClick={toggle}
                aria-haspopup="dialog"
                aria-expanded={open}
                aria-invalid={invalid || undefined}
                data-test={test}
                className={cn(
                    'flex h-[2.375rem] w-full items-center gap-2.5 rounded-md border border-input bg-transparent pr-9 pl-3.5 text-left text-base transition-[border-color,box-shadow] outline-none hover:border-muted-foreground/60 md:text-[0.9375rem]',
                    'focus-visible:border-primary focus-visible:ring-[3px] focus-visible:ring-primary/20',
                    'aria-invalid:border-destructive',
                    open && 'border-primary ring-[3px] ring-primary/20',
                )}
            >
                <CalendarDays
                    aria-hidden="true"
                    className={cn(
                        'size-[1.125rem] shrink-0 text-muted-foreground',
                        open && 'text-primary',
                    )}
                />
                <span className={cn('truncate', !value && 'text-muted-foreground')}>
                    {value && parse(value)
                        ? format(value, {
                              day: 'numeric',
                              month: 'short',
                              year: 'numeric',
                          })
                        : (placeholder ?? t('backoffice.date_picker.placeholder'))}
                </span>
            </button>
            {clearable && value && (
                <button
                    type="button"
                    onClick={() => onChange(null)}
                    className="absolute top-1/2 right-2 flex size-6 -translate-y-1/2 items-center justify-center rounded text-muted-foreground hover:bg-muted hover:text-foreground"
                    aria-label={t('backoffice.date_picker.clear')}
                >
                    <X className="size-4" />
                </button>
            )}

            {open && (
                <div
                    role="dialog"
                    aria-modal="false"
                    aria-labelledby={titleId}
                    onKeyDown={onPanelKey}
                    className={cn(
                        'absolute z-50 w-[19rem] rounded-lg border bg-popover p-3 text-popover-foreground shadow-popover',
                        alignEnd ? 'right-0' : 'left-0',
                        above ? 'bottom-full mb-2' : 'top-full mt-2',
                    )}
                    data-test="date-picker"
                >
                    <div className="mb-2 flex items-center justify-between">
                        <button
                            type="button"
                            onClick={() => setFocused(addMonths(focused, -1))}
                            className="flex size-8 items-center justify-center rounded-md hover:bg-primary/16 hover:text-primary"
                            aria-label={t('backoffice.date_picker.previous')}
                        >
                            <ChevronLeft className="size-4" />
                        </button>
                        <span
                            id={titleId}
                            className="text-[0.9375rem] font-medium"
                            aria-live="polite"
                        >
                            {format(month, { month: 'long', year: 'numeric' })}
                        </span>
                        <button
                            type="button"
                            onClick={() => setFocused(addMonths(focused, 1))}
                            className="flex size-8 items-center justify-center rounded-md hover:bg-primary/16 hover:text-primary"
                            aria-label={t('backoffice.date_picker.next')}
                        >
                            <ChevronRight className="size-4" />
                        </button>
                    </div>

                    <div
                        ref={grid}
                        role="grid"
                        aria-labelledby={titleId}
                        onKeyDown={onGridKey}
                        className="grid grid-cols-7 gap-y-1 text-center"
                    >
                        {WEEKDAYS.map((day) => (
                            <span
                                key={day}
                                role="columnheader"
                                className="pb-1 text-[0.75rem] font-medium text-muted-foreground"
                            >
                                {day}
                            </span>
                        ))}
                        {monthGrid(month).map((day) => {
                            const inMonth = day.slice(0, 7) === month.slice(0, 7);
                            const chosen = day === value;
                            const enabled = allowed(day);

                            return (
                                <button
                                    key={day}
                                    type="button"
                                    role="gridcell"
                                    data-day={day}
                                    tabIndex={day === focused ? 0 : -1}
                                    disabled={!enabled}
                                    aria-selected={chosen}
                                    aria-current={day === now ? 'date' : undefined}
                                    aria-label={format(day, {
                                        weekday: 'long',
                                        day: 'numeric',
                                        month: 'long',
                                        year: 'numeric',
                                    })}
                                    onClick={() => choose(day)}
                                    onFocus={() => setFocused(day)}
                                    className={cn(
                                        'mx-auto flex size-9 items-center justify-center rounded-full text-[0.875rem] tabular-nums transition-colors outline-none',
                                        'hover:bg-primary/16 hover:text-primary focus-visible:ring-2 focus-visible:ring-primary',
                                        !inMonth && 'text-muted-foreground/60',
                                        day === now && !chosen && 'ring-1 ring-primary text-primary',
                                        chosen &&
                                            'bg-primary font-medium text-primary-foreground shadow-[var(--primary-shadow)] hover:bg-primary hover:text-primary-foreground',
                                        !enabled &&
                                            'cursor-not-allowed opacity-35 hover:bg-transparent hover:text-inherit',
                                    )}
                                >
                                    {Number(day.slice(8))}
                                </button>
                            );
                        })}
                    </div>

                    <div className="mt-3 flex items-center justify-between border-t pt-3">
                        <button
                            type="button"
                            onClick={() => choose(now)}
                            disabled={!allowed(now)}
                            className="rounded-md px-2.5 py-1 text-[0.875rem] font-medium text-primary hover:bg-primary/16 disabled:opacity-40"
                        >
                            {t('backoffice.date_picker.today')}
                        </button>
                        {clearable && (
                            <button
                                type="button"
                                onClick={() => choose(null)}
                                className="rounded-md px-2.5 py-1 text-[0.875rem] text-muted-foreground hover:bg-muted hover:text-foreground"
                            >
                                {t('backoffice.date_picker.clear')}
                            </button>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
