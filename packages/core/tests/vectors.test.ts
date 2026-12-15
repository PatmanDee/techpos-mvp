import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vite-plus/test';
import {
    byMethod,
    calculateCart,
    cashCounted,
    cashExpected,
    cashVariance,
    overThreshold,
    customerSpend,
    derivePrice,
    discountWithinLimit,
    drawerEffects,
    exchangeSplit,
    ExchangeRates,
    isBalanced,
    largestRemainder,
    lookupPackPrice,
    lookupPrice,
    methodDiscountLines,
    methodPriceAdjustment,
    money,
    paymentFees,
    Payout,
    payoutDrawerEffects,
    quickCash,
    methodPortion,
    ratesInForce,
    refundLines,
    RefundRefused,
    refundWithinLimit,
    Settlement,
    taxAddedTo,
    taxIncludedIn,
    tillPrice,
    walletBalances,
    walletCredits,
    walletSpendable,
    refundToWallet,
    creditAging,
    creditAvailable,
    creditBalance,
    creditExceeds,
    refundToAccount,
    withShopPrices,
    type Discount,
    type FeeRule,
    type MethodPriceRule,
    type Money,
    type PayoutKind,
    type PriceStep,
    type PricingMode,
    type RoundingDirection,
    type TenderKind,
} from '../src';

/*
| Runs the shared JSON vectors in /test-vectors (ADR 0008). The PHP kernel
| runs the same files (tests/Unit/Money/TestVectorsTest.php); both must
| agree on every case.
*/

type JsonMoney = { currency: string; minor: number };

// Each vector file has its own shape; the fields are read as each test needs them.
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Case = Record<string, any> & { name: string };

function vectors(file: string): Case[] {
    const path = fileURLToPath(
        new URL(`../../../test-vectors/${file}`, import.meta.url),
    );

    return JSON.parse(readFileSync(path, 'utf8')) as Case[];
}

function m(json: JsonMoney): Money {
    expect(Number.isInteger(json.minor)).toBe(true);

    return money(json.currency, json.minor);
}

describe('conversion.json', () => {
    it.each(vectors('conversion.json'))('$name', (c) => {
        const rates = ExchangeRates.of(c.base, c.rates);

        expect(rates.convert(m(c.amount), c.to)).toEqual(m(c.expected));
    });
});

describe('tax.json', () => {
    it.each(vectors('tax.json'))('$name', (c) => {
        const amount = m(c.amount);
        const tax =
            c.mode === 'included'
                ? taxIncludedIn(amount, c.rate)
                : taxAddedTo(amount, c.rate);

        expect(tax).toEqual(m(c.expected));
    });
});

describe('allocation.json', () => {
    it.each(vectors('allocation.json'))('$name', (c) => {
        expect(
            largestRemainder(m(c.total), c.weights).map((p) => p.minor),
        ).toEqual(c.expected);
    });
});

describe('cart.json', () => {
    it.each(vectors('cart.json'))('$name', (c) => {
        const discount = (
            d: { percent?: string; fixed?: number } | undefined,
        ): Discount | undefined =>
            d === undefined
                ? undefined
                : d.percent !== undefined
                  ? { percent: d.percent }
                  : { fixed: money(c.currency, d.fixed ?? 0) };

        const totals = calculateCart({
            currency: c.currency,
            pricesIncludeTax: c.prices_include_tax,
            taxEnabled: c.tax_enabled,
            ...(c.cart_discount
                ? { cartDiscount: discount(c.cart_discount) as Discount }
                : {}),
            lines: c.lines.map((l: Case) => ({
                id: l.id,
                unitPrice: money(c.currency, l.unit_price),
                quantity: l.quantity,
                taxCategory: l.tax,
                ...(l.discount
                    ? { discount: discount(l.discount) as Discount }
                    : {}),
                ...(l.price_includes_tax === undefined
                    ? {}
                    : { priceIncludesTax: l.price_includes_tax }),
                ...(l.adjustment === undefined
                    ? {}
                    : { adjustment: l.adjustment }),
            })),
        });

        const e = c.expected;

        expect(totals.total.minor).toBe(e.total);
        expect(totals.taxTotal.minor).toBe(e.tax_total);
        expect(totals.discountTotal.minor).toBe(e.discount_total);
        expect(
            Object.fromEntries(
                Object.entries(totals.taxByCategory).map(([k, v]) => [
                    k,
                    v.minor,
                ]),
            ),
        ).toEqual(e.tax_by_category);
        expect(
            totals.lines.map((l) => ({
                id: l.id,
                tax: l.tax.minor,
                total: l.total.minor,
            })),
        ).toEqual(e.lines);
    });
});

