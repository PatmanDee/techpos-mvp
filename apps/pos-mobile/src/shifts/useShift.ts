import type { Money } from '@pos/core';
import { useMemo } from 'react';
import { useApp } from '../app-state';
import { useRows } from '../db/hooks';
import { TILL_EXPENSES, TILL_SHIFTS } from '../sync/connector';
import {
    cashCurrencies,
    expectedOf,
    type CashCurrency,
    type CurrencyRow,
} from './shift';
import {
    FLOAT_LINES,
    OPEN_SHIFT,
    SHIFT_MOVEMENTS,
    shiftMovementParams,
    type CountLineRow,
} from './sql';

export type OpenShift = {
    id: string;
    openedAt: string;
    openedBy: string | null;
};

export type ShiftState = {
    /** The TillShifts flag (ADR 0034), from GET /api/v1/device. */
    on: boolean;
    /** The TillExpenses flag (SHF-03, ADR 0035). */
    expenses: boolean;
    /** This till's open shift; null with none. */
    shift: OpenShift | null;
    /** The currencies counted, with their notes and coins. */
    currencies: CashCurrency[];
    /** What should be in the drawer now, per currency; empty with no shift. */
    expected: Money[];
};

/**
 * SHF-01 to SHF-05, ADR 0034: this till's open shift and the cash that
 * should be in its drawer, worked out offline from the rows on the phone
 * (the server works it out again and never takes the till's figure).
 */
export function useShift(): ShiftState {
    const { db, session } = useApp();
    const deviceId = session?.device.id ?? '';
    const flags = useRows<{ id: string }>(
        db,
        "SELECT id FROM device_settings WHERE id IN (?, ?) AND value = '1'",
        [TILL_SHIFTS, TILL_EXPENSES],
    );
    const [open] = useRows<{
        id: string;
        device_created_at: string;
        opened_by_membership_id: string | null;
    }>(db, OPEN_SHIFT, [deviceId]);
    const shiftId = open?.id ?? '';
    const currencyRows = useRows<CurrencyRow>(
        db,
        'SELECT currency, smallest_cash_minor, cash_denominations, variance_threshold_minor, archived_at, position FROM business_currencies',
    );
    const float = useRows<CountLineRow>(db, FLOAT_LINES, [shiftId]);
    const movements = useRows<{ currency: string; amount_minor: number }>(
        db,
        SHIFT_MOVEMENTS,
        shiftMovementParams(shiftId),
    );

    return useMemo(
        () => ({
            on: flags.some((flag) => flag.id === TILL_SHIFTS),
            expenses: flags.some((flag) => flag.id === TILL_EXPENSES),
            shift:
                open === undefined
                    ? null
                    : {
                          id: open.id,
                          openedAt: open.device_created_at,
                          openedBy: open.opened_by_membership_id,
                      },
            currencies: cashCurrencies(currencyRows),
            expected: open === undefined ? [] : expectedOf(float, movements),
        }),
        [flags, open, currencyRows, float, movements],
    );
}
