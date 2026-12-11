<?php

namespace App\Domain\Tax\Models;

use App\Domain\Tax\TaxCategory;
use App\Support\Database\AppendOnly;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A national VAT rate from a given day (TAX-03, ADR 0017). Global: ZimOrbit
 * keeps one table for every business. Append-only: a change is a new row
 * with a later effective date.
 *
 * @property string $id
 * @property TaxCategory $category
 * @property string $rate_percent
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable $created_at
 */
class TaxRate extends Model
{
    use AppendOnly, HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['category', 'rate_percent', 'effective_from'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => TaxCategory::class,
            'rate_percent' => 'decimal:4',
            'effective_from' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }
}