describe('discount-limits.json', () => {
    it.each(vectors('discount-limits.json'))('$name', (c) => {
        expect(
            discountWithinLimit(m(c.discount), m(c.base), c.max_percent),
        ).toBe(c.expected);
    });
});

describe('method-discount-lines.json', () => {
    it.each(vectors('method-discount-lines.json'))('$name', (c) => {
        const lines = methodDiscountLines(
            m(c.discount),
            c.lines.map((l: Case) => ({ code: l.code, total: m(l.total) })),
        );

        expect(lines).toEqual(
            c.expected.map((l: Case) => ({
                code: l.code,
                amount: m(l.amount),
            })),
        );
    });
});

describe('settlement.json', () => {
    it.each(vectors('settlement.json'))('$name', (c) => {
        const sale = new Settlement(
            m(c.due),
            ExchangeRates.of(c.base, c.rates),
            c.cash,
            c.change_rounding as RoundingDirection,
        );
        let changeDue = 0;

        for (const step of c.steps as Case[]) {
            if (step.pay) {
                const surcharge = step.pay.surcharge
                    ? m(step.pay.surcharge)
                    : undefined;
                sale.pay(
                    step.pay.kind as TenderKind,
                    step.pay.method,
                    m(step.pay.amount),
                    surcharge,
                );
                changeDue = sale.changeDue().minor;
            } else if (step.suggest) {
                expect(sale.suggestChange(step.suggest.currency).minor).toBe(
                    step.suggest.expected,
                );
            } else if (step.remaining_in) {
                expect(
                    sale.remainingIn(
                        step.remaining_in.currency,
                        step.remaining_in.surcharge
                            ? m(step.remaining_in.surcharge)
                            : undefined,
                    ).minor,
                ).toBe(step.remaining_in.expected);
            } else if (step.change) {
                sale.giveChange(
                    step.change.kind as PayoutKind,
                    m(step.change.amount),
                );
            }
        }

        const done = sale.complete();
        const e = c.expected;

        expect(
            isBalanced(
                done.total,
                done.tenders.map((t) => t.inSaleCurrency),
                done.change.map((p) => p.inSaleCurrency),
                done.rounding,
            ),
        ).toBe(true);
        expect(done.total.minor).toBe(e.total);
        expect(changeDue).toBe(e.change_due);
        expect(done.rounding.minor).toBe(e.rounding);
        expect(
            Object.fromEntries(
                Object.entries(drawerEffects(done)).map(([k, v]) => [
                    k,
                    v.minor,
                ]),
            ),
        ).toEqual(e.drawer);
        expect(walletCredits(done)).toEqual(e.wallet);
    });
});

describe('quick-cash.json', () => {
    it.each(vectors('quick-cash.json'))('$name', (c) => {
        expect(quickCash(m(c.amount))).toEqual(
            (c.expected as JsonMoney[]).map(m),
        );
    });
});

describe('method-portions.json', () => {
    it.each(vectors('method-portions.json'))('$name', (c) => {
        const rule: MethodPriceRule = {
            type: c.rule.type,
            percent: c.rule.percent,
            ...(c.rule.fixed ? { fixed: m(c.rule.fixed) } : {}),
        };

        expect(methodPortion(m(c.paid), m(c.remaining), rule)).toEqual({
            portion: m(c.expected.portion),
            adjustment: m(c.expected.adjustment),
        });
    });
});

