<?php

namespace App\Domain\Catalogue\Models;

use App\Domain\Tenancy\BelongsToBusiness;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One uploaded CSV file of products (MIG-03, ADR 0022): previewed, then
 * imported once, or expired after a week without importing. The results
 * hold the counts, each row's outcome and the bad rows' cells.
 *
 * @property string $id
 * @property string $business_id
 * @property string $file_name
 * @property string|null $path
 * @property int $rows
 * @property string $status previewed | imported | expired
 * @property array<string, mixed>|null $results
 * @property string|null $created_by_user_id
 * @property Carbon|null $imported_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ProductImport extends Model
{
    use BelongsToBusiness, HasUuids;

    public const string PREVIEWED = 'previewed';

    public const string IMPORTED = 'imported';

    public const string EXPIRED = 'expired';

    protected $fillable = ['file_name', 'path', 'rows', 'status', 'results', 'created_by_user_id', 'imported_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rows' => 'integer',
            'results' => 'array',
            'imported_at' => 'datetime',
        ];
    }
}
