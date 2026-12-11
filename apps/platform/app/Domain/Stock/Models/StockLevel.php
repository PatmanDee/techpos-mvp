<?php

namespace App\Domain\Stock\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A variant's stock on hand in a shop (INV-01, ADR 0027): the sum of its
 * movements, kept by StockLedger::move() and rebuilt by
 * `stock:rebuild-levels`. Never the source of truth: the ledger is.
 *
 * @property string $id
 * @property string $business_id
 * @property string $store_id
 * @property string $variant_id
 * @property string $quantity Base units, signed, 3 places
 * @property Carbon $last_moved_at
 * @property Carbon|null $updated_at
 */
class StockLevel extends Model
{
    use BelongsToBusiness, HasUuids;

    public const CREATED_AT = null;

    protected $fillable = ['store_id', 'variant_id', 'quantity', 'last_moved_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'last_moved_at' => 'datetime',
        ];
    }
}