describe('derived-prices.json', () => {
    it.each(vectors('derived-prices.json'))('$name', (c) => {
        const price = derivePrice(
            m(c.base_price),
            ExchangeRates.of(c.base, c.rates),
            c.currency,
            c.step === null ? null : m(c.step),
            c.direction as RoundingDirection,
        );

        expect(price).toEqual(m(c.expected));
    });
});

describe('price-lookup.json', () => {
    it.each(vectors('price-lookup.json'))('$name', (c) => {
        const prices: Record<string, Record<string, Money>> = {};

        for (const [level, byCurrency] of Object.entries(
            c.prices as Record<string, Record<string, JsonMoney>>,
        )) {
            prices[level] = Object.fromEntries(
                Object.entries(byCurrency).map(([code, amount]) => [
                    code,
                    m(amount),
                ]),
            );
        }

        const steps: Record<string, PriceStep> = Object.fromEntries(
            Object.entries(
                c.steps as Record<
                    string,
                    { step: JsonMoney; direction: RoundingDirection }
                >,
            ).map(([code, step]) => [
                code,
                { step: m(step.step), direction: step.direction },
            ]),
        );

        const found = lookupPrice({
            prices,
            level: c.level,
            currency: c.currency,
            retailLevel: 'retail',
            mode: c.mode as PricingMode,
            rates: ExchangeRates.of(c.base, c.rates),
            steps,
        });

        if (c.expected === null) {
            expect(found).toBeNull();

            return;
        }

        expect(found).toEqual({
            price: m(c.expected.price),
            level: c.expected.level,
            derived: c.expected.derived,
        });
    });
});

describe('payment-fees.json', () => {
    it.each(vectors('payment-fees.json'))('$name', (c) => {
        const rules: FeeRule[] = (
            c.rules as { percent: string; fixed?: JsonMoney }[]
        ).map((rule) =>
            rule.fixed === undefined
                ? { percent: rule.percent }
                : { percent: rule.percent, fixed: m(rule.fixed) },
        );
        const fees = paymentFees(m(c.tender), rules);

        expect(fees.parts).toEqual((c.expected as JsonMoney[]).map(m));
        expect(fees.total).toEqual(m(c.total));
    });
});

describe('method-prices.json', () => {
    it.each(vectors('method-prices.json'))('$name', (c) => {
        const rule: MethodPriceRule =
            c.rule.fixed === undefined
                ? { type: c.rule.type, percent: c.rule.percent }
                : {
                      type: c.rule.type,
                      percent: c.rule.percent,
                      fixed: m(c.rule.fixed),
                  };
        const adjustment = methodPriceAdjustment(m(c.portion), rule);

        expect(adjustment).toEqual(m(c.expected));
    });
});

function pricesOf(
    json: Record<string, Record<string, JsonMoney>>,
): Record<string, Record<string, Money>> {
    return Object.fromEntries(
        Object.entries(json).map(([level, byCurrency]) => [
            level,
            Object.fromEntries(
                Object.entries(byCurrency).map(([code, amount]) => [
                    code,
                    m(amount),
                ]),
            ),
        ]),
    );
}

describe('pack-prices.json', () => {
    it.each(vectors('pack-prices.json'))('$name', (c) => {
        const steps: Record<string, PriceStep> = Object.fromEntries(
            Object.entries(
                c.steps as Record<
                    string,
                    { step: JsonMoney; direction: RoundingDirection }
                >,
            ).map(([code, step]) => [
                code,
                { step: m(step.step), direction: step.direction },
            ]),
        );

        const found = lookupPackPrice({
            packPrices: pricesOf(c.pack_prices),
            prices: pricesOf(c.prices),
            factor: c.factor,
            level: c.level,
            currency: c.currency,
            retailLevel: 'retail',
            mode: c.mode as PricingMode,
            rates: ExchangeRates.of(c.base, c.rates),
            steps,
        });

        if (c.expected === null) {
            expect(found).toBeNull();

            return;
        }

        expect(found).toEqual({
            price: m(c.expected.price),
            level: c.expected.level,
            derived: c.expected.derived,
        });
    });
});

