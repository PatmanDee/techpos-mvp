<?php

namespace App\Domain\Currency\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Money\PricingMode;
use App\Domain\Tenancy\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * CUR-04, ADR 0018: typed prices in each currency, or prices worked out
 * from the main currency at the shop rate. No price is changed: typed
 * prices stay and, in the derived mode, override the worked-out ones.
 * Audited.
 */
final readonly class SetPricingMode
{
    public function __construct(private Audit $audit) {}

    public function handle(Business $business, PricingMode $mode): void
    {
        $before = $business->pricing_mode;

        if ($before === $mode) {
            return;
        }

        DB::transaction(function () use ($business, $before, $mode): void {
            $business->forceFill(['pricing_mode' => $mode])->save();

            $this->audit->record('business.pricing_mode_changed', $business, before: ['mode' => $before->value], after: ['mode' => $mode->value]);
        });
    }
}
