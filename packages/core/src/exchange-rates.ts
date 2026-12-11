import { exact, fractionDigits, type Money } from './money';
import { Ratio } from './ratio';
import { toMinor } from './rounding';

/**
 * A business's exchange rates at one moment (CUR-02, ADR 0002). Each rate
 * is units of that currency per 1 base unit (1 USD = 40 ZWG is "40"), up to
 * 6 decimal places. Mirrors App\Domain\Money\ExchangeRates.
 */
export class ExchangeRates {
    private constructor(
        readonly base: string,
        private readonly perBase: ReadonlyMap<
            string,
            { value: Ratio; text: string }
        >,
    ) {}

    /** @param rates Decimal strings keyed by ISO code; the base may appear with rate 1. */
    static of(
        base: string,
        rates: Readonly<Record<string, string>>,
    ): ExchangeRates {
        fractionDigits(base);
        const perBase = new Map<string, { value: Ratio; text: string }>();

        for (const [code, text] of Object.entries(rates)) {
            fractionDigits(code);

            if (
                !/^\d+(\.\d{1,6})?$/.test(text) ||
                !Ratio.of(text).isPositive()
            ) {
                throw new RangeError(
                    `The exchange rate for [${code}] must be positive with at most 6 decimal places.`,
                );
            }

            if (code === base) {
                if (Ratio.of(text).compare(1) !== 0) {
                    throw new RangeError(
                        `The base currency [${base}] must have rate 1.`,
                    );
                }

                continue;
            }

            perBase.set(code, { value: Ratio.of(text), text });
        }

        return new ExchangeRates(base, perBase);
    }

    supports(currency: string): boolean {
        return currency === this.base || this.perBase.has(currency);
    }

    rateFor(currency: string): Ratio {
        return this.entry(currency).value;
    }

    /** The rate as the decimal string to store with a tender or change part. */
    rateText(currency: string): string {
        return this.entry(currency).text;
    }

    /** The exact value of an amount in another currency, before rounding. */
    exactIn(amount: Money, to: string): Ratio {
        return exact(amount)
            .times(this.rateFor(to))
            .dividedBy(this.rateFor(amount.currency));
    }

    /** Converts through the base at full precision and rounds once, half up. */
    convert(amount: Money, to: string): Money {
        return toMinor(this.exactIn(amount, to), to);
    }

    /**
     * Rates for a refund (RET-03): these rates (stored on the original sale)
     * first, and the current rates only for currencies the sale did not use.
     */
    withFallback(current: ExchangeRates): ExchangeRates {
        if (current.base !== this.base) {
            throw new RangeError(
                'Rate tables must share the same base currency.',
            );
        }

        return new ExchangeRates(
            this.base,
            new Map([...current.perBase, ...this.perBase]),
        );
    }

    private entry(currency: string): { value: Ratio; text: string } {
        if (currency === this.base) {
            return { value: Ratio.of(1), text: '1' };
        }

        const entry = this.perBase.get(currency);

        if (entry === undefined) {
            throw new RangeError(
                `No exchange rate for [${currency}]: the currency is not enabled.`,
            );
        }

        return entry;
    }
}
