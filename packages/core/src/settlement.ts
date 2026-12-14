import type { ExchangeRates } from './exchange-rates';
import {
    compare,
    exact,
    minus,
    money,
    MoneyRuleViolation,
    plus,
    format,
    zero,
    type Money,
} from './money';
import { Ratio } from './ratio';
import { toIncrement, toMinor, type RoundingDirection } from './rounding';

/**
 * Paying for one sale and giving change (POS-08, CUR-06 to CUR-09,
 * PAY-01 to PAY-12, ADR 0002, ADR 0009). Mirrors
 * App\Domain\Money\Settlement\{Settlement, Payout}.
 */

/** `exchange`: credit from goods returned in an exchange (RET-04, ADR 0026 part 9). */
export type TenderKind =
    | 'cash'
    | 'electronic'
    | 'wallet'
    | 'account'
    | 'exchange';
/** `exchange`: a refund put on the new sale of an exchange (RET-04). */
/** How money goes back: change (cash or wallet only) or a refund; account is CRD-03, ADR 0033. */
export type PayoutKind =
    | 'cash'
    | 'wallet'
    | 'electronic'
    | 'exchange'
    | 'account';

export type FeeRule = { readonly percent: string; readonly fixed?: Money };

export type Tender = {
    readonly kind: TenderKind;
    readonly method: string;
    /** In the tender's own currency. */
    readonly amount: Money;
    /** Units of the tender currency per 1 base unit, as stored. */
    readonly rate: string;
    readonly inSaleCurrency: Money;
    /** PAY-12, in the tender currency; null for cash. */
    readonly fee: Money | null;
};

export type PayoutPart = {
    readonly kind: PayoutKind;
    readonly method: string | null;
    readonly amount: Money;
    readonly rate: string;
    readonly inSaleCurrency: Money;
};

export type Surcharge = { readonly method: string; readonly amount: Money };

/** The smallest cash denomination handled, per currency, in minor units. */
export type CashDenominations = Readonly<Record<string, number>>;

export type CompletedSettlement = {
    readonly total: Money;
    readonly tenders: readonly Tender[];
    readonly surcharges: readonly Surcharge[];
    readonly change: readonly PayoutPart[];
    /** Negative: the customer got more; positive: the shop kept a sub-coin remainder. */
    readonly rounding: Money;
};

/** PAY-12: percentage of the tender plus a fixed amount, in the tender currency. */
export function paymentFee(tender: Money, rule: FeeRule): Money {
    const fixed = rule.fixed ?? zero(tender.currency);

    if (fixed.currency !== tender.currency) {
        throw new MoneyRuleViolation(
            'A fixed fee must be in the tender currency.',
        );
    }

    return plus(
        toMinor(
            exact(tender).times(rule.percent).dividedBy(100),
            tender.currency,
        ),
        fixed,
    );
}

/**
 * The sale balance invariant (ADR 0002), checked on device and server:
 * sum(tenders converted) - sum(change converted) = total + rounding.
 */
export function isBalanced(
    total: Money,
    tenders: readonly Money[],
    change: readonly Money[],
    rounding: Money,
): boolean {
    let net = zero(total.currency);

    for (const t of tenders) {
        net = plus(net, t);
    }

    for (const c of change) {
        net = minus(net, c);
    }

    return compare(net, plus(total, rounding)) === 0;
}

/** Net cash into each currency's drawer: cash tendered minus cash change. */
export function drawerEffects(
    done: CompletedSettlement,
): Record<string, Money> {
    const effects: Record<string, Money> = {};

    for (const t of done.tenders) {
        if (t.kind === 'cash') {
            effects[t.amount.currency] = plus(
                effects[t.amount.currency] ?? zero(t.amount.currency),
                t.amount,
            );
        }
    }

    for (const p of done.change) {
        if (p.kind === 'cash') {
            effects[p.amount.currency] = minus(
                effects[p.amount.currency] ?? zero(p.amount.currency),
                p.amount,
            );
        }
    }

    return effects;
}

/** Cash leaving each currency's drawer for a refund's parts, as negative amounts. */
export function payoutDrawerEffects(
    parts: readonly PayoutPart[],
): Record<string, Money> {
    const effects: Record<string, Money> = {};

    for (const p of parts) {
        if (p.kind === 'cash') {
            effects[p.amount.currency] = minus(
                effects[p.amount.currency] ?? zero(p.amount.currency),
                p.amount,
            );
        }
    }

    return effects;
}

export function walletCredits(done: CompletedSettlement): Money[] {
    return done.change.filter((p) => p.kind === 'wallet').map((p) => p.amount);
}

/**
 * Paying money back to a customer: change, or a refund (CUR-08, RET-02,
 * RET-03). Mirrors App\Domain\Money\Settlement\Payout.
 */
export class Payout {
    readonly parts: PayoutPart[] = [];

