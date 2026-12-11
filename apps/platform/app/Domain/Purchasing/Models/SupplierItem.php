<?php

namespace App\Domain\Purchasing\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An item a supplier sells (SUP-02, ADR 0028): the supplier's own code and
 * the pack last bought, learned from each receipt.
 *
 * @property string $id
 * @property string $business_id
 * @property string $supplier_id
 * @property string $variant_id
 * @property string|null $supplier_code
 * @property string|null $pack_id
 * @property Carbon $last_received_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SupplierItem extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['supplier_id', 'variant_id', 'supplier_code', 'pack_id', 'last_received_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_received_at' => 'datetime',
        ];
    }
}
