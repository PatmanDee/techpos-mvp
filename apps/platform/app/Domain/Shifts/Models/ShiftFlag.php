<?php

namespace App\Domain\Shifts\Models;

use App\Domain\Shifts\ShiftFlagReason;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something wrong with a till's shift, count or cash event (ADR 0034). The
 * row is kept; the flag is for the owner to review.
 *
 * @property string $id
 * @property string $business_id
 * @property string|null $shift_id
 * @property string $source_type
 * @property string $source_id
 * @property ShiftFlagReason $reason
 * @property array<string, mixed> $details
 * @property Carbon $created_at
 */
class ShiftFlag extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['shift_id', 'source_type', 'source_id', 'reason', 'details'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => ShiftFlagReason::class,
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
