import { exact, type Money } from './money';
import { Ratio } from './ratio';
import { toMinor } from './rounding';

/**
 * Tax arithmetic (TAX-04). Rates are percentages as decimal strings, e.g.
 * "15.5". Mirrors App\Domain\Money\Tax.
 */

/** Tax contained in a tax-inclusive amount: gross * r / (100 + r). */
export function taxIncludedIn(gross: Money, ratePercent: string): Money {
    const rate = validRate(ratePercent);

    return toMinor(
        exact(gross).times(rate).dividedBy(rate.plus(100)),
        gross.currency,
    );
}

/** Tax to add on top of a tax-exclusive amount: net * r / 100. */
export function taxAddedTo(net: Money, ratePercent: string): Money {
    const rate = validRate(ratePercent);

    return toMinor(exact(net).times(rate).dividedBy(100), net.currency);
}

function validRate(ratePercent: string): Ratio {
    const rate = Ratio.of(ratePercent);

    if (rate.isNegative()) {
        throw new RangeError('A tax rate cannot be negative.');
    }

    return rate;
}
