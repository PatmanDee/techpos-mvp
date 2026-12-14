<?php

namespace App\Console\Commands;

use App\Domain\Credit\AccountLedger;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * ADR 0033: rebuilds account_balances from the account entries, business
 * by business. Balances are a running total, so this is always safe to run.
 */
class RebuildAccountBalances extends Command
{
    protected $signature = 'credit:rebuild-balances';

    protected $description = 'Rebuild every credit book balance from the account entries';

    public function handle(TenantContext $tenant, AccountLedger $ledger): int
    {
        $tenant->setPlatformOperator(true);

        try {
            $businesses = Business::query()->pluck('id')->all();
        } finally {
            $tenant->setPlatformOperator(false);
        }

        $balances = 0;

        foreach ($businesses as $businessId) {
            if (is_string($businessId)) {
                $balances += $tenant->runAs($businessId, fn (): int => $ledger->rebuild());
            }
        }

        $this->info("Rebuilt {$balances} credit book balances.");

        return self::SUCCESS;
    }
}
