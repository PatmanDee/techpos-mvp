<?php

namespace App\Domain\Money;

use Brick\Money\Exception\MoneyMismatchException;
use Brick\Money\Money;

/**
 * WAL-03, CRD-03 (ADR 0032 part 3, ADR 0033): how much of a refund goes
 * back to where the sale was paid from on credit (the wallet or the
 * account) before any other way, so credit is never turned into cash by
 * buying and refunding. It is what that way paid for the sale, less what
 * earlier refunds already put back, and never more than is owed now. All
 * in the sale currency, at the stored converted amounts. Mirrored by
 * `returnFirst` in @pos/core; checked through wallet.json and
 * credit-book.json.
 */
final class ReturnFirst
{
    public static function amount(Money $owed, Money $paid, Money $returned): Money
    {
        if ($owed->isNegative()) {
            throw new MoneyRuleViolation('What is owed cannot be below zero.');
        }

        try {
            $left = $paid->minus($returned);
            $owed->plus($left);
        } catch (MoneyMismatchException) {
            throw new MoneyRuleViolation('A refund goes back in the sale currency.');
        }

        if ($left->isNegative()) {
            return Money::zero($owed->getCurrency());
        }

        return $left->isLessThan($owed) ? $left : $owed;
    }
}
