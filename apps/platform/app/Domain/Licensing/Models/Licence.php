<?php

namespace App\Domain\Licensing\Models;

use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\LicenceChange;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a business's licence (ADR 0016): its plan, add-ons, dates,
 * grace days and an operator's suspension. Append-only (ADR 0004): a change
 * is a new version, and the highest version is the current licence. Each
 * version keeps a copy of the prices at the time it was written.
 *
 * @property string $id
 * @property string $business_id
 * @property int $version
 * @property string $plan_id
 * @property list<string> $add_ons
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property int $grace_days
 * @property bool $is_trial
 * @property CarbonImmutable|null $suspended_at
 * @property int $plan_price_minor
 * @property array<string, int> $add_on_prices
 * @property string $currency
 * @property LicenceChange $change_type
 * @property string|null $note
 * @property string|null $created_by_user_id
 * @property CarbonImmutable $created_at
 * @property-read Plan $plan
 */
class Licence extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'business_licences';

    protected $fillable = [
        'version', 'plan_id', 'add_ons', 'starts_on', 'ends_on', 'grace_days', 'is_trial', 'suspended_at',
        'plan_price_minor', 'add_on_prices', 'currency', 'change_type', 'note', 'created_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'add_ons' => 'array',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'grace_days' => 'integer',
            'is_trial' => 'boolean',
            'suspended_at' => 'immutable_datetime',
            'plan_price_minor' => 'integer',
            'add_on_prices' => 'array',
            'change_type' => LicenceChange::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(fn () => Entitlements::forgetResolved());
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * The current business's licence: its highest version.
     */
    public static function current(): ?self
    {
        return self::query()->with('plan')->orderByDesc('version')->first();
    }

    /**
     * @return list<Module>
     */
    public function addOns(): array
    {
        return Module::fromKeys($this->add_ons);
    }
}
