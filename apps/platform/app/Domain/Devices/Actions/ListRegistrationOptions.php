<?php

namespace App\Domain\Devices\Actions;

use App\Domain\Identity\Actions\CheckPassword;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;

/**
 * DEV-01, ADR 0013: what a phone can be bound to, before it is registered.
 * Checks phone and password only; registering still needs the second factor.
 */
final readonly class ListRegistrationOptions
{
    public function __construct(
        private CheckPassword $checkPassword,
        private TenantContext $tenant,
    ) {}

    /**
     * @return array{
     *     second_factor: 'authenticator'|'phone_code',
     *     businesses: list<array{id: string, name: string, stores: list<array{id: string, name: string, code: string, counters: list<array{id: string, name: string}>}>}>
     * }
     */
    public function handle(string $phone, string $password): array
    {
        $user = $this->checkPassword->handle($phone, $password);
        $this->tenant->setUser($user->id);

        $businessIds = Membership::ownedByUserAcrossBusinesses($user)
            ->whereNull('deactivated_at')
            ->orderBy('id')
            ->pluck('business_id');

        $businesses = [];

        foreach ($businessIds as $businessId) {
            if (! is_string($businessId)) {
                continue;
            }

            $option = $this->tenant->runAs($businessId, function () use ($user): ?array {
                $membership = Membership::query()->with('role', 'business')->where('user_id', $user->id)->first();

                if ($membership === null || ! $membership->can(Permission::ManageDevices)) {
                    return null;
                }

                return $this->option($membership->business);
            });

            if ($option !== null) {
                $businesses[] = $option;
            }
        }

        return [
            'second_factor' => $user->hasEnabledTwoFactorAuthentication() ? 'authenticator' : 'phone_code',
            'businesses' => $businesses,
        ];
    }

    /**
     * @return array{id: string, name: string, stores: list<array{id: string, name: string, code: string, counters: list<array{id: string, name: string}>}>}
     */
    private function option(Business $business): array
    {
        /** @var array<string, list<array{id: string, name: string}>> $counters */
        $counters = [];

        foreach (Counter::query()->whereNull('archived_at')->orderBy('name')->get() as $counter) {
            $counters[$counter->store_id][] = ['id' => $counter->id, 'name' => $counter->name];
        }

        $stores = [];

        foreach (Store::query()->whereNull('archived_at')->orderBy('created_at')->orderBy('code')->get() as $store) {
            $stores[] = [
                'id' => $store->id,
                'name' => $store->name,
                'code' => $store->code,
                'counters' => $counters[$store->id] ?? [],
            ];
        }

        return ['id' => $business->id, 'name' => $business->name, 'stores' => $stores];
    }
}
