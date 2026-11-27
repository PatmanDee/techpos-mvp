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
     * The currencies offered at onboarding (ADR 0002): USD and ZWG for
     * pricing and cash; ZAR for cash only.
     *
     * @var array<string, array{transactional: bool, smallest_cash_minor: int|null}>
     */
    public const array DEFAULT_CURRENCIES = [
        'USD' => ['transactional' => true, 'smallest_cash_minor' => 100],
        'ZWG' => ['transactional' => true, 'smallest_cash_minor' => 100],
        'ZAR' => ['transactional' => false, 'smallest_cash_minor' => 100],
    ];

    /**
     * @param  array<string, array{transactional: bool, smallest_cash_minor: int|null}>  $currencies
     *                                                                                                Keyed by ISO code, in display order.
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
        public array $currencies = self::DEFAULT_CURRENCIES,
        public string $counterName = 'Till 1',
    ) {}

    /**
     * @return list<string>
     */
    public static function currencyCodes(): array
    {
        return array_keys(self::DEFAULT_CURRENCIES);
    }

    /**
     * Currencies a business may price its sales in.
     *
     * @return list<string>
     */
    public static function baseCurrencyCodes(): array
    {
        return array_keys(array_filter(self::DEFAULT_CURRENCIES, fn (array $settings): bool => $settings['transactional']));
    }
}
