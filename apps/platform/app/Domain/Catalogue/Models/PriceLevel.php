<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A price level (PRD-09): Retail and Wholesale are built in, custom ones may
 * be added. Retail is the price whenever no other level applies, so it is
 * never archived.
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $key
 * @property string $name
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $archived_at
 */
class PriceLevel extends Model
{
    use BelongsToBusiness, HasUuids;

    public const string RETAIL = 'retail';

    public const string WHOLESALE = 'wholesale';

    protected $fillable = ['key', 'name', 'position'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    public function isRetail(): bool
    {
        return $this->key === self::RETAIL;
    }
}
