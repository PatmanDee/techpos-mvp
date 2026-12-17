<?php

namespace App\Domain\Payments\Models;

use App\Domain\Payments\CheckResult;
use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The decision in force on a payment (ADR 0036): one row per decided
 * tender, removed when the decision is undone. The history is in
 * payment_checks, so nothing is lost with it.
 *
 * @property string $id
 * @property string $business_id
 * @property string $tender_type
 * @property string $tender_id
 * @property CheckResult $result
 * @property string $check_id
 */
class PaymentCheckState extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = ['tender_type', 'tender_id', 'result', 'check_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['result' => CheckResult::class];
    }
}
