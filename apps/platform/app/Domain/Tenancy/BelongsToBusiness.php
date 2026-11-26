<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For every tenant-owned model (ADR 0003): scopes queries to the current
 * business, fills business_id on create, and refuses to create or move a
 * row into another business.
 *
 * @property string $business_id
 *
 * @mixin Model
 */
trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope(new BusinessScope);

        static::creating(function (Model $model): void {
            $current = app(TenantContext::class)->requireBusinessId();
            $given = $model->getAttribute('business_id');

            if ($given === null) {
                $model->setAttribute('business_id', $current);
            } elseif ($given !== $current) {
                throw CrossTenantAccess::foreignWrite($model::class);
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('business_id')) {
                throw CrossTenantAccess::foreignWrite($model::class);
            }
        });
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
