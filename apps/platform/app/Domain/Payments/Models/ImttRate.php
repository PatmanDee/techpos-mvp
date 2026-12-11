<?php

namespace App\Domain\Payments\Models;

use App\Support\Database\AppendOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The national IMTT rate on electronic transactions in a currency, from a
 * given Harare day (PAY-12, spec 6.5, ADR 0019). Global: ZimOrbit keeps one
 * table for every business. Append-only: a change is a new row with a
 * later day.
 *
 * @property string $id
 * @property string $currency
 * @property string $rate_percent
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable $created_at
 */
class ImttRate extends Model
{
    use AppendOnly, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['currency', 'rate_percent', 'effective_from'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate_percent' => 'decimal:4',
            'effective_from' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }
}
