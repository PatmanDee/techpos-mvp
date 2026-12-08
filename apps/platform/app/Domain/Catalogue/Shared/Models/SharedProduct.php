<?php

namespace App\Domain\Catalogue\Shared\Models;

use App\Domain\Catalogue\Shared\SharedName;
use App\Domain\Catalogue\Shared\SharedProductSource;
use App\Domain\Catalogue\Shared\SharedProductStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An entry in the shared barcode catalogue (MIG-01, ADR 0023). Global, like
 * the VAT rates: identity only, never prices, stock or which business
 * sells it. Only operators change entries, except that businesses agreeing
 * publish a new one.
 *
 * @property string $id
 * @property string $barcode
 * @property string $name
 * @property string|null $brand
 * @property string|null $size
 * @property string|null $category_name
 * @property SharedProductStatus $status
 * @property SharedProductSource $source
 * @property string|null $reviewed_by_user_id
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SharedProduct extends Model
{
    use HasUuids;

    protected $table = 'catalogue_products';

    protected $fillable = ['barcode', 'name', 'brand', 'size', 'category_name', 'status', 'source', 'reviewed_by_user_id', 'reviewed_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SharedProductStatus::class,
            'source' => SharedProductSource::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function prefillName(): string
    {
        return SharedName::prefill($this->name, $this->brand, $this->size);
    }

    /**
     * What the operators' audit log keeps of an entry.
     *
     * @return array{name: string, brand: string|null, size: string|null, category_name: string|null, status: string}
     */
    public function auditFields(): array
    {
        return [
            'name' => $this->name,
            'brand' => $this->brand,
            'size' => $this->size,
            'category_name' => $this->category_name,
            'status' => $this->status->value,
        ];
    }
}
