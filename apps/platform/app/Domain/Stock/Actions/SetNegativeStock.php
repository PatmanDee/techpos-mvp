<?php

namespace App\Domain\Stock\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Stock\NegativeStock;
use App\Domain\Tenancy\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * POS-09, ADR 0027 part 8: the owner chooses whether a sale that would take
 * an item below zero is allowed, warned about or blocked on the till. The
 * till gets it with the business row. Audited; nothing when nothing changed.
 */
final readonly class SetNegativeStock
{
    public function __construct(private Audit $audit) {}

    public function handle(Business $business, NegativeStock $choice): void
    {
        $from = $business->negative_stock;

        if ($from === $choice) {
            return;
        }

        DB::transaction(function () use ($business, $from, $choice): void {
            $business->forceFill(['negative_stock' => $choice])->save();

            $this->audit->record('business.negative_stock', $business, after: [
                'from' => $from->value,
                'to' => $choice->value,
            ]);
        });
    }
}
