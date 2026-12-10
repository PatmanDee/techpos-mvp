<?php

namespace App\Domain\Money\Cart;

use Brick\Math\BigDecimal;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * One cart line: a unit price in the sale currency and a quantity of up to
 * 3 decimal places (numeric(14,3), PRD-04).
 *
 * $priceIncludesTax overrides the business setting for this line only. A
 * payment-method surcharge is always quoted as a tax-inclusive amount.
 *
 * $adjustment marks a method surcharge or method discount line (ADR 0009,
 * ADR 0025): it may be negative, takes no line discount and no share of
 * the cart discount.
 */
final readonly class CartLine
{
    public const int QUANTITY_SCALE = 3;

    private function __construct(
        public string $id,
        public Money $unitPrice,
        public BigDecimal $quantity,
        public TaxCategory $taxCategory,
        public ?Discount $discount,
        public ?bool $priceIncludesTax,
        public bool $adjustment,
    ) {}

    public static function of(
        string $id,
        Money $unitPrice,
        string|BigDecimal $quantity,
        TaxCategory $taxCategory,
        ?Discount $discount = null,
        ?bool $priceIncludesTax = null,
        bool $adjustment = false,
    ): self {
        $quantity = BigDecimal::of($quantity);

        if (! $quantity->isPositive() || $quantity->strippedOfTrailingZeros()->getScale() > self::QUANTITY_SCALE) {
            throw new InvalidArgumentException("Line [{$id}]: quantity must be positive with at most 3 decimal places.");
        }

        if ($unitPrice->isNegative() && ! $adjustment) {
            throw new InvalidArgumentException("Line [{$id}]: unit price cannot be negative.");
        }

        if ($adjustment && $discount !== null) {
            throw new InvalidArgumentException("Line [{$id}]: an adjustment line takes no discount.");
        }

        return new self($id, $unitPrice, $quantity, $taxCategory, $discount, $priceIncludesTax, $adjustment);
    }
}
