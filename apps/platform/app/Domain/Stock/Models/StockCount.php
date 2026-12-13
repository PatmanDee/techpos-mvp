<?php

namespace App\Domain\Stock\Models;

use App\Domain\Stock\CountKind;
use App\Domain\Stock\CountStatus;
use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stock take in one shop (CNT-01 to CNT-08, ADR 0029). A workflow record,
 * so it is updated as it moves from draft to posted or cancelled; what was
 * counted (entries) and the result (lines) are append-only.
 *
 * @property string $id
 * @property string $business_id
 * @property int $number
 * @property string $store_id
 * @property CountKind $kind
 * @property array{category_ids?: list<string>, supplier_ids?: list<string>, variant_ids?: list<string>, size?: int} $scope
 * @property bool $blind
 * @property string|null $recount_over_quantity Base units, 3 places
 * @property int|null $recount_over_value_minor Base currency
 * @property string|null $note
 * @property CountStatus $status
 * @property string|null $created_by_membership_id
 * @property Carbon|null $started_at
 * @property string|null $started_by_membership_id
 * @property Carbon|null $finished_at
 * @property Carbon|null $posted_at
 * @property string|null $posted_by_membership_id
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_by_membership_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Collection<int, StockCountItem> $items
 * @property-read Collection<int, StockCountLine> $lines
 */
class StockCount extends Model
{
    use BelongsToBusiness, HasUuids;

    protected $fillable = [
        'number', 'store_id', 'kind', 'scope', 'blind', 'recount_over_quantity', 'recount_over_value_minor', 'note',
        'status', 'created_by_membership_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'kind' => CountKind::class,
            'scope' => 'array',
            'blind' => 'boolean',
            'recount_over_quantity' => 'decimal:3',
            'recount_over_value_minor' => 'integer',
            'status' => CountStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * CNT-000012: the number people see and quote.
     */
    public function label(): string
    {
        return self::labelFor($this->number);
    }

    public static function labelFor(int $number): string
    {
        return 'CNT-'.str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @return HasMany<StockCountItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockCountItem::class, 'count_id');
    }

    /**
     * @return HasMany<StockCountLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class, 'count_id');
    }
}
