<?php

namespace App\Domain\Money;

use Brick\Money\Money;

/**
 * An exchange (RET-04, ADR 0026 part 9): goods come back as a refund and new
 * goods go out as a sale, in one flow. Mirrored by `exchangeSplit` in
 *
 * @pos/core and checked against test-vectors/exchanges.json.
 *
 * The returned goods are worth what the refund kernel gives back, at the
 * original sale's stored terms; the new goods cost what the cart says today.
 * Both are in one currency (the till sells in one), so the credit moves
 * between them unconverted.
 */
final class Exchange
{
    /**
     * credit = the smaller of the two; the customer pays the rest of the new
     * sale, and is paid back the rest of the refund. At most one of them is
     * above zero.
     */
    public static function split(Money $returned, Money $newTotal): ExchangeSplit
    {
        if (! $returned->getCurrency()->isEqualTo($newTotal->getCurrency())) {
            throw new MoneyRuleViolation('An exchange credit must be in the sale currency.');
        }

        if ($returned->isNegative() || $newTotal->isNegative()) {
            throw new MoneyRuleViolation('An exchange cannot be worth less than nothing.');
        }

        $credit = $returned->isLessThan($newTotal) ? $returned : $newTotal;

        return new ExchangeSplit(
            credit: $credit,
            toPay: $newTotal->minus($credit),
            toPayBack: $returned->minus($credit),
        );
    }
}
