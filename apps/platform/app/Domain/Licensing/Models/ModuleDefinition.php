<?php

namespace App\Domain\Licensing\Models;

use App\Domain\Licensing\Module;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A module as ZimOrbit sells it (ADR 0016). Global. Add-ons carry a USD
 * price per month, per device (Fiscal) or per business (Messaging); the
 * other modules come with a plan and have no price of their own.
 *
 * @property string $key
 * @property int|null $price_minor
 * @property string $currency
 * @property string|null $price_unit
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ModuleDefinition extends Model
{
    public const string PER_DEVICE = 'device';

    public const string PER_BUSINESS = 'business';

    protected $table = 'modules';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'price_minor', 'currency', 'price_unit', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'position' => 'integer',
        ];
    }

    public function module(): Module
    {
        return Module::from($this->key);
    }

    public function price(): ?Money
    {
        return $this->price_minor === null ? null : Money::ofMinor($this->price_minor, $this->currency);
    }
}
