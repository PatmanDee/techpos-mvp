import { ExchangeRates } from './exchange-rates';

/**
 * Which dated exchange rate a till uses at a moment (CUR-02, ADR 0018,
 * ADR 0025; mirrors App\Domain\Currency\CurrentRates, cases in
 * test-vectors/rates-in-force.json):
 *
 * - for each currency the business accepts besides its base, the newest row
 *   whose start has passed; of two rows for the same time, the one saved
 *   last (highest seq);
 * - the till's shop's own row wins over the business's, unless the shop's
 *   newest row has no rate, which hands the shop back to the business rate;
 * - another shop's rows are never used.
 *
 * Rates scheduled ahead are synced too, so a till offline switches on time.
 */
export type RateRow = {
    storeId: string | null;
    currency: string;
    /** Decimal text per 1 base unit; null only on a shop row. */
    rate: string | null;
    /** An ISO time with its zone, as PostgreSQL sends it. */
    effectiveAt: string;
    seq: number;
};

export function ratesInForce(input: {
    base: string;
    currencies: readonly string[];
    storeId: string | null;
    at: string | Date;
    rows: readonly RateRow[];
}): ExchangeRates {
    const at =
        input.at instanceof Date ? input.at.getTime() : instant(input.at);
    const rates: Record<string, string> = {};

    for (const currency of input.currencies) {
        if (currency === input.base) {
            continue;
        }

        const own =
            input.storeId === null
                ? null
                : newest(input.rows, input.storeId, currency, at);
        const row =
            own?.rate != null ? own : newest(input.rows, null, currency, at);

        if (row?.rate != null) {
            rates[currency] = stripped(row.rate);
        }
    }

    return ExchangeRates.of(input.base, rates);
}

function newest(
    rows: readonly RateRow[],
    storeId: string | null,
    currency: string,
    at: number,
): RateRow | null {
    let best: { row: RateRow; time: number } | null = null;

    for (const row of rows) {
        if (row.storeId !== storeId || row.currency !== currency) {
            continue;
        }

        const time = instant(row.effectiveAt);

        if (
            time <= at &&
            (best === null ||
                time > best.time ||
                (time === best.time && row.seq > best.row.seq))
        ) {
            best = { row, time };
        }
    }

    return best?.row ?? null;
}

/** "40.125000" -> "40.125", "40.000000" -> "40", as the server reads it. */
function stripped(rate: string): string {
    return rate.includes('.') ? rate.replace(/\.?0+$/, '') : rate;
}

const ISO =
    /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,9}))?)?(Z|[+-]\d{2}(?::?\d{2})?)$/;

/**
 * Milliseconds since 1970 for an ISO time with a zone ("Z", "+02",
 * "+02:00"), in either of the shapes PostgreSQL and PowerSync send. Does not
 * rely on Date.parse, which differs between JavaScript engines.
 */
export function instant(text: string): number {
    const match = ISO.exec(text.trim());

    if (match === null) {
        throw new RangeError(`[${text}] is not a time with a zone.`);
    }

    const [, y, mo, d, h, mi, s = '0', fraction = '0', zone = 'Z'] = match;
    const utc = Date.UTC(
        Number(y),
        Number(mo) - 1,
        Number(d),
        Number(h),
        Number(mi),
        Number(s),
        Number(fraction.padEnd(3, '0').slice(0, 3)),
    );

    if (zone === 'Z') {
        return utc;
    }

    const sign = zone.startsWith('-') ? -1 : 1;
    const digits = zone.slice(1).replace(':', '');
    const offset =
        Number(digits.slice(0, 2)) * 60 + Number(digits.slice(2, 4) || '0');

    return utc - sign * offset * 60_000;
}
