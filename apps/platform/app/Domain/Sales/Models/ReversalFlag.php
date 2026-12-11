<?php

namespace App\Domain\Sales\Models;

use App\Domain\Sales\ReversalFlagReason;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something the server found about an uploaded refund or void (LPV-07,
 * ADR 0026). The refund or void is kept as recorded; the flag is for the
 * owner. A later finding, such as the original sale arriving, is a new row.
 *
 * @property string $id
 * @property string $business_id
 * @property string $subject_type refund | void
 * @property string $subject_id
 * @property ReversalFlagReason $reason
 * @property array<string, mixed> $details
 * @property Carbon $created_at
 */
class ReversalFlag extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    public const REFUND = 'refund';

    public const VOID = 'void';

    protected $fillable = ['subject_type', 'subject_id', 'reason', 'details'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => ReversalFlagReason::class,
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
