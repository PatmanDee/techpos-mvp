<?php

namespace App\Domain\Shifts;

use App\Domain\Identity\Permission;

/**
 * Cash in or out of a drawer other than a sale (SHF-02, SHF-04, SHF-10,
 * ADR 0034).
 */
enum CashEventKind: string
{
    case PayIn = 'pay_in';
    case PayOut = 'pay_out';
    /** SHF-04: cash taken to the safe; it leaves the drawer but is not spending. */
    case Drop = 'drop';
    /** SHF-10: the drawer opened without a sale; no cash moves. */
    case NoSale = 'no_sale';

    /** +1 into the drawer, -1 out, 0 for none. */
    public function direction(): int
    {
        return match ($this) {
            self::PayIn => 1,
            self::PayOut, self::Drop => -1,
            self::NoSale => 0,
        };
    }

    public function permission(): Permission
    {
        return match ($this) {
            self::PayIn, self::PayOut => Permission::PayCashInOut,
            self::Drop => Permission::RunShifts,
            self::NoSale => Permission::OpenDrawerNoSale,
        };
    }

    public function auditAction(): string
    {
        return match ($this) {
            self::PayIn => 'cash.paid_in',
            self::PayOut => 'cash.paid_out',
            self::Drop => 'cash.dropped',
            self::NoSale => 'drawer.no_sale',
        };
    }

    /**
     * The cash movement's reason (cash_movements.reason).
     */
    public function movementReason(): string
    {
        return $this->value;
    }
}
