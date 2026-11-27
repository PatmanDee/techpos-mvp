import { money, type Money } from './money';
import { Ratio } from './ratio';

/**
 * Largest-remainder allocation (ADR 0002): each part gets the floor of its
 * exact share; leftover minor units go one each to the largest fractional
 * remainders, ties to the earliest part. Zero weights get nothing unless all
 * are zero, then the split is equal. Mirrors App\Domain\Money\Allocation.
 */
export function largestRemainder(
    total: Money,
    weights: readonly (string | number | bigint)[],
): Money[] {
    if (weights.length === 0) {
        throw new RangeError('Cannot allocate across zero parts.');
    }

    let parsed = weights.map((w) => Ratio.of(w));

    if (parsed.some((w) => w.isNegative())) {
        throw new RangeError('Allocation weights must not be negative.');
    }

    let sum = parsed.reduce((acc, w) => acc.plus(w), Ratio.zero());

    if (sum.isZero()) {
        parsed = parsed.map(() => Ratio.of(1));
        sum = Ratio.of(parsed.length);
    }

    const sign = total.minor < 0 ? -1n : 1n;
    const totalMinor = BigInt(Math.abs(total.minor));
    const shares: bigint[] = [];
    const remainders: Ratio[] = [];

    for (const weight of parsed) {
        const share = weight.times(totalMinor).dividedBy(sum);
        const floor = share.floor();
        shares.push(floor);
        remainders.push(share.minus(floor));
    }

    let leftover = totalMinor - shares.reduce((acc, s) => acc + s, 0n);
    const order = remainders
        .map((remainder, index) => ({ remainder, index }))
        .sort((a, b) => b.remainder.compare(a.remainder) || a.index - b.index);

    for (const { index } of order) {
        if (leftover <= 0n) {
            break;
        }

        shares[index] = (shares[index] ?? 0n) + 1n;
        leftover -= 1n;
    }

    return shares.map((share) => money(total.currency, share * sign));
}
