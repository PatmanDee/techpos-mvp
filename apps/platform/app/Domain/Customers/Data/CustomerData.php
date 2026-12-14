<?php

namespace App\Domain\Customers\Data;

/**
 * A customer's profile as the form sends it (CUS-01, CUS-04, ADR 0031),
 * cleaned: blank fields are null and the phone is in E.164.
 */
final readonly class CustomerData
{
    public function __construct(
        public string $name,
        public string $phone,
        public ?string $email = null,
        public ?string $address = null,
        public ?string $tin = null,
        public ?string $vatNumber = null,
        public ?string $notes = null,
        public ?string $groupId = null,
        public ?string $priceLevelId = null,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toAttributes(): array
    {
        return [
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'tin' => $this->tin,
            'vat_number' => $this->vatNumber,
            'notes' => $this->notes,
            'customer_group_id' => $this->groupId,
            'price_level_id' => $this->priceLevelId,
        ];
    }
}
