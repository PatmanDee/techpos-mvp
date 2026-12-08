<?php

namespace App\Domain\Platform;

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Licensing\Data\LicenceTerms;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\LicenceState;
use App\Domain\Licensing\LicenceStatus;
use App\Domain\Licensing\Models\ModuleDefinition;
use App\Domain\Licensing\Module;
use App\Domain\Money\SubscriptionCharge;
use App\Domain\Platform\Actions\IssueFirstPassword;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use Brick\Money\Money;
use Illuminate\Support\Carbon;

/**
 * The operator console's view of its clients (ADR 0015, ADR 0016): owner,
 * licence, and basic health. Everything inside a business is read in that
 * business's own context, as a normal request would.
 *
 * @phpstan-type Summary array{
 *     id: string,
 *     name: string,
 *     created_at: string|null,
 *     owner: array{name: string, phone: string|null, waiting_for_first_sign_in: bool, two_factor: bool}|null,
 *     shops: int,
 *     devices: int,
 *     plan: string,
 *     status: string,
 *     ends_on: string|null,
 *     days_left: int|null,
 *     grace_days_left: int|null,
 *     health: array{devices: int, staff: int, last_sync_at: string|null, last_seen_at: string|null}
 * }
 */
final readonly class ClientDirectory
{
    /** The console's filters. */
    public const array FILTERS = ['ending_soon', 'grace', 'suspended'];

    public function __construct(
        private TenantContext $tenant,
        private Entitlements $entitlements,
    ) {}

    /**
     * @return list<Summary>
     */
    public function all(): array
    {
        return array_values(Business::query()
            ->orderBy('created_at')
            // Two clients made in the same second keep the order they were made in.
            ->orderBy('id')
            ->get()
            ->map(fn (Business $business): array => $this->summary($business))
            ->all());
    }

    /**
     * @param  Summary  $client
     */
    public static function matches(array $client, string $filter): bool
    {
        $endingSoon = LicenceTerms::config('ending_soon_days', 14);

        return match ($filter) {
            'ending_soon' => in_array($client['status'], [LicenceStatus::Trial->value, LicenceStatus::Active->value], true)
                && $client['days_left'] !== null && $client['days_left'] <= $endingSoon,
            'grace' => $client['status'] === LicenceStatus::Grace->value,
            'suspended' => $client['status'] === LicenceStatus::Suspended->value,
            default => true,
        };
    }

    /**
     * @return Summary
     */
    public function summary(Business $business): array
    {
        $owner = IssueFirstPassword::ownerOf($this->tenant, $business);
        $state = $this->entitlements->state($business->id);

        $health = $this->tenant->runAs($business->id, fn (): array => [
            'shops' => Store::query()->whereNull('archived_at')->count(),
            'devices' => Device::query()->where('status', Device::ACTIVE)->count(),
            'staff' => Membership::query()->whereNull('deactivated_at')->count(),
            'last_sync_at' => self::latest(Device::query()->max('last_sync_at')),
            'last_seen_at' => self::latest(Membership::query()->max('last_seen_at')),
        ]);

        return [
            'id' => $business->id,
            'name' => $business->trading_name ?? $business->name,
            'created_at' => $business->created_at?->toIso8601String(),
            'owner' => $owner === null ? null : [
                'name' => $owner->name,
                'phone' => $owner->phone,
                'waiting_for_first_sign_in' => $owner->must_change_password,
                'two_factor' => $owner->two_factor_confirmed_at !== null,
            ],
            'shops' => $health['shops'],
            'devices' => $health['devices'],
            'plan' => $state->plan->name,
            'status' => $state->status->value,
            'ends_on' => $state->licence->ends_on?->toDateString(),
            'days_left' => $state->daysLeft,
            'grace_days_left' => $state->graceDaysLeft,
            'health' => [
                'devices' => $health['devices'],
                'staff' => $health['staff'],
                'last_sync_at' => $health['last_sync_at'],
                'last_seen_at' => $health['last_seen_at'],
            ],
        ];
    }

    /**
     * What the client's licence costs a month, at the prices stored on it:
     * the plan per active shop, Fiscal per active device, other add-ons
     * once per business.
     */
    public function monthlyCharge(LicenceState $state, int $shops, int $devices): Money
    {
        $licence = $state->licence;
        $units = ModuleDefinition::query()->pluck('price_unit', 'key');
        $addOns = [];

        foreach ($licence->addOns() as $module) {
            $price = $licence->add_on_prices[$module->value] ?? 0;
            $quantity = $units->get($module->value) === ModuleDefinition::PER_DEVICE ? $devices : 1;
            $addOns[] = [Money::ofMinor($price, $licence->currency), $quantity];
        }

        return SubscriptionCharge::monthly(Money::ofMinor($licence->plan_price_minor, $licence->currency), $shops, $addOns);
    }

    /**
     * @return list<array{key: string, price: string|null, price_unit: string|null}>
     */
    public static function addOns(): array
    {
        $definitions = ModuleDefinition::query()->whereIn('key', Module::keys(Module::addOns()))->orderBy('position')->get();

        return array_values($definitions->map(fn (ModuleDefinition $definition): array => [
            'key' => $definition->key,
            'price' => $definition->price() === null ? null : (string) $definition->price()->getAmount(),
            'price_unit' => $definition->price_unit,
        ])->all());
    }

    private static function latest(mixed $value): ?string
    {
        return is_string($value) ? Carbon::parse($value)->toIso8601String() : null;
    }
}