// LOC-01, ADR 0021: a shop's own prices replace the business's for the same
// level and currency, then the usual rule runs (singles and packs).
describe('shop-prices.json', () => {
    it.each(vectors('shop-prices.json'))('$name', (c) => {
        const steps: Record<string, PriceStep> = Object.fromEntries(
            Object.entries(
                c.steps as Record<
                    string,
                    { step: JsonMoney; direction: RoundingDirection }
                >,
            ).map(([code, step]) => [
                code,
                { step: m(step.step), direction: step.direction },
            ]),
        );
        const common = {
            level: c.level,
            currency: c.currency,
            retailLevel: 'retail',
            mode: c.mode as PricingMode,
            rates: ExchangeRates.of(c.base, c.rates),
            steps,
        };
        const prices = withShopPrices(
            pricesOf(c.prices),
            pricesOf(c.shop_prices),
        );

        const found =
            c.pack === undefined
                ? lookupPrice({ ...common, prices })
                : lookupPackPrice({
                      ...common,
                      prices,
                      packPrices: withShopPrices(
                          pricesOf(c.pack.pack_prices),
                          pricesOf(c.pack.shop_pack_prices),
                      ),
                      factor: c.pack.factor,
                  });

        if (c.expected === null) {
            expect(found).toBeNull();

            return;
        }

        expect(found).toEqual({
            price: m(c.expected.price),
            level: c.expected.level,
            derived: c.expected.derived,
        });
    });
});

function stepsOf(
    json: Record<string, { step: JsonMoney; direction: RoundingDirection }>,
): Record<string, PriceStep> {
    return Object.fromEntries(
        Object.entries(json).map(([code, step]) => [
            code,
            { step: m(step.step), direction: step.direction },
        ]),
    );
}

// ADR 0025: the one price a till charges, singles and packs.
describe('till-prices.json', () => {
    it.each(vectors('till-prices.json'))('$name', (c) => {
        const found = tillPrice({
            prices: pricesOf(c.prices),
            shopPrices: pricesOf(c.shop_prices),
            pack:
                c.pack === null
                    ? null
                    : {
                          prices: pricesOf(c.pack.prices),
                          shopPrices: pricesOf(c.pack.shop_prices),
                          factor: c.pack.factor,
                      },
            level: c.level,
            currency: c.currency,
            retailLevel: 'retail',
            mode: c.mode as PricingMode,
            rates: ExchangeRates.of(c.base, c.rates),
            steps: stepsOf(c.steps),
        });

        if (c.expected === null) {
            expect(found).toBeNull();

            return;
        }

        expect(found).toEqual({
            price: m(c.expected.price),
            level: c.expected.level,
            derived: c.expected.derived,
        });
    });
});

// CUR-02, ADR 0018: the rate in force from the dated rows a till synced.
// PHP runs the same file through CurrentRates.
describe('rates-in-force.json', () => {
    it.each(vectors('rates-in-force.json'))('$name', (c) => {
        const rates = ratesInForce({
            base: c.base,
            currencies: c.currencies,
            storeId: c.store,
            at: c.at,
            rows: (
                c.rows as {
                    store: string | null;
                    currency: string;
                    rate: string | null;
                    effective_at: string;
                }[]
            ).map((row, i) => ({
                storeId: row.store,
                currency: row.currency,
                rate: row.rate,
                effectiveAt: row.effective_at,
                seq: i + 1,
            })),
        });

        const actual = Object.fromEntries(
            (c.currencies as string[])
                .filter((code) => rates.supports(code))
                .map((code) => [code, rates.rateText(code)]),
        );

        expect(rates.base).toBe(c.base);
        expect(actual).toEqual(c.expected);
    });
});

// RET-01, ADR 0026: what a refund of chosen quantities gives back per line.
describe('refunds.json', () => {
    it.each(vectors('refunds.json'))('$name', (c) => {
        const lines = (c.lines as Case[]).map((line) => ({
            id: line.id as string,
            adjustment:
                line.kind === 'surcharge' || line.kind === 'method_discount',
            quantity: line.quantity as string,
            total: money(c.currency, line.total),
            tax: money(c.currency, line.tax),
        }));
        const run = () => refundLines(c.currency, lines, c.refunded, c.refund);

        if (c.error !== undefined) {
            expect(run).toThrow(RefundRefused);
            try {
                run();
            } catch (e) {
                expect((e as RefundRefused).problem).toBe(c.error);
            }

            return;
        }

        const result = run();

        expect(
            result.lines.map((line) => ({
                id: line.id,
                quantity: line.quantity,
                total: line.total.minor,
                tax: line.tax.minor,
            })),
        ).toEqual(c.expected.lines);
        expect(result.total).toEqual(money(c.currency, c.expected.total));
        expect(result.tax).toEqual(money(c.currency, c.expected.tax));
    });
});

