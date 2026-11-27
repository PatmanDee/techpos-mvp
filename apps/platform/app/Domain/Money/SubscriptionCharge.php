<?php

namespace App\Domain\Money;

use Brick\Money\Money;

/**
 * What a client's licence costs a month (ADR 0016): the plan price per
 * active shop, plus each add-on's price times its quantity (active devices
 * for Fiscal, 1 for a per-business add-on). Exact: whole minor units times
 * whole numbers, so nothing is rounded.
 */
final class SubscriptionCharge
{
    /**
     * @param  list<array{0: Money, 1: int}>  $addOns  Each add-on's price and quantity.
     */
    public static function monthly(Money $perShop, int $shops, array $addOns = []): Money
    {
        if ($shops < 0) {
            throw new MoneyRuleViolation('The number of shops cannot be negative.');
        }

        $total = $perShop->multipliedBy($shops);

        foreach ($addOns as [$price, $quantity]) {
            if ($quantity < 0) {
                throw new MoneyRuleViolation('An add-on quantity cannot be negative.');
            }

            if ($price->getCurrency()->getCurrencyCode() !== $perShop->getCurrency()->getCurrencyCode()) {
                throw new MoneyRuleViolation('Add-ons are priced in the plan\'s currency.');
            }

            $total = $total->plus($price->multipliedBy($quantity));
        }

        return $total;
    }
}
