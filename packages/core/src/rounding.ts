import { exact, fractionDigits, money, type Money } from './money';
import { Ratio } from './ratio';

export type RoundingDirection = 'up' | 'down' | 'nearest';

/**
 * The only place money is rounded (ADR 0002, ADR 0009). Mirrors
 * App\Domain\Money\Rounding: half up for conversion, tax and fees.
 */

/** Rounds an exact amount in major units to the currency's minor unit. */
export function toMinor(amount: Ratio, currency: string): Money {
    const scaled = amount.times(10n ** BigInt(fractionDigits(currency)));

    return money(currency, scaled.roundHalfUp());
}

/**
 * Rounds an exact amount in major units to a whole multiple of an increment
 * (a smallest cash denomination, or a price step), in a direction.
 */
export function toIncrement(
    amount: Ratio,
    increment: Money,
    direction: RoundingDirection,
): Money {
    if (increment.minor <= 0) {
        throw new RangeError('A rounding increment must be positive.');
    }

    const steps = amount.dividedBy(exact(increment));
    const whole =
        direction === 'up'
            ? steps.ceil()
            : direction === 'down'
              ? steps.floor()
              : steps.roundHalfUp();

    return money(increment.currency, BigInt(increment.minor) * whole);
}

export { exact } from './money';