// RET-06, EMP-05: a refund against the role's limit, in the base currency.
describe('refund-limits.json', () => {
    it.each(vectors('refund-limits.json'))('$name', (c) => {
        const limit =
            c.limit_minor === null ? null : money(c.base, c.limit_minor);

        expect(refundWithinLimit(m(c.refund), c.rate, limit)).toBe(c.expected);
    });
});

// RET-02, RET-03: paying a refund back at the sale's stored rates.
describe('refund-payouts.json', () => {
    it.each(vectors('refund-payouts.json'))('$name', (c) => {
        const payout = new Payout(
            m(c.owed),
            ExchangeRates.of(c.base, c.stored).withFallback(
                ExchangeRates.of(c.base, c.today),
            ),
            c.cash,
            c.rounding as RoundingDirection,
        );

        for (const step of c.steps as Case[]) {
            if (step.suggest !== undefined) {
                expect(payout.suggest(step.suggest.currency)).toEqual(
                    money(step.suggest.currency, step.suggest.expected),
                );
                continue;
            }

            payout.give(
                step.give.kind as PayoutKind,
                m(step.give.amount),
                step.give.method,
            );
        }

        const rounding = payout.complete();

        expect(
            payout.parts.map((p) => ({
                currency: p.amount.currency,
                rate: p.rate,
                in_sale_currency: p.inSaleCurrency.minor,
            })),
        ).toEqual(c.expected.parts);
        expect(rounding.minor).toBe(c.expected.rounding);
        expect(
            Object.fromEntries(
                Object.entries(payoutDrawerEffects(payout.parts)).map(
                    ([code, amount]) => [code, amount.minor],
                ),
            ),
        ).toEqual(c.expected.drawer);
    });
});

// RET-04, ADR 0026 part 9: how an exchange splits between the credit on the
// new sale, what the customer still pays and what is paid back.
describe('exchanges.json', () => {
    it.each(vectors('exchanges.json'))('$name', (c) => {
        if (c.refused === true) {
            expect(() =>
                exchangeSplit(m(c.returned), m(c.new_total)),
            ).toThrow();

            return;
        }

        const split = exchangeSplit(m(c.returned), m(c.new_total));

        expect(split.credit.minor).toBe(c.expected.credit);
        expect(split.toPay.minor).toBe(c.expected.to_pay);
        expect(split.toPayBack.minor).toBe(c.expected.to_pay_back);
    });
});

describe('customer-spend.json', () => {
    it.each(vectors('customer-spend.json'))('$name', (c) => {
        const amounts = (
            c.amounts as { amount: JsonMoney; rate: string }[]
        ).map((entry) => ({
            amount: money(entry.amount.currency, entry.amount.minor),
            rate: entry.rate,
        }));

        if (c.expected_error === true) {
            expect(() => customerSpend(amounts, c.base)).toThrow();

            return;
        }

        const spend = customerSpend(amounts, c.base);

        expect(spend.inBase).toEqual(
            money(c.expected.in_base.currency, c.expected.in_base.minor),
        );
        expect(spend.perCurrency).toEqual(
            (c.expected.per_currency as JsonMoney[]).map((m) =>
                money(m.currency, m.minor),
            ),
        );
    });
});

