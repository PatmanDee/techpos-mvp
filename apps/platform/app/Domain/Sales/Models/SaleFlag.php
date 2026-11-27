<?php

namespace App\Domain\Sales\Models;

use App\Domain\Sales\SaleFlagReason;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something the server found wrong with an uploaded sale (LPV-07). The sale
 * is kept as the device recorded it; the flag is for the owner to review.
 *
 * @property string $id
 * @property string $business_id
 * @property string $sale_id
 * @property SaleFlagReason $reason
 * @property array<string, mixed> $details
 * @property Carbon $created_at
 */
class SaleFlag extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['sale_id', 'reason', 'details'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => SaleFlagReason::class,
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
