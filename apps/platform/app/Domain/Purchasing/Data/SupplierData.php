<?php

namespace App\Domain\Purchasing\Data;

/**
 * A supplier as the form sends it (SUP-01, ADR 0028), cleaned: blank
 * fields are null and the WhatsApp number is in E.164.
 */
final readonly class SupplierData
{
    public function __construct(
        public string $name,
        public ?string $contactName = null,
        public ?string $phone = null,
        public ?string $whatsapp = null,
        public ?string $email = null,
        public ?string $address = null,
        public ?int $termsDays = null,
        public ?string $currency = null,
        public ?string $vatNumber = null,
        public ?string $note = null,
    ) {}

    /**
     * @return array<string, string|int|null>
     */
    public function toAttributes(): array
    {
        return [
            'name' => $this->name,
            'contact_name' => $this->contactName,
            'phone' => $this->phone,
            'whatsapp' => $this->whatsapp,
            'email' => $this->email,
            'address' => $this->address,
            'terms_days' => $this->termsDays,
            'currency' => $this->currency,
            'vat_number' => $this->vatNumber,
            'note' => $this->note,
        ];
    }
}
