<?php

namespace App\Domain\Catalogue\Data;

use App\Domain\Money\PriceAdjustment;
use App\Domain\Money\PriceStep;
use Brick\Money\Money;

/**
 * The price part of a bulk edit (PRD-14, ADR 0021): one price level and
 * currency, for the business (no shop) or one shop. Either an adjustment
 * by a percentage or amount, rounded to the step, or an exact price. Packs'
 * own typed prices follow an adjustment when `packs` is set; an exact price
 * is for singles only.
 *
 * `mode`, `direction` and `value` are kept as the person typed them, for
 * the audit log.
 */
final readonly class BulkPriceChange
{
    public function __construct(
        public string $levelId,
        public string $currency,
        public ?string $shopId,
        public string $mode,
        public ?string $direction,
        public string $value,
        public ?PriceAdjustment $adjustment,
        public ?Money $exact,
        public ?PriceStep $step,
        public bool $packs,
    ) {}
}
