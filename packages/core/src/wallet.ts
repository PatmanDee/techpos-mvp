import {
    compare,
    minus,
    MoneyRuleViolation,
    plus,
    zero,
    type Money,
} from './money';

/**
 * The store credit wallet (WAL-01 to WAL-03, ADR 0032). Mirrors
 * App\Domain\Money\Wallet; both pass test-vectors/wallet.json.
 *
 * One balance per currency, the exact sum of its entries; nothing is ever
 * converted (ADR 0002).
 */

/**
 * WAL-01: each currency's balance, by currency code. A currency that nets
 * to zero is kept; a balance may be below zero when two tills spent the
 * same credit offline.
 */
export function walletBalances(entries: readonly Money[]): Money[] {
    const balances = new Map<string, Money>();

    for (const entry of entries) {
        const balance = balances.get(entry.currency);
        balances.set(
            entry.currency,
            balance === undefined ? entry : plus(balance, entry),
        );
    }

    return [...balances.keys()]
        .sort()
        .map((code) => balances.get(code) ?? zero(code));
}

/**
 * What a till may take from one currency of a wallet: the balance it last
 * synced plus its own entries not uploaded yet (spends below zero, credits
 * above). Never below zero.
 */
export function walletSpendable(
    synced: Money,
    pending: readonly Money[],
): Money {
    let total = synced;

    for (const entry of pending) {
        if (entry.currency !== synced.currency) {
            throw new MoneyRuleViolation(
                'A wallet is spent in one currency at a time.',
            );
        }

        total = plus(total, entry);
    }

    return total.minor < 0 ? zero(total.currency) : total;
}

/**
 * WAL-03, ADR 0032 part 3: how much of a refund goes back to the wallet
 * first: what the wallet paid for the sale, less what earlier refunds put
 * back, never more than is owed now. All in the sale currency.
 */
export function refundToWallet(
    owed: Money,
    walletPaid: Money,
    walletRefunded: Money,
): Money {
    if (owed.minor < 0) {
        throw new MoneyRuleViolation('What is owed cannot be below zero.');
    }

    if (
        walletPaid.currency !== owed.currency ||
        walletRefunded.currency !== owed.currency
    ) {
        throw new MoneyRuleViolation(
            'A refund goes back in the sale currency.',
        );
    }

    const left = minus(walletPaid, walletRefunded);

    if (left.minor < 0) {
        return zero(owed.currency);
    }

    return compare(left, owed) < 0 ? left : owed;
}
