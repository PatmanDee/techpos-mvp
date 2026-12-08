import { Clock } from 'lucide-react';
import { DatePicker } from '@/components/ui/date-picker';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';

/** "2026-12-08T14:30", as `datetime-local` sent it; '' for none. */
type DateTime = string;

const HOURS = Array.from({ length: 24 }, (_, h) => String(h).padStart(2, '0'));
const MINUTES = Array.from({ length: 12 }, (_, i) =>
    String(i * 5).padStart(2, '0'),
);

const pad = (n: number): string => String(n).padStart(2, '0');

const localDay = (date: Date): string =>
    `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;

/**
 * The time a newly chosen day starts at: the next whole hour when the day
 * is today (a time already past would start at once), else 08:00, when most
 * shops open.
 */
const defaultTime = (day: string): string => {
    const now = new Date();

    if (day !== localDay(now)) {
        return '08:00';
    }

    return now.getHours() >= 23 ? '23:55' : `${pad(now.getHours() + 1)}:00`;
};

/**
 * ADR 0024: a date and time field for things that start later (exchange
 * rates, payment method prices and fees). Our calendar for the day, then
 * hour and minute menus (every 5 minutes; a stored time off that step is
 * kept). The value keeps the browser's `datetime-local` shape, so the
 * server reads it as before (Harare time). Days before `min` cannot be
 * chosen.
 */
export function DateTimePicker({
    id,
    value,
    onChange,
    min,
    invalid = false,
    className,
    test,
}: {
    id?: string;
    value: DateTime;
    onChange: (value: DateTime) => void;
    /** The first day that may be chosen, "YYYY-MM-DD". */
    min?: string | null;
    invalid?: boolean;
    className?: string;
    test?: string;
}) {
    const { t } = useTrans();
    const match = /^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})/.exec(value);
    const day = match?.[1] ?? null;
    const hour = match?.[2] ?? null;
    const minute = match?.[3] ?? null;
    const minutes =
        minute !== null && !MINUTES.includes(minute)
            ? [...MINUTES, minute].sort()
            : MINUTES;

    const setDay = (next: string | null): void => {
        if (next === null) {
            onChange('');

            return;
        }

        onChange(
            `${next}T${hour !== null && minute !== null ? `${hour}:${minute}` : defaultTime(next)}`,
        );
    };

    const setTime = (h: string, m: string): void => {
        if (day !== null) {
            onChange(`${day}T${h}:${m}`);
        }
    };

    return (
        <div
            className={cn('flex flex-wrap items-center gap-2', className)}
            data-test={test}
        >
            <DatePicker
                id={id}
                value={day}
                onChange={setDay}
                min={min}
                invalid={invalid}
                className="min-w-40 flex-1"
            />
            <div
                role="group"
                aria-label={t('backoffice.date_picker.time')}
                className={cn(
                    'flex items-center gap-1',
                    day === null && 'opacity-60',
                )}
            >
                <Clock
                    aria-hidden="true"
                    className="mr-1 size-[1.125rem] text-muted-foreground"
                />
                <Select
                    value={hour ?? undefined}
                    onValueChange={(h) => setTime(h, minute ?? '00')}
                    disabled={day === null}
                >
                    <SelectTrigger
                        className="w-[4.5rem] tabular-nums"
                        aria-label={t('backoffice.date_picker.hour')}
                        aria-invalid={invalid || undefined}
                    >
                        <SelectValue placeholder="--" />
                    </SelectTrigger>
                    <SelectContent className="max-h-64">
                        {HOURS.map((h) => (
                            <SelectItem
                                key={h}
                                value={h}
                                className="tabular-nums"
                            >
                                {h}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <span aria-hidden="true" className="text-muted-foreground">
                    :
                </span>
                <Select
                    value={minute ?? undefined}
                    onValueChange={(m) => setTime(hour ?? '08', m)}
                    disabled={day === null}
                >
                    <SelectTrigger
                        className="w-[4.5rem] tabular-nums"
                        aria-label={t('backoffice.date_picker.minute')}
                        aria-invalid={invalid || undefined}
                    >
                        <SelectValue placeholder="--" />
                    </SelectTrigger>
                    <SelectContent className="max-h-64">
                        {minutes.map((m) => (
                            <SelectItem
                                key={m}
                                value={m}
                                className="tabular-nums"
                            >
                                {m}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </div>
        </div>
    );
}

/** Today in the browser, "YYYY-MM-DD", for `min`. */
export function todayDay(): string {
    return localDay(new Date());
}
