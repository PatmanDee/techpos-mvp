<?php

namespace App\Domain\Customers\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Credit\AccountLedger;
use App\Domain\Customers\ConsentPurpose;
use App\Domain\Customers\ConsentSource;
use App\Domain\Customers\Data\CustomerData;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerConsent;
use App\Domain\Wallet\WalletLedger;
use App\Support\Translation;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CUS-01, CUS-02, CUS-05, ADR 0031: adds, changes, archives, restores and
 * erases customers, and records consent. A phone belongs to one customer
 * in the business, archived customers included. Consent is only ever
 * added to; the customer caches the newest of each purpose. Audit entries
 * name the customer by subject and carry no personal details, so erasing
 * leaves none behind. Works in the current business.
 */
final readonly class ManageCustomers
{
    public function __construct(private Audit $audit, private WalletLedger $wallet, private AccountLedger $account) {}

    /**
     * Adding needs consent to keep the details; the form refuses it
     * otherwise. Messages consent is recorded either way.
     */
    public function create(CustomerData $data, bool $messages, ?string $membershipId): Customer
    {
        return DB::transaction(function () use ($data, $messages, $membershipId): Customer {
            $this->ensurePhoneFree($data->phone);

            $customer = new Customer($data->toAttributes());
            $customer->forceFill(['created_via' => 'backoffice', 'created_by_membership_id' => $membershipId])->save();
            $this->audit->record('customer.created', $customer, after: ['via' => 'backoffice']);

            $now = CarbonImmutable::now();
            $this->addConsent($customer, ConsentPurpose::Details, true, ConsentSource::BackOffice, $membershipId, null, $now);
            $this->addConsent($customer, ConsentPurpose::Messages, $messages, ConsentSource::BackOffice, $membershipId, null, $now);
            $this->refreshConsents($customer);

            return $customer;
        });
    }

    public function update(Customer $customer, CustomerData $data): Customer
    {
        return DB::transaction(function () use ($customer, $data): Customer {
            $this->ensurePhoneFree($data->phone, $customer->id);

            $customer->fill($data->toAttributes());
            $fields = array_values(array_intersect(Customer::PROFILE, array_keys($customer->getDirty())));
            $customer->save();

            if ($fields !== []) {
                $this->audit->record('customer.updated', $customer, after: ['fields' => $fields]);
            }

            return $customer;
        });
    }

    public function archive(Customer $customer): void
    {
        if ($customer->archived_at !== null) {
            return;
        }

        DB::transaction(function () use ($customer): void {
            $customer->forceFill(['archived_at' => now()])->save();
            $this->audit->record('customer.archived', $customer);
        });
    }

    public function restore(Customer $customer): void
    {
        if ($customer->archived_at === null) {
            return;
        }

        DB::transaction(function () use ($customer): void {
            $customer->forceFill(['archived_at' => null])->save();
            $this->audit->record('customer.restored', $customer);
        });
    }

    /**
     * CUS-02: a change of mind, recorded in the back office. Nothing is
     * written when it is what the customer already said.
     */
    public function changeConsent(Customer $customer, ConsentPurpose $purpose, bool $granted, ?string $membershipId): void
    {
        if ($customer->getAttribute($purpose->column()) === $granted) {
            return;
        }

        DB::transaction(function () use ($customer, $purpose, $granted, $membershipId): void {
            $this->addConsent($customer, $purpose, $granted, ConsentSource::BackOffice, $membershipId, null, CarbonImmutable::now());
            $this->refreshConsents($customer);
            $this->audit->record('customer.consent_changed', $customer, after: ['purpose' => $purpose->value, 'granted' => $granted]);
        });
    }

    /**
     * CUS-05: clears every personal field of the customer and of any
     * customer merged into them, frees the phone and withdraws consent.
     * The rows stay, so their sales and the consent history do.
     *
     * ADR 0032: refused while their store credit, or that of anyone merged
     * into them, is not zero in any currency, so no liability loses its
     * owner. Put it right with an adjustment first. ADR 0033: likewise
     * while their credit book account is not zero, owed or in credit.
     *
     * @throws ValidationException
     */
    public function erase(Customer $customer, ?string $membershipId): void
    {
        if ($customer->erased_at !== null) {
            return;
        }

        $open = array_filter($this->wallet->balancesOf($customer), fn (Money $balance): bool => ! $balance->isZero());

        if ($open !== []) {
            $amounts = implode(', ', array_map(fn (Money $m): string => $m->getCurrency()->getCurrencyCode().' '.(string) $m->getAmount(), $open));

            throw ValidationException::withMessages(['confirm' => self::line('backoffice.customers.erase.errors.store_credit', ['name' => $customer->name, 'amounts' => $amounts])]);
        }

        foreach ($this->account->openOf($customer) as $balance) {
            throw ValidationException::withMessages(['confirm' => Translation::line(
                $balance->isPositive() ? 'backoffice.customers.erase.errors.account_owed' : 'backoffice.customers.erase.errors.account_credit',
                ['name' => $customer->name, 'amount' => $balance->getCurrency()->getCurrencyCode().' '.(string) $balance->abs()->getAmount()],
            )]);
        }

        DB::transaction(function () use ($customer, $membershipId): void {
            $now = CarbonImmutable::now();

            foreach ([ConsentPurpose::Details, ConsentPurpose::Messages] as $purpose) {
                $this->addConsent($customer, $purpose, false, ConsentSource::Erasure, $membershipId, null, $now);
            }

            Customer::query()->where('merged_into_id', $customer->id)->get()
                ->each(fn (Customer $merged) => $this->clear($merged, $now));
            $this->clear($customer, $now);

            $this->audit->record('customer.erased', $customer);
        });
    }

    /**
     * Records one consent. The caller refreshes the cache.
     */
    public function addConsent(Customer $customer, ConsentPurpose $purpose, bool $granted, ConsentSource $source, ?string $membershipId, ?string $deviceId, CarbonImmutable $at, ?string $id = null): CustomerConsent
    {
        $consent = new CustomerConsent([
            'customer_id' => $customer->id,
            'purpose' => $purpose,
            'granted' => $granted,
            'source' => $source,
            'wording' => $source === ConsentSource::Erasure ? null : CustomerConsent::WORDING,
            'membership_id' => $membershipId,
            'device_id' => $deviceId,
            'occurred_at' => $at,
        ]);

        if ($id !== null) {
            $consent->id = $id;
        }

        $consent->save();

        return $consent;
    }

    /**
     * The newest consent of each purpose, by when it was given (device time
     * on a till), then by when the server received it, is the one in force.
     */
    public function refreshConsents(Customer $customer): void
    {
        $values = [];

        foreach (ConsentPurpose::cases() as $purpose) {
            $newest = CustomerConsent::query()
                ->where('customer_id', $customer->id)
                ->where('purpose', $purpose->value)
                ->orderByDesc('occurred_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $values[$purpose->column()] = $newest !== null && $newest->granted;
        }

        $customer->forceFill($values)->save();
    }

    private function clear(Customer $customer, CarbonImmutable $now): void
    {
        $customer->forceFill([
            'name' => '',
            'phone' => null,
            'email' => null,
            'address' => null,
            'tin' => null,
            'vat_number' => null,
            'notes' => null,
            'consents_details' => false,
            'consents_messages' => false,
            'erased_at' => $now,
        ])->save();
    }

    private function ensurePhoneFree(string $phone, ?string $except = null): void
    {
        $holder = Customer::query()
            ->where('phone', $phone)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->first();

        if ($holder === null) {
            return;
        }

        throw ValidationException::withMessages(['phone' => __(
            $holder->archived_at === null ? 'backoffice.customers.errors.phone_taken' : 'backoffice.customers.errors.phone_archived',
            ['name' => $holder->name],
        )]);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function line(string $key, array $replace = []): string
    {
        $line = __($key, $replace);

        return is_string($line) ? $line : $key;
    }
}
