<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tickets\Models\OpenTicket;
use App\Domain\Tickets\TicketStatus;
use Illuminate\Console\Command;

/**
 * ADR 0030: takes open tickets that were paid or deleted more than seven
 * days ago off the tills, business by business. The ticket and its versions
 * stay on the server; only archived_at is set, which the sync streams leave
 * out. An open ticket is never archived, however old. Runs daily.
 */
class ArchiveClosedTickets extends Command
{
    /** Days a closed ticket stays on the tills, for the status filter (TKT-03). */
    public const int KEEP_DAYS = 7;

    protected $signature = 'tickets:archive';

    protected $description = 'Take open tickets closed more than seven days ago off the tills';

    public function handle(TenantContext $tenant): int
    {
        $tenant->setPlatformOperator(true);

        try {
            $businesses = Business::query()->pluck('id')->all();
        } finally {
            $tenant->setPlatformOperator(false);
        }

        $cutoff = now()->utc()->subDays(self::KEEP_DAYS);
        $archived = 0;

        foreach ($businesses as $businessId) {
            if (! is_string($businessId)) {
                continue;
            }

            $archived += $tenant->runAs($businessId, fn (): int => OpenTicket::query()
                ->where('status', '!=', TicketStatus::Open)
                ->whereNull('archived_at')
                ->where('closed_at', '<', $cutoff)
                ->update(['archived_at' => now()]));
        }

        $this->info("Archived {$archived} closed tickets.");

        return self::SUCCESS;
    }
}
