<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A shop location (LOC-01). Its code is the first part of every receipt
 * number issued there (e.g. HRE1).
 *
 * @property string $id
 * @property string $business_id
 * @property string $name
 * @property string $code
 * @property string|null $address
 * @property Carbon|null $archived_at
 */
class Store extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['name', 'code', 'address', 'business_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    /**
     * @return HasMany<Counter, $this>
     */
    public function counters(): HasMany
    {
        return $this->hasMany(Counter::class);
    }
}
