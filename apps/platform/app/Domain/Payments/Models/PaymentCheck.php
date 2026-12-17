<?php

namespace App\Domain\Payments\Models;

use App\Domain\Payments\CheckResult;
use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One decision on an electronic payment (PAY-10, ADR 0036). Append-only
 * (ADR 0004): taking a decision back is another row that names it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $tender_type
 * @property string $tender_id
 * @property CheckResult $result
 * @property string $reason
 * @property string|null $undoes_id
 * @property string|null $membership_id
 * @property Carbon $created_at
 */
class PaymentCheck extends Model
{
    use AppendOnly, BelongsToBusiness, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['tender_type', 'tender_id', 'result', 'reason', 'undoes_id', 'membership_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['result' => CheckResult::class, 'created_at' => 'datetime'];
    }
}
