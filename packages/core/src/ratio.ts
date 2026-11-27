/**
 * An exact fraction of two BigInts. Money arithmetic happens here, exactly,
 * and is rounded once at the end (ADR 0009). Never a float.
 */
export class Ratio {
    readonly n: bigint;
    readonly d: bigint;

    private constructor(n: bigint, d: bigint) {
        if (d === 0n) {
            throw new RangeError('Division by zero.');
        }

        const sign = d < 0n ? -1n : 1n;
        const g = gcd(abs(n), abs(d));

        this.n = (sign * n) / g;
        this.d = (sign * d) / g;
    }

    static of(value: bigint | number | string | Ratio): Ratio {
        if (value instanceof Ratio) {
            return value;
        }

        if (typeof value === 'bigint') {
            return new Ratio(value, 1n);
        }

        if (typeof value === 'number') {
            if (!Number.isSafeInteger(value)) {
                throw new RangeError(`[${value}] is not a safe integer.`);
            }

            return new Ratio(BigInt(value), 1n);
        }

        const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(value);

        if (match === null) {
            throw new RangeError(`[${value}] is not a decimal number.`);
        }

        const [, sign = '', whole = '0', fraction = ''] = match;
        const digits = BigInt(whole + fraction);

        return new Ratio(
            sign === '-' ? -digits : digits,
            10n ** BigInt(fraction.length),
        );
    }

    static zero(): Ratio {
        return new Ratio(0n, 1n);
    }

    plus(other: Ratio | bigint | number | string): Ratio {
        const o = Ratio.of(other);

        return new Ratio(this.n * o.d + o.n * this.d, this.d * o.d);
    }

    minus(other: Ratio | bigint | number | string): Ratio {
        const o = Ratio.of(other);

        return new Ratio(this.n * o.d - o.n * this.d, this.d * o.d);
    }

    times(other: Ratio | bigint | number | string): Ratio {
        const o = Ratio.of(other);

        return new Ratio(this.n * o.n, this.d * o.d);
    }

    dividedBy(other: Ratio | bigint | number | string): Ratio {
        const o = Ratio.of(other);

        return new Ratio(this.n * o.d, this.d * o.n);
    }

    compare(other: Ratio | bigint | number | string): -1 | 0 | 1 {
        const o = Ratio.of(other);
        const left = this.n * o.d;
        const right = o.n * this.d;

        return left < right ? -1 : left > right ? 1 : 0;
    }

    isZero(): boolean {
        return this.n === 0n;
    }

    isNegative(): boolean {
        return this.n < 0n;
    }

    isPositive(): boolean {
        return this.n > 0n;
    }

    /** Largest integer not above this value. */
    floor(): bigint {
        const q = this.n / this.d;

        return this.n < 0n && q * this.d !== this.n ? q - 1n : q;
    }

    /** Smallest integer not below this value. */
    ceil(): bigint {
        return -Ratio.of(-this.n).dividedBy(this.d).floor();
    }

    /** Nearest integer; a tie goes away from zero (brick/money's HalfUp). */
    roundHalfUp(): bigint {
        const twice = new Ratio(abs(this.n) * 2n + this.d, this.d * 2n).floor();

        return this.n < 0n ? -twice : twice;
    }
}

function abs(value: bigint): bigint {
    return value < 0n ? -value : value;
}

function gcd(a: bigint, b: bigint): bigint {
    while (b !== 0n) {
        [a, b] = [b, a % b];
    }

    return a === 0n ? 1n : a;
}
