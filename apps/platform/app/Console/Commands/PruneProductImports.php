<?php

namespace App\Console\Commands;

use App\Domain\Catalogue\Import\ImportFiles;
use App\Domain\Catalogue\Models\ProductImport;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * ADR 0022: deletes uploaded product files that were previewed but not
 * imported within a week, business by business; the import's record and
 * results stay, marked expired. Runs daily.
 */
class PruneProductImports extends Command
{
    protected $signature = 'catalogue:prune-imports';

    protected $description = 'Delete product import files that were not imported within a week';

    public function handle(TenantContext $tenant): int
    {
        $tenant->setPlatformOperator(true);

        try {
            $businesses = Business::query()->pluck('id')->all();
        } finally {
            $tenant->setPlatformOperator(false);
        }

        $cutoff = now()->utc()->subDays(ImportFiles::keepDays());
        $pruned = 0;

        foreach ($businesses as $businessId) {
            if (! is_string($businessId)) {
                continue;
            }

            $pruned += $tenant->runAs($businessId, function () use ($cutoff): int {
                $count = 0;

                foreach (ProductImport::query()->where('status', ProductImport::PREVIEWED)->where('created_at', '<', $cutoff)->get() as $import) {
                    if ($import->path !== null) {
                        ImportFiles::disk()->delete($import->path);
                    }

                    $import->forceFill(['status' => ProductImport::EXPIRED, 'path' => null])->save();
                    $count++;
                }

                return $count;
            });
        }

        $this->info("Expired {$pruned} product imports.");

        return self::SUCCESS;
    }
}
