<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A till position inside a store (DEV-01, DEV-04), used for reporting.
 * Receipt prefixes come from the device, not the counter, because several
 * devices may share a counter (ADR 0010).
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $name
 * @property Carbon|null $archived_at
 */
class Counter extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['store_id', 'name'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
