<?php

namespace App\Domain\Demo;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Catalogue\Models\VariantPack;
use App\Domain\Customers\Models\Customer;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentMethodKey;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Business;
use Carbon\CarbonImmutable;
use UnexpectedValueException;

/**
 * The business being filled: who sells, on which till, and what each name in
 * the demo data file became.
 */
final class DemoShop
{
    /** @var array<string, ProductVariant> by SKU */
    public array $variants = [];

    /** @var array<string, DemoRow> the file's row for each SKU */
    public array $items = [];

    /** @var array<string, string> the name on a sale line, by SKU */
    public array $names = [];

    /** @var array<string, Customer> by the file's key */
    public array $customers = [];

    private readonly CarbonImmutable $today;

    public function __construct(
        public readonly Business $business,
        public readonly Device $till,
        public readonly Membership $owner,
        public readonly Membership $cashier,
    ) {
        $this->today = CarbonImmutable::now(TaxRates::TIMEZONE)->startOfDay();
    }

    /**
     * A time on a demo day, in Harare: the file counts days back from today.
     */
    public function at(int $day, string $time): CarbonImmutable
    {
        return $this->today->addDays($day)->setTimeFromTimeString($time);
    }

    public function variant(string $sku): ProductVariant
    {
        return $this->variants[$sku] ?? throw new UnexpectedValueException("No demo product has SKU [{$sku}].");
    }

    public function pack(string $sku, ?string $name): ?VariantPack
    {
        return $name === null ? null : VariantPack::query()->where('variant_id', $this->variant($sku)->id)->where('name', $name)->firstOrFail();
    }

    public function customer(string $key): Customer
    {
        return $this->customers[$key] ?? throw new UnexpectedValueException("No demo customer is called [{$key}].");
    }

    public function method(string $key): PaymentMethod
    {
        return PaymentMethod::query()->where('key', PaymentMethodKey::from($key))->firstOrFail();
    }

    public function level(string $key): PriceLevel
    {
        return PriceLevel::query()->where('key', $key)->firstOrFail();
    }
}
