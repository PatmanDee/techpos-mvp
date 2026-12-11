<?php

namespace App\Console\Commands;

use App\Domain\Stock\StockLedger;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * ADR 0027: rebuilds stock_levels from the stock ledger, business by
 * business. Levels are a running total, so this is always safe to run.
 */
class RebuildStockLevels extends Command
{
    protected $signature = 'stock:rebuild-levels';

    protected $description = 'Rebuild every stock level from the stock movements';

    public function handle(TenantContext $tenant, StockLedger $ledger): int
    {
        $tenant->setPlatformOperator(true);

        try {
            $businesses = Business::query()->pluck('id')->all();
        } finally {
            $tenant->setPlatformOperator(false);
        }

        $levels = 0;

        foreach ($businesses as $businessId) {
            if (is_string($businessId)) {
                $levels += $tenant->runAs($businessId, fn (): int => $ledger->rebuild());
            }
        }

        $this->info("Rebuilt {$levels} stock levels.");

        return self::SUCCESS;
    }
}
