<?php

namespace App\Domain\Catalogue\Shared\Actions;

use App\Domain\Catalogue\Shared\Models\SharedProduct;
use App\Domain\Catalogue\Shared\SharedProductSource;
use App\Domain\Catalogue\Shared\SharedProductStatus;
use App\Domain\Catalogue\Shared\SuggestionReview;
use App\Domain\Platform\PlatformAudit;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * MIG-01, ADR 0023 (spec 5.1, shared catalogue moderation): an operator
 * publishes, edits or rejects the entry for a barcode, whether or not
 * businesses suggested it. An entry keeps where it came from; the operator
 * and the time are recorded on it, and the change in the operators' audit
 * log with what it was before.
 */
final readonly class ReviewSharedProduct
{
    public function __construct(
        private PlatformAudit $audit,
        private SuggestionReview $suggestions,
    ) {}

    public function publish(User $operator, string $barcode, string $name, ?string $brand, ?string $size, ?string $categoryName): SharedProduct
    {
        return DB::transaction(function () use ($operator, $barcode, $name, $brand, $size, $categoryName): SharedProduct {
            $entry = $this->entry($barcode);
            $before = $entry->exists ? $entry->auditFields() : null;

            $entry->fill([
                'name' => $name,
                'brand' => $brand,
                'size' => $size,
                'category_name' => $categoryName,
                'status' => SharedProductStatus::Published,
            ]);
            $this->reviewedBy($entry, $operator)->save();

            $this->audit->record($operator, 'catalogue.published', after: [
                'barcode' => $barcode,
                'before' => $before,
                'name' => $name,
                'brand' => $brand,
                'size' => $size,
                'category_name' => $categoryName,
            ]);

            return $entry;
        });
    }

    /**
     * A rejected barcode is never published by businesses agreeing, and the
     * product form does not prefill it. A barcode without an entry takes
     * the name most businesses suggested, so the list still says what it was.
     */
    public function reject(User $operator, string $barcode): SharedProduct
    {
        return DB::transaction(function () use ($operator, $barcode): SharedProduct {
            $entry = $this->entry($barcode);
            $before = $entry->exists ? $entry->auditFields() : null;

            if (! $entry->exists) {
                $entry->name = mb_substr($this->suggestions->names($barcode)[0]['name'] ?? '', 0, 128);
            }

            $entry->status = SharedProductStatus::Rejected;
            $this->reviewedBy($entry, $operator)->save();

            $this->audit->record($operator, 'catalogue.rejected', after: ['barcode' => $barcode, 'before' => $before]);

            return $entry;
        });
    }

    private function entry(string $barcode): SharedProduct
    {
        return SharedProduct::query()->where('barcode', $barcode)->lockForUpdate()->first()
            ?? new SharedProduct(['barcode' => $barcode, 'source' => SharedProductSource::Operator]);
    }

    private function reviewedBy(SharedProduct $entry, User $operator): SharedProduct
    {
        return $entry->forceFill(['reviewed_by_user_id' => $operator->id, 'reviewed_at' => now()]);
    }
}
