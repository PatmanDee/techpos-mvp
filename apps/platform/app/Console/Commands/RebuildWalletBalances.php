<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\WalletLedger;
use Illuminate\Console\Command;

/**
 * ADR 0032: rebuilds wallet_balances from the wallet entries, business by
 * business. Balances are a running total, so this is always safe to run.
 */
class RebuildWalletBalances extends Command
{
    protected $signature = 'wallet:rebuild-balances';

    protected $description = 'Rebuild every store credit balance from the wallet entries';

    public function handle(TenantContext $tenant, WalletLedger $ledger): int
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

        $this->info("Rebuilt {$balances} store credit balances.");

        return self::SUCCESS;
    }
}
