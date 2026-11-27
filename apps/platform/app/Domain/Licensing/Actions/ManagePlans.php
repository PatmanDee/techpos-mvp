<?php

namespace App\Domain\Licensing\Actions;

use App\Domain\Licensing\Data\PlanDefinition;
use App\Domain\Licensing\Models\ModuleDefinition;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use App\Domain\Platform\PlatformAudit;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * ADR 0016: operators add, change and archive plans, and price the
 * add-ons. Modules and limits apply at once to every business on the plan;
 * prices apply to licences written from now on (each licence keeps a copy).
 * Every change is in the operators' audit log.
 */
final readonly class ManagePlans
{
    public function __construct(private PlatformAudit $audit) {}

    public function create(User $operator, PlanDefinition $definition): Plan
    {
        self::assertUsd($definition->price);

        return DB::transaction(function () use ($operator, $definition): Plan {
            $columns = $definition->toColumns();
            $last = Plan::query()->max('position');
            $plan = Plan::query()->create([
                ...$columns,
                'key' => $this->uniqueKey($definition->name),
                'currency' => 'USD',
                'position' => is_int($last) ? $last + 1 : 0,
            ]);

            $this->audit->record($operator, 'plan.created', after: ['key' => $plan->key, ...$columns]);

            return $plan;
        });
    }

    public function update(User $operator, Plan $plan, PlanDefinition $definition): Plan
    {
        self::assertUsd($definition->price);

        return DB::transaction(function () use ($operator, $plan, $definition): Plan {
            $columns = $definition->toColumns();
            $plan->forceFill($columns)->save();

            $this->audit->record($operator, 'plan.updated', after: ['key' => $plan->key, ...$columns]);

            return $plan;
        });
    }

    /**
     * No longer offered for new or changed licences. Businesses already on
     * the plan keep it until an operator moves them.
     */
    public function archive(User $operator, Plan $plan): Plan
    {
        if ($plan->archived_at !== null) {
            return $plan;
        }

        return DB::transaction(function () use ($operator, $plan): Plan {
            $plan->forceFill(['archived_at' => now()])->save();
            $this->audit->record($operator, 'plan.archived', after: ['key' => $plan->key]);

            return $plan;
        });
    }

    public function setAddOnPrice(User $operator, Module $module, Money $price): ModuleDefinition
    {
        if (! $module->isAddOn()) {
            throw new InvalidArgumentException("{$module->value} is not an add-on.");
        }

        self::assertUsd($price);

        return DB::transaction(function () use ($operator, $module, $price): ModuleDefinition {
            $definition = ModuleDefinition::query()->findOrFail($module->value);
            $definition->forceFill(['price_minor' => $price->getMinorAmount()->toInt()])->save();

            $this->audit->record($operator, 'add_on.price_changed', after: ['module' => $module->value, 'price_minor' => $definition->price_minor]);

            return $definition;
        });
    }

    private function uniqueKey(string $name): string
    {
        $base = Str::limit(Str::slug($name, '_'), 28, '') ?: 'plan';
        $key = $base;

        for ($n = 2; Plan::query()->where('key', $key)->exists(); $n++) {
            $key = "{$base}_{$n}";
        }

        return $key;
    }

    private static function assertUsd(Money $price): void
    {
        if ($price->getCurrency()->getCurrencyCode() !== 'USD' || $price->isNegative()) {
            throw new InvalidArgumentException('Plans and add-ons are priced in USD, zero or more.');
        }
    }
}
