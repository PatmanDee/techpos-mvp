<?php

namespace App\Domain\Tenancy\Data;

use App\Domain\Tenancy\BusinessType;

/**
 * The editable business details (ONB-02). Format checks of the TIN and VAT
 * number happen in the Form Request; they are kept only for VAT-registered
 * businesses.
 */
final readonly class BusinessDetails
{
    public function __construct(
        public string $name,
        public BusinessType $businessType,
        public ?string $tradingName = null,
        public ?string $address = null,
        public bool $vatRegistered = false,
        public ?string $tin = null,
        public ?string $vatNumber = null,
    ) {}

    /**
     * The stored form, in column order.
     *
     * @return array{name: string, trading_name: string|null, address: string|null, business_type: string, vat_registered: bool, tin: string|null, vat_number: string|null}
     */
    public function toColumns(): array
    {
        return [
            'name' => $this->name,
            'trading_name' => $this->tradingName,
            'address' => $this->address,
            'business_type' => $this->businessType->value,
            'vat_registered' => $this->vatRegistered,
            'tin' => $this->vatRegistered ? $this->tin : null,
            'vat_number' => $this->vatRegistered ? $this->vatNumber : null,
        ];
    }
}
