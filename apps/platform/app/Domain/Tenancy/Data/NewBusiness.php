<?php

namespace App\Domain\Tenancy\Data;

use App\Domain\Tenancy\BusinessType;

/**
 * What onboarding collects to create a business (ONB-02 to ONB-04).
 * Format validation of TIN and VAT numbers happens in the Form Request.
 */
final readonly class NewBusiness
{
    /**
     * @param  array<string, array{transactional: bool, smallest_cash_minor: int|null}>  $currencies
     *                                                                                                Keyed by ISO code. Defaults: USD and ZWG for pricing and cash; ZAR for cash only.
     */
    public function __construct(
        public string $name,
        public BusinessType $businessType,
        public string $storeName,
        public string $storeCode,
        public ?string $tradingName = null,
        public ?string $address = null,
        public bool $vatRegistered = false,
        public ?string $tin = null,
        public ?string $vatNumber = null,
        public string $baseCurrency = 'USD',
        public array $currencies = [
            'USD' => ['transactional' => true, 'smallest_cash_minor' => 100],
            'ZWG' => ['transactional' => true, 'smallest_cash_minor' => 100],
            'ZAR' => ['transactional' => false, 'smallest_cash_minor' => 100],
        ],
        public string $counterName = 'Till 1',
    ) {}
}
