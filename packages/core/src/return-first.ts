import { compare, minus, MoneyRuleViolation, zero, type Money } from './money';

/**
 * WAL-03, CRD-03 (ADR 0032 part 3, ADR 0033): how much of a refund goes
 * back to where the sale was paid from on credit (the wallet or the
 * account) before any other way: what that way paid, less what earlier
 * refunds already put back, never more than is owed now. All in the sale
 * currency. Mirrors App\Domain\Money\ReturnFirst; used by refundToWallet
 * and refundToAccount.
 */
export function returnFirst(owed: Money, paid: Money, returned: Money): Money {
    if (owed.minor < 0) {
        throw new MoneyRuleViolation('What is owed cannot be below zero.');
    }

    if (
        paid.currency !== owed.currency ||
        returned.currency !== owed.currency
    ) {
        throw new MoneyRuleViolation(
            'A refund goes back in the sale currency.',
        );
    }

    const left = minus(paid, returned);

    if (left.minor < 0) {
        return zero(owed.currency);
    }

    return compare(left, owed) < 0 ? left : owed;
}
