import { exact, minus, plus, zero, type Money } from './money';
import { Ratio } from './ratio';
import { toMinor } from './rounding';

/**
 * Refunds against a stored sale (RET-01, RET-06, ADR 0026). Mirrors
 * App\Domain\Money\Refund\Refund; both pass test-vectors/refunds.json and
 * refund-limits.json.
 */

export type RefundProblem =
    | 'over_refunded'
    | 'invalid_quantity'
    | 'unknown_line';

export class RefundRefused extends Error {
    override name = 'RefundRefused';

    constructor(
        readonly problem: RefundProblem,
        message: string,
    ) {
        super(message);
    }
}

/** A line of the original sale as stored. Adjustments are never picked. */
export type RefundableLine = {
    readonly id: string;
    /** A method surcharge or method discount line. */
    readonly adjustment: boolean;
    /** Decimal string, e.g. "2.000". */
    readonly quantity: string;
    readonly total: Money;
    readonly tax: Money;
};

/** What a refund gives back for one line; an adjustment's quantity is "0". */
export type RefundedLine = {
    readonly id: string;
    readonly quantity: string;
    readonly total: Money;
    readonly tax: Money;
};

export type RefundTotals = {
    readonly lines: readonly RefundedLine[];
    readonly total: Money;
    readonly tax: Money;
};

/**
 * What a refund of chosen quantities gives back. Each line's total and VAT
 * are shared by cumulative quantity, rounded half up once, so partial
 * refunds add up to the line exactly. Surcharge and method-discount lines
 * come back in proportion to the goods refunded by the same rule; when the
 * goods cost nothing, with the last of them.
 *
 * @param refunded Quantities refunded before, by line id.
 * @param refund Quantities to refund now, by line id.
 */
export function refundLines(
    currency: string,
    lines: readonly RefundableLine[],
    refunded: Readonly<Record<string, string>>,
    refund: Readonly<Record<string, string>>,
): RefundTotals {
    const picked = Object.entries(refund);

    if (picked.length === 0) {
        throw new RefundRefused(
            'invalid_quantity',
            'Pick at least one line to refund.',
        );
    }

    const byId = new Map(lines.map((line) => [line.id, line]));
    const now = new Map<string, Ratio>();

    for (const [id, text] of picked) {
        const line = byId.get(id);

        if (line === undefined || line.adjustment) {
            throw new RefundRefused(
                'unknown_line',
                `[${id}] is not a line that can be refunded.`,
            );
        }

        const quantity = Ratio.of(text);

        if (!quantity.isPositive()) {
            throw new RefundRefused(
                'invalid_quantity',
                'A refunded quantity must be more than zero.',
            );
        }

        if (before(refunded, id).plus(quantity).compare(line.quantity) > 0) {
            throw new RefundRefused(
                'over_refunded',
                `More of [${id}] than is left to refund.`,
            );
        }

        now.set(id, quantity);
    }

    let goods = zero(currency);
    let goodsBefore = zero(currency);
    let goodsAfter = zero(currency);
    let allBack = true;

    for (const line of lines) {
        if (line.adjustment) {
            continue;
        }

        const was = before(refunded, line.id);
        const after = was.plus(now.get(line.id) ?? 0);
        const of = Ratio.of(line.quantity);
        goods = plus(goods, line.total);
        goodsBefore = plus(goodsBefore, share(line.total, was, of));
        goodsAfter = plus(goodsAfter, share(line.total, after, of));
        allBack = allBack && after.compare(of) === 0;
    }

    const result: RefundedLine[] = [];

    for (const line of lines) {
        if (!line.adjustment) {
            const quantity = now.get(line.id);

            if (quantity !== undefined) {
                const was = before(refunded, line.id);
                result.push(
                    part(
                        line,
                        decimal(refund[line.id] ?? '0'),
                        was,
                        was.plus(quantity),
                        Ratio.of(line.quantity),
                    ),
                );
            }

            continue;
        }

        const adjustment =
            goods.minor === 0
                ? part(
                      line,
                      '0',
                      Ratio.zero(),
                      Ratio.of(allBack ? 1 : 0),
                      Ratio.of(1),
                  )
                : part(
                      line,
                      '0',
                      Ratio.of(goodsBefore.minor),
                      Ratio.of(goodsAfter.minor),
                      Ratio.of(goods.minor),
                  );

        if (adjustment.total.minor !== 0 || adjustment.tax.minor !== 0) {
            result.push(adjustment);
        }
    }

    return {
        lines: result,
        total: result.reduce((t, l) => plus(t, l.total), zero(currency)),
        tax: result.reduce((t, l) => plus(t, l.tax), zero(currency)),
    };
}

/**
 * Whether a refund is within a role's limit (RET-06, EMP-05). The limit is
 * in the base currency; the refund is taken there at the sale's stored rate
 * (sale currency per base unit) and compared exactly. Null means no limit.
 */
export function refundWithinLimit(
    refund: Money,
    rate: string,
    limit: Money | null,
): boolean {
    if (limit === null) {
        return true;
    }

    return exact(refund).dividedBy(rate).compare(exact(limit)) <= 0;
}

function before(refunded: Readonly<Record<string, string>>, id: string): Ratio {
    return Ratio.of(refunded[id] ?? '0');
}

function part(
    line: RefundableLine,
    quantity: string,
    was: Ratio,
    after: Ratio,
    of: Ratio,
): RefundedLine {
    return {
        id: line.id,
        quantity,
        total: minus(share(line.total, after, of), share(line.total, was, of)),
        tax: minus(share(line.tax, after, of), share(line.tax, was, of)),
    };
}

/** amount x (part / whole), rounded half up once. Nothing of nothing. */
function share(amount: Money, portion: Ratio, whole: Ratio): Money {
    if (portion.compare(0) === 0) {
        return zero(amount.currency);
    }

    return toMinor(
        exact(amount).times(portion.dividedBy(whole)),
        amount.currency,
    );
}

/** A decimal string without trailing zeros: "0.500" -> "0.5", "2.000" -> "2". */
function decimal(text: string): string {
    return text.includes('.') ? text.replace(/\.?0+$/, '') : text;
}
