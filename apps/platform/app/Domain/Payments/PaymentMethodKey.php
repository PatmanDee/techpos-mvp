<?php

namespace App\Domain\Payments;

use App\Domain\Money\Settlement\TenderKind;

/**
 * The built-in payment methods (PAY-01, PAY-05 to PAY-08, ADR 0019). Their
 * keys never change: tenders, sync, FDMS and reconciliation refer to them.
 * A business turns them on or off and chooses their currencies, but never
 * renames or removes them.
 */
enum PaymentMethodKey: string
{
    case Cash = 'cash';
    case Card = 'card';
    case BankTransfer = 'bank_transfer';
    case EcoCash = 'ecocash';
    case OneMoney = 'onemoney';
    case Account = 'account';
    case StoreCredit = 'store_credit';

    public function label(): string
    {
        return match ($this) {
            self::Cash => __('Cash'),
            self::Card => __('Card'),
            self::BankTransfer => __('Bank transfer'),
            self::EcoCash => __('EcoCash'),
            self::OneMoney => __('OneMoney'),
            self::Account => __('Account (credit)'),
            self::StoreCredit => __('Store credit'),
        };
    }

    public function kind(): TenderKind
    {
        return match ($this) {
            self::Cash => TenderKind::Cash,
            self::Account => TenderKind::Account,
            self::StoreCredit => TenderKind::Wallet,
            default => TenderKind::Electronic,
        };
    }

    /** Cash, card, bank transfer and EcoCash are on for a new business. */
    public function enabledByDefault(): bool
    {
        return in_array($this, [self::Cash, self::Card, self::BankTransfer, self::EcoCash], true);
    }

    /** Electronic methods ask for the slip, transfer or merchant-code reference by default (PAY-05, PAY-06, PAY-10). */
    public function needsReferenceByDefault(): bool
    {
        return $this->kind() === TenderKind::Electronic;
    }

    /** ADR 0036: mobile money is checked against the provider from the start; a business may add the others. */
    public function checkedByDefault(): bool
    {
        return $this === self::EcoCash || $this === self::OneMoney;
    }

    /** Cash takes every accepted currency; the others only those the business sells in. */
    public function takesEveryCurrencyByDefault(): bool
    {
        return $this === self::Cash;
    }

    /**
     * @return list<string>
     */
    public static function labels(): array
    {
        return array_map(fn (self $key): string => $key->label(), self::cases());
    }
}
