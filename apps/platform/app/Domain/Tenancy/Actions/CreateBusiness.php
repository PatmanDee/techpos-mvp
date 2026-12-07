<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Actions\ManagePriceLevels;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Domain\Identity\SystemRole;
use App\Domain\Licensing\Actions\ManageLicence;
use App\Domain\Licensing\Data\LicenceTerms;
use App\Domain\Payments\Actions\ManagePaymentMethods;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Creates a business with its currencies, the system roles, the owner's
 * membership, a first store, a first counter (ONB-02 to ONB-04), the
 * built-in payment methods (ADR 0019) and its
 * first licence (ADR 0016): the operator's terms, or the default trial.
 *
 * Leaves the tenant context set to the new business.
 */
final readonly class CreateBusiness
{
    public function __construct(
        private TenantContext $tenant,
        private Audit $audit,
        private ManageLicence $licences,
        private ManagePriceLevels $priceLevels,
        private ManagePaymentMethods $paymentMethods,
    ) {}

    public function handle(User $owner, NewBusiness $data, ?LicenceTerms $licence = null, ?User $operator = null): Business
    {
        $this->validate($data);

        return DB::transaction(function () use ($owner, $data, $licence, $operator): Business {
            $id = (string) Str::uuid7();

            // Row-level security only allows writes for the current business.
            $this->tenant->setBusiness($id);
            $this->tenant->setUser($owner->id);

            $business = Business::query()->create([
                'id' => $id,
                'name' => $data->name,
                'trading_name' => $data->tradingName,
                'address' => $data->address,
                'business_type' => $data->businessType,
                'vat_registered' => $data->vatRegistered,
                'tin' => $data->vatRegistered ? $data->tin : null,
                'vat_number' => $data->vatRegistered ? $data->vatNumber : null,
                'base_currency' => $data->baseCurrency,
            ]);

            $position = 0;
            foreach ($data->currencies as $code => $settings) {
                BusinessCurrency::query()->create([
                    'currency' => $code,
                    'is_transaction_currency' => $settings['transactional'],
                    'smallest_cash_minor' => $settings['smallest_cash_minor'],
                    'position' => $position++,
                ]);
            }

            $roles = [];
            foreach (SystemRole::cases() as $systemRole) {
                $roles[$systemRole->value] = Role::query()->create([
                    'key' => $systemRole,
                    'name' => $systemRole->label(),
                    'permissions' => array_map(fn (Permission $p): string => $p->value, $systemRole->permissions()),
                    'limits' => $systemRole->limits(),
                ]);
            }

            Membership::query()->create([
                'user_id' => $owner->id,
                'role_id' => $roles[SystemRole::Owner->value]->id,
            ]);

            $store = Store::query()->create(['name' => $data->storeName, 'code' => $data->storeCode]);
            Counter::query()->create(['store_id' => $store->id, 'name' => $data->counterName]);

            // Retail and Wholesale (PRD-09, ADR 0017).
            $this->priceLevels->seed();

            // Cash, card, bank transfer, EcoCash and the others (ADR 0019).
            $this->paymentMethods->seed();

            $this->audit->record('business.created', $business, after: [
                'name' => $business->name,
                'vat_registered' => $business->vat_registered,
                'base_currency' => $business->base_currency,
                'currencies' => array_keys($data->currencies),
            ]);

            $this->licences->start($business, $licence ?? LicenceTerms::trial(vatRegistered: $data->vatRegistered), $operator);

            return $business;
        });
    }

    private function validate(NewBusiness $data): void
    {
        if (preg_match('/^[A-Z0-9]{1,8}$/D', $data->storeCode) !== 1) {
            throw new InvalidArgumentException('A store code is 1 to 8 uppercase letters or digits.');
        }

        if (! isset($data->currencies[$data->baseCurrency]) || ! $data->currencies[$data->baseCurrency]['transactional']) {
            throw new InvalidArgumentException('The base currency must be enabled for pricing.');
        }

        if ($data->vatRegistered && ($data->tin === null || $data->vatNumber === null)) {
            throw new InvalidArgumentException('A VAT-registered business needs a TIN and a VAT number.');
        }
    }
}
