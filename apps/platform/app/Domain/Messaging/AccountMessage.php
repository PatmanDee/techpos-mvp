<?php

namespace App\Domain\Messaging;

use App\Domain\Customers\Models\Customer;
use App\Domain\Tenancy\Models\Business;
use App\Support\Translation;
use Brick\Money\Money;

/**
 * CRD-04, NOT-01, ADR 0033 part 9: a customer's account as a message, in
 * the words of the translation files: the statement (what they owe and how
 * much is overdue, or that they are settled or in credit) and the overdue
 * reminder.
 */
final readonly class AccountMessage
{
    public function statement(Customer $customer, Business $business, Money $balance, Money $overdue): string
    {
        $replace = ['name' => $customer->name, 'business' => self::businessName($business), 'balance' => self::money($balance->abs())];

        return match (true) {
            $balance->isZero() => Translation::line('backoffice.messages.text.account_settled', $replace),
            $balance->isNegative() => Translation::line('backoffice.messages.text.account_in_credit', $replace),
            $overdue->isPositive() => Translation::line('backoffice.messages.text.account_owed_overdue', [...$replace, 'overdue' => self::money($overdue)]),
            default => Translation::line('backoffice.messages.text.account_owed', $replace),
        };
    }

    public function reminder(Customer $customer, Business $business, Money $overdue): string
    {
        return Translation::line('backoffice.messages.text.account_reminder', [
            'name' => $customer->name,
            'business' => self::businessName($business),
            'overdue' => self::money($overdue),
        ]);
    }

    private static function businessName(Business $business): string
    {
        return $business->trading_name ?? $business->name;
    }

    private static function money(Money $money): string
    {
        return $money->getCurrency()->getCurrencyCode().' '.(string) $money->getAmount();
    }
}
