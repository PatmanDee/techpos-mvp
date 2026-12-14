<?php

namespace App\Domain\Customers\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Customers\ConsentPurpose;
use App\Domain\Customers\ConsentSource;
use App\Domain\Customers\Models\Customer;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Sync\UploadRefusal;
use Carbon\CarbonImmutable;

/**
 * POS-07, CUS-01, CUS-02, ADR 0031, ADR 0006: a customer and their consent
 * as a till uploads them. Tills only add (PUT); the server never refuses a
 * customer for their phone. When the phone already belongs to a customer
 * (another till added them first, or they are archived), the new row is
 * kept without the phone and merged into that customer, and flagged
 * `duplicate_phone`: its sales and consent count there. A consent is
 * stored against the customer it ends up with, and the newest of each
 * purpose by device time is the one in force. Works in the device's
 * business.
 */
final readonly class RecordTillCustomer
{
    public const string DUPLICATE_PHONE = 'duplicate_phone';

    public function __construct(private Audit $audit, private ManageCustomers $customers) {}

    /**
     * @param  array<string, mixed>  $data  Validated by SyncTable::Customers.
     * @return list<string> The flags.
     */
    public function customer(Device $device, string $id, array $data, CarbonImmutable $at): array
    {
        $phone = PhoneNumber::parse(self::text($data['phone']) ?? '')->e164;
        $membership = self::text($data['created_by_membership_id'] ?? null);
        $holder = Customer::query()->where('phone', $phone)->lockForUpdate()->first();

        $customer = new Customer([
            'name' => trim(self::text($data['name']) ?? ''),
            'phone' => $holder === null ? $phone : null,
            'tin' => self::text($data['tin'] ?? null),
            'vat_number' => self::text($data['vat_number'] ?? null),
        ]);
        $customer->id = $id;
        $customer->forceFill([
            'created_via' => 'till',
            'created_by_membership_id' => $membership !== null && Membership::query()->whereKey($membership)->exists() ? $membership : null,
            'device_id' => $device->id,
            'device_created_at' => $at,
            'merged_into_id' => $holder?->id,
        ])->save();

        if ($holder === null) {
            $this->audit->record('customer.created', $customer, after: ['via' => 'till']);

            return [];
        }

        $this->audit->record('customer.merged', $holder, after: ['merged_id' => $customer->id]);

        return [self::DUPLICATE_PHONE];
    }

    /**
     * @param  array<string, mixed>  $data  Validated by SyncTable::CustomerConsents.
     * @return list<string>|UploadRefusal
     */
    public function consent(Device $device, string $id, array $data, CarbonImmutable $at): array|UploadRefusal
    {
        $customer = Customer::query()->find(self::text($data['customer_id']));

        if ($customer === null) {
            return UploadRefusal::UnknownCustomer;
        }

        $root = $customer->merged_into_id === null ? $customer : Customer::query()->findOrFail($customer->merged_into_id);
        $membership = self::text($data['membership_id'] ?? null);

        $this->customers->addConsent(
            $root,
            ConsentPurpose::from((string) self::text($data['purpose'])),
            $data['granted'] === true,
            ConsentSource::Till,
            $membership !== null && Membership::query()->whereKey($membership)->exists() ? $membership : null,
            $device->id,
            $at,
            $id,
        );

        // An erased customer keeps the record of what a till sent, but
        // consent is not given back to them.
        if ($root->erased_at === null) {
            $this->customers->refreshConsents($root);
        }

        return [];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