describe('wallet.json', () => {
    const asMoney = (m: JsonMoney): Money => money(m.currency, m.minor);

    it.each(vectors('wallet.json'))('$name', (c) => {
        const run = (): Money | Money[] => {
            switch (c.rule) {
                case 'balances':
                    return walletBalances(
                        (c.entries as JsonMoney[]).map(asMoney),
                    );
                case 'spendable':
                    return walletSpendable(
                        asMoney(c.synced),
                        (c.pending as JsonMoney[]).map(asMoney),
                    );
                default:
                    return refundToWallet(
                        asMoney(c.owed),
                        asMoney(c.wallet_paid),
                        asMoney(c.wallet_refunded),
                    );
            }
        };

        if (c.expected_error === true) {
            expect(run).toThrow();

            return;
        }

        expect(run()).toEqual(
            c.rule === 'balances'
                ? (c.expected as JsonMoney[]).map(asMoney)
                : asMoney(c.expected),
        );
    });
});

describe('credit-book.json', () => {
    const asMoney = (m: JsonMoney): Money => money(m.currency, m.minor);

    it.each(vectors('credit-book.json'))('$name', (c) => {
        const run = (): unknown => {
            switch (c.rule) {
                case 'balance':
                    return creditBalance(
                        c.currency as string,
                        (c.entries as JsonMoney[]).map(asMoney),
                    );
                case 'available':
                    return creditAvailable(
                        asMoney(c.limit),
                        asMoney(c.synced),
                        (c.pending as JsonMoney[]).map(asMoney),
                    );
                case 'exceeds':
                    return creditExceeds(asMoney(c.balance), asMoney(c.limit));
                case 'aging':
                    return creditAging(
                        c.currency as string,
                        (
                            c.entries as {
                                amount: JsonMoney;
                                age_days: number;
                                overdue: boolean;
                            }[]
                        ).map((e) => ({
                            amount: asMoney(e.amount),
                            ageDays: e.age_days,
                            overdue: e.overdue,
                        })),
                    );
                default:
                    return refundToAccount(
                        asMoney(c.owed),
                        asMoney(c.account_paid),
                        asMoney(c.account_refunded),
                    );
            }
        };

        if (c.expected_error === true) {
            expect(run).toThrow();

            return;
        }

        if (c.rule === 'exceeds') {
            expect(run()).toBe(c.expected);
        } else if (c.rule === 'aging') {
            const e = c.expected as Record<
                | 'days_0_30'
                | 'days_31_60'
                | 'days_61_90'
                | 'days_90_plus'
                | 'overdue'
                | 'unapplied',
                JsonMoney
            >;
            expect(run()).toEqual({
                days0To30: asMoney(e.days_0_30),
                days31To60: asMoney(e.days_31_60),
                days61To90: asMoney(e.days_61_90),
                days90Plus: asMoney(e.days_90_plus),
                overdue: asMoney(e.overdue),
                unapplied: asMoney(e.unapplied),
            });
        } else {
            expect(run()).toEqual(asMoney(c.expected));
        }
    });
});

describe('cash-up.json', () => {
    const asMoney = (m: JsonMoney): Money => money(m.currency, m.minor);

    it.each(vectors('cash-up.json'))('$name', (c) => {
        const run = (): unknown => {
            switch (c.rule) {
                case 'counted':
                    return cashCounted(
                        (
                            c.lines as {
                                denomination: JsonMoney;
                                quantity: number;
                            }[]
                        ).map((l) => ({
                            denomination: asMoney(l.denomination),
                            quantity: l.quantity,
                        })),
                    );
                case 'expected':
                    return cashExpected(
                        (c.float as JsonMoney[]).map(asMoney),
                        (c.movements as JsonMoney[]).map(asMoney),
                    );
                case 'variance':
                    return cashVariance(
                        (c.counted as JsonMoney[]).map(asMoney),
                        (c.expected_cash as JsonMoney[]).map(asMoney),
                    );
                case 'over_threshold':
                    return overThreshold(
                        asMoney(c.variance),
                        asMoney(c.threshold),
                    );
                default:
                    return byMethod(
                        (
                            c.tenders as { method: string; amount: JsonMoney }[]
                        ).map((t) => ({
                            method: t.method,
                            amount: asMoney(t.amount),
                        })),
                    );
            }
        };

        if (c.expected_error === true) {
            expect(run).toThrow();

            return;
        }

        expect(run()).toEqual(c.expected);
    });
});