    constructor(
        private readonly owed: Money,
        private readonly rates: ExchangeRates,
        private readonly cash: CashDenominations,
        private readonly direction: RoundingDirection,
    ) {
        if (owed.minor < 0) {
            throw new MoneyRuleViolation(
                'The amount owed to a customer cannot be negative.',
            );
        }
    }

    outstanding(): Money {
        return this.parts.reduce(
            (left, part) => minus(left, part.inSaleCurrency),
            this.owed,
        );
    }

    suggest(currency: string): Money {
        const outstanding = this.outstanding();

        if (outstanding.minor <= 0) {
            return zero(currency);
        }

        return toIncrement(
            this.rates.exactIn(outstanding, currency),
            this.smallest(currency) ?? money(currency, 1),
            this.direction,
        );
    }

    give(kind: PayoutKind, amount: Money, method: string | null): PayoutPart {
        if (amount.minor <= 0) {
            throw new MoneyRuleViolation('A payout must be a positive amount.');
        }

        if (!this.rates.supports(amount.currency)) {
            throw new MoneyRuleViolation(
                `[${amount.currency}] is not an enabled currency.`,
            );
        }

        if (this.outstanding().minor <= 0) {
            throw new MoneyRuleViolation(
                'Nothing more is owed to the customer.',
            );
        }

        if (kind === 'electronic' && (method === null || method === '')) {
            throw new MoneyRuleViolation(
                'An electronic refund needs the method it is paid to.',
            );
        }

        if (kind === 'exchange' && amount.currency !== this.owed.currency) {
            throw new MoneyRuleViolation(
                'An exchange credit must be in the sale currency.',
            );
        }

        const inSaleCurrency = this.rates.convert(amount, this.owed.currency);

        if (kind === 'cash') {
            this.assertValidCash(amount);
        } else if (compare(inSaleCurrency, this.outstanding()) > 0) {
            throw new MoneyRuleViolation(
                'A wallet, electronic or exchange payout cannot exceed what is owed.',
            );
        }

        const part: PayoutPart = {
            kind,
            method,
            amount,
            rate: this.rates.rateText(amount.currency),
            inSaleCurrency,
        };
        this.parts.push(part);

        return part;
    }

    /** The rounding line: owed minus everything given. */
    complete(): Money {
        const outstanding = this.outstanding();

        if (outstanding.minor > 0 && !this.mayKeep(outstanding)) {
            throw new MoneyRuleViolation(
                `The customer is still owed ${format(outstanding)}.`,
            );
        }

        return outstanding;
    }

    private smallest(currency: string): Money | null {
        const minor = this.cash[currency];

        return minor === undefined ? null : money(currency, minor);
    }

    private assertValidCash(amount: Money): void {
        const smallest = this.smallest(amount.currency);

        if (smallest === null) {
            throw new MoneyRuleViolation(
                `No cash is handled in [${amount.currency}].`,
            );
        }

        if (amount.minor % smallest.minor !== 0) {
            throw new MoneyRuleViolation(
                `Cash in [${amount.currency}] must be a multiple of ${format(smallest)}.`,
            );
        }

        const most = toIncrement(
            this.rates.exactIn(this.outstanding(), amount.currency),
            smallest,
            'up',
        );

        if (compare(amount, most) > 0) {
            throw new MoneyRuleViolation(`At most ${format(most)} is owed.`);
        }
    }

    /** With down or nearest rounding, the shop may keep less than its smallest coin in any currency. */
    private mayKeep(outstanding: Money): boolean {
        if (this.direction === 'up') {
            return false;
        }

        let smallestCoin: Ratio | null = null;

        for (const [currency, minor] of Object.entries(this.cash)) {
            if (!this.rates.supports(currency)) {
                continue;
            }

            const value = this.rates.exactIn(
                money(currency, minor),
                this.owed.currency,
            );
            smallestCoin =
                smallestCoin === null || value.compare(smallestCoin) < 0
                    ? value
                    : smallestCoin;
        }

        return (
            smallestCoin !== null &&
            exact(outstanding).compare(smallestCoin) < 0
        );
    }
}

export class Settlement {
    private readonly tenders: Tender[] = [];
    private readonly surcharges: Surcharge[] = [];
    private change: Payout | null = null;

    constructor(
        private readonly due: Money,
        private readonly rates: ExchangeRates,
        private readonly cash: CashDenominations,
        private readonly changeRounding: RoundingDirection = 'up',
    ) {
        if (due.minor < 0) {
            throw new MoneyRuleViolation(
                'A sale total cannot be negative; refunds are separate.',
            );
        }

        if (!rates.supports(due.currency)) {
            throw new MoneyRuleViolation(
                `[${due.currency}] is not an enabled currency.`,
            );
        }
    }

