<?php

namespace App\Domain\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * First guard (ADR 0003): limits every query on a tenant model to the
 * current business. Without a business context it matches nothing.
 *
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
final class BusinessScope implements Scope
{
    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $businessId = app(TenantContext::class)->businessId();

        if ($businessId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('business_id'), $businessId);
    }
}
