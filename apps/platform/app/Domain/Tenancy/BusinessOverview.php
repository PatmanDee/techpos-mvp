<?php

namespace App\Domain\Tenancy;

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Currency\CurrentRates;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;

/**
 * The dashboard's summary of the current business and its setup checklist
 * (ONB-02 to ONB-07, DEV-01, 13.6). Reads the current tenant only.
 */
final readonly class BusinessOverview
{
    public function __construct(
        private Entitlements $entitlements,
        private CurrentRates $rates,
    ) {}

    /**
     * @return array{name: string, trading_name: string|null, vat_registered: bool, tin: string|null, vat_number: string|null, base_currency: string, currencies: list<string>}
     */
    public function summary(Business $business): array
    {
        return [
            'name' => $business->name,
            'trading_name' => $business->trading_name,
            'vat_registered' => $business->vat_registered,
            'tin' => $business->tin,
            'vat_number' => $business->vat_number,
            'base_currency' => $business->base_currency,
            'currencies' => array_values(BusinessCurrency::query()
                ->whereNull('archived_at')
                ->orderBy('position')
                ->pluck('currency')
                ->map(fn (mixed $code): string => is_string($code) ? $code : '')
                ->all()),
        ];
    }

    /**
     * @return array{shops: int, employees: int, devices: int}
     */
    public function counts(): array
    {
        return [
            'shops' => Store::query()->whereNull('archived_at')->count(),
            'employees' => Membership::query()->whereNull('deactivated_at')->count(),
            'devices' => Device::query()->where('status', Device::ACTIVE)->count(),
        ];
    }

    /**
     * What is still to do before the business can sell, in the order a new
     * owner does it: shop, staff, PINs, products, the first till. `staff` is
     * done once anyone besides the first person is active; a one-person shop
     * may skip it, so the dashboard shows it as optional. Every active person
     * needs a PIN, because the PIN is how a till knows who is selling. A
     * business that sells in other currencies needs a rate for each
     * (CUR-02); `rates` is null when it does not apply. A business that sells
     * checks its payment methods, fees and method prices once (ONB-09): the
     * step is done when any payment setting has been saved. `products` is
     * null when the plan has neither selling nor stock (ADR 0017).
     *
     * @return array{details: bool, shop: bool, staff: bool, pins: bool, products: bool|null, device: bool, two_factor: bool, rates: bool|null, payments: bool|null}
     */
    public function checklist(Business $business, User $person): array
    {
        return [
            'details' => $business->address !== null && $business->address !== '',
            'shop' => Store::query()->whereNull('archived_at')->exists(),
            'staff' => Membership::query()->whereNull('deactivated_at')->count() > 1,
            'pins' => ! Membership::query()->whereNull('deactivated_at')->whereNull('pin_hash')->exists(),
            'products' => $this->productsAdded($business),
            'device' => Device::query()->where('status', Device::ACTIVE)->exists(),
            'two_factor' => $person->two_factor_confirmed_at !== null,
            'rates' => $this->ratesSet($business),
            'payments' => $this->paymentsChecked($business),
        ];
    }

    private function productsAdded(Business $business): ?bool
    {
        if (! $this->entitlements->has($business->id, Module::Selling) && ! $this->entitlements->has($business->id, Module::Inventory)) {
            return null;
        }

        return Product::query()->whereNull('archived_at')->exists();
    }

    private function paymentsChecked(Business $business): ?bool
    {
        if (! $this->entitlements->has($business->id, Module::Selling)) {
            return null;
        }

        return AuditLogEntry::query()->where('action', 'like', 'payment%')->exists();
    }

    private function ratesSet(Business $business): ?bool
    {
        $currencies = $this->rates->currencies();

        if ($currencies === [] || ! $this->entitlements->has($business->id, Module::Selling)) {
            return null;
        }

        return count($this->rates->inForce(null)) === count($currencies);
    }
}