    /** The amount to pay: cart total plus method surcharges. */
    total(): Money {
        return this.surcharges.reduce(
            (total, s) => plus(total, s.amount),
            this.due,
        );
    }

    remaining(): Money {
        const left = minus(this.total(), this.paid());

        return left.minor > 0 ? left : zero(this.currency());
    }

    /**
     * The balance in another enabled currency, rounded up to its minor unit
     * so that paying it always settles the balance (CUR-06, CUR-07). With a
     * method surcharge (in the sale currency), the balance includes it.
     */
    remainingIn(currency: string, surcharge?: Money): Money {
        if (surcharge !== undefined && surcharge.currency !== this.currency()) {
            throw new MoneyRuleViolation(
                'A method surcharge must be in the sale currency.',
            );
        }

        return toIncrement(
            this.rates.exactIn(
                plus(this.remaining(), surcharge ?? zero(this.currency())),
                currency,
            ),
            money(currency, 1),
            'up',
        );
    }

    changeDue(): Money {
        const over = minus(this.paid(), this.total());

        return over.minor > 0 ? over : zero(this.currency());
    }

    changeOutstanding(): Money {
        return this.change?.outstanding() ?? this.changeDue();
    }

    pay(
        kind: TenderKind,
        method: string,
        amount: Money,
        surcharge?: Money,
        fee?: FeeRule,
    ): Tender {
        if (this.change !== null || this.remaining().minor <= 0) {
            throw new MoneyRuleViolation('The sale is already paid.');
        }

        if (amount.minor <= 0) {
            throw new MoneyRuleViolation('A tender must be a positive amount.');
        }

        if (!this.rates.supports(amount.currency)) {
            throw new MoneyRuleViolation(
                `[${amount.currency}] is not an enabled currency.`,
            );
        }

        if (surcharge !== undefined && surcharge.currency !== this.currency()) {
            throw new MoneyRuleViolation(
                'A method surcharge must be in the sale currency.',
            );
        }

        if (fee !== undefined && kind === 'cash') {
            throw new MoneyRuleViolation(
                'Payment fees apply to non-cash tenders only.',
            );
        }

        if (kind === 'exchange') {
            if (amount.currency !== this.currency()) {
                throw new MoneyRuleViolation(
                    'An exchange credit must be in the sale currency.',
                );
            }

            if (fee !== undefined) {
                throw new MoneyRuleViolation(
                    'An exchange credit carries no fee.',
                );
            }
        }

        const inSaleCurrency = this.rates.convert(amount, this.currency());
        const remaining = plus(
            this.remaining(),
            surcharge ?? zero(this.currency()),
        );

        if (kind !== 'cash' && compare(inSaleCurrency, remaining) > 0) {
            throw new MoneyRuleViolation(
                `A ${kind} tender cannot exceed the balance of ${format(remaining)}.`,
            );
        }

        if (surcharge !== undefined && surcharge.minor !== 0) {
            this.surcharges.push({ method, amount: surcharge });
        }

        const tender: Tender = {
            kind,
            method,
            amount,
            rate: this.rates.rateText(amount.currency),
            inSaleCurrency,
            fee: fee === undefined ? null : paymentFee(amount, fee),
        };
        this.tenders.push(tender);

        return tender;
    }

    suggestChange(currency: string): Money {
        return this.payout().suggest(currency);
    }

    /** Change as cash in any enabled currency with cash, or to the wallet. Never electronically. */
    giveChange(
        kind: PayoutKind,
        amount: Money,
        method: string | null = null,
    ): PayoutPart {
        if (kind !== 'cash' && kind !== 'wallet') {
            throw new MoneyRuleViolation(
                'Change is given in cash or to the wallet only.',
            );
        }

        return this.payout().give(kind, amount, method);
    }

    complete(): CompletedSettlement {
        if (this.remaining().minor > 0) {
            throw new MoneyRuleViolation(
                `${format(this.remaining())} is still to be paid.`,
            );
        }

        const hasChange = this.changeDue().minor > 0;
        const payout = hasChange ? this.payout() : null;
        const rounding =
            payout === null ? zero(this.currency()) : payout.complete();

        return {
            total: this.total(),
            tenders: [...this.tenders],
            surcharges: [...this.surcharges],
            change: payout === null ? [] : [...payout.parts],
            rounding,
        };
    }

    private payout(): Payout {
        if (this.remaining().minor > 0) {
            throw new MoneyRuleViolation(
                'Change is given only once the sale is fully paid.',
            );
        }

        this.change ??= new Payout(
            this.changeDue(),
            this.rates,
            this.cash,
            this.changeRounding,
        );

        return this.change;
    }

    private paid(): Money {
        return this.tenders.reduce(
            (paid, t) => plus(paid, t.inSaleCurrency),
            zero(this.currency()),
        );
    }

    private currency(): string {
        return this.due.currency;
    }
}
