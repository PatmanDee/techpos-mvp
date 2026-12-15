<?php

namespace App\Domain\Shifts\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use App\Support\Database\AppendOnly;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * One note or coin counted, or a loose amount (SHF-05, ADR 0034).
 *
 * @property string $id
 * @property string $business_id
 * @property string $count_id
 * @property int $position
 * @property string $currency
 * @property int $denomination_minor
 * @property int $quantity
 * @property bool $loose
 */
class ShiftCountLine extends Model
{
    use AppendOnly, BelongsToBusiness;

    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'denomination_minor' => 'integer',
            'quantity' => 'integer',
            'loose' => 'boolean',
        ];
    }

    /**
     * @return array{0: Money, 1: int}
     */
    public function asCountLine(): array
    {
        return [Money::ofMinor($this->denomination_minor, $this->currency), $this->quantity];
    }
}
