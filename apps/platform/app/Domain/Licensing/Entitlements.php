<?php

namespace App\Domain\Licensing;

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Licensing\Models\Licence;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;
use LogicException;

/**
 * The one place that answers what a business may use (ADR 0016):
 *
 * - "may it use module X": a Pennant feature per module, scoped to the
 *   business id, resolved from the current licence. Pennant's array store
 *   is used, so nothing is stored that could go stale; the value is worked
 *   out once per request or job (Pennant flushes it between them).
 * - "may it add one more shop, device or staff member": the plan's limits
 *   against what is active now.
 *
 * Reads run in the business's own context (ADR 0003), so they work from
 * the operator console and from another business's request alike.
 */
final readonly class Entitlements
{
    public const string STORE = 'array';

    public function __construct(private TenantContext $tenant) {}

    /**
     * Registers one Pennant feature per module. Called once at boot.
     */
    public static function defineFeatures(): void
    {
        foreach (Module::cases() as $module) {
            Feature::store(self::STORE)->define(
                $module->feature(),
                fn (string $businessId): bool => app(self::class)->state($businessId)->has($module),
            );
        }
    }

    /**
     * Forgets resolved modules, after a licence or plan changes.
     */
    public static function forgetResolved(): void
    {
        Feature::store(self::STORE)->flushCache();
    }

    public function state(string $businessId): LicenceState
    {
        return $this->tenant->runAs($businessId, function () use ($businessId): LicenceState {
            $licence = Licence::current() ?? throw new LogicException("Business {$businessId} has no licence.");

            return LicenceState::of($licence, $licence->plan, CarbonImmutable::now());
        });
    }

    public function has(string $businessId, Module $module): bool
    {
        return Feature::store(self::STORE)->for($businessId)->active($module->feature());
    }

    /**
     * @return list<Module>
     */
    public function modules(string $businessId): array
    {
        return array_values(array_filter(Module::cases(), fn (Module $module): bool => $this->has($businessId, $module)));
    }

    /**
     * @return array{shops: array{used: int, max: int|null}, devices: array{used: int, max: int|null}, staff: array{used: int, max: int|null}}
     */
    public function usage(string $businessId): array
    {
        $plan = $this->state($businessId)->plan;
        $used = $this->tenant->runAs($businessId, fn (): array => [
            'shops' => Store::query()->whereNull('archived_at')->count(),
            'devices' => Device::query()->where('status', Device::ACTIVE)->count(),
            'staff' => Membership::query()->whereNull('deactivated_at')->count(),
        ]);

        return [
            'shops' => ['used' => $used['shops'], 'max' => $plan->limit(Limit::Shops)],
            'devices' => ['used' => $used['devices'], 'max' => $plan->limit(Limit::Devices)],
            'staff' => ['used' => $used['staff'], 'max' => $plan->limit(Limit::Staff)],
        ];
    }

    public function canAdd(string $businessId, Limit $limit): bool
    {
        ['used' => $used, 'max' => $max] = $this->usage($businessId)[$limit->value];

        return $max === null || $used < $max;
    }

    /**
     * Refuses one more shop, device or person beyond the plan. Call it inside
     * the transaction that adds it: it locks the business row, so two
     * additions at once cannot both take the last place.
     */
    public function ensureCanAdd(string $businessId, Limit $limit): void
    {
        $this->tenant->runAs($businessId, fn () => Business::query()->whereKey($businessId)->lockForUpdate()->first());

        if ($this->canAdd($businessId, $limit)) {
            return;
        }

        $max = $this->usage($businessId)[$limit->value]['max'] ?? 0;

        throw ValidationException::withMessages(['limit' => match ($limit) {
            Limit::Shops => trans_choice('{1} Your plan allows 1 shop. Ask ZimOrbit about a bigger plan.|[2,*] Your plan allows :count shops. Ask ZimOrbit about a bigger plan.', $max),
            Limit::Devices => trans_choice('{0} Your plan allows no devices. Ask ZimOrbit about a bigger plan.|{1} Your plan allows 1 device. Ask ZimOrbit about a bigger plan.|[2,*] Your plan allows :count devices. Ask ZimOrbit about a bigger plan.', $max),
            Limit::Staff => trans_choice('{1} Your plan allows 1 person. Ask ZimOrbit about a bigger plan.|[2,*] Your plan allows :count people. Ask ZimOrbit about a bigger plan.', $max),
        }]);
    }

    /**
     * Refuses anything that changes data while the business is suspended.
     */
    public function ensureNotSuspended(string $businessId): void
    {
        if ($this->state($businessId)->isSuspended()) {
            throw new LicenceSuspended;
        }
    }
}
