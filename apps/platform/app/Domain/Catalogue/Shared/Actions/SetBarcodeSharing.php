<?php

namespace App\Domain\Catalogue\Shared\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Shared\Models\BarcodeSuggestion;
use App\Domain\Tenancy\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * MIG-01, ADR 0023: the owner chooses whether the business suggests its
 * barcodes to the shared catalogue. Turning it off removes what the
 * business suggested; entries already published stay, because they no
 * longer say which businesses agreed. Turning it on again suggests
 * products as they are next saved. Audited; nothing when nothing changed.
 */
final readonly class SetBarcodeSharing
{
    public function __construct(private Audit $audit) {}

    public function handle(Business $business, bool $shares): void
    {
        if ($business->shares_barcodes === $shares) {
            return;
        }

        DB::transaction(function () use ($business, $shares): void {
            $business->forceFill(['shares_barcodes' => $shares])->save();
            $removed = $shares ? 0 : BarcodeSuggestion::query()->delete();

            $this->audit->record('business.barcode_sharing', $business, after: [
                'shares_barcodes' => $shares,
                'suggestions_removed' => $removed,
            ]);
        });
    }
}
