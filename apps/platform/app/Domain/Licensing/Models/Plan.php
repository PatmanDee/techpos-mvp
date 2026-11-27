<?php

namespace App\Domain\Licensing\Models;

use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Limit;
use App\Domain\Licensing\Module;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A named bundle of modules with limits and a USD price per shop per month
 * (ADR 0016). Global: it belongs to no business, and only operators change
 * it. Changes to modules and limits apply at once to every business on the
 * plan; each licence keeps its own copy of the price.
 *
 * @property string $id
 * @property string $key
 * @property string $name
 * @property int $price_minor
 * @property string $currency
 * @property list<string> $modules
 * @property int|null $max_shops
 * @property int|null $max_devices
 * @property int|null $max_staff
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 */
class Plan extends Model
{
    use HasUuids;

    protected $fillable = ['key', 'name', 'price_minor', 'currency', 'modules', 'max_shops', 'max_devices', 'max_staff', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'modules' => 'array',
            'max_shops' => 'integer',
            'max_devices' => 'integer',
            'max_staff' => 'integer',
            'position' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Modules may have changed for every business on the plan.
        static::saved(fn () => Entitlements::forgetResolved());
    }

    public function price(): Money
    {
        return Money::ofMinor($this->price_minor, $this->currency);
    }

    /**
     * The plan's modules in enum order; Core is always among them.
     *
     * @return list<Module>
     */
    public function modules(): array
    {
        return Module::fromKeys([Module::Core->value, ...$this->modules]);
    }

    public function limit(Limit $limit): ?int
    {
        $value = $this->getAttribute($limit->column());

        return is_int($value) ? $value : null;
    }

    /**
     * Plans offered for new and changed licences, in display order.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOffered(Builder $query): Builder
    {
        return $query->whereNull('archived_at')->orderBy('position');
    }
}
