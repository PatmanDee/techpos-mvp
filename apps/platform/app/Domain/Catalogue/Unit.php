<?php

namespace App\Domain\Catalogue;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/**
 * A variant's base unit (PRD-04, ADR 0020): stock, cost and the main price
 * are per unit. Items sold each take whole quantities; weights, volumes and
 * lengths take up to three decimals, as sale lines do (ADR 0009). A fixed
 * list keeps receipts, reports and fiscal units consistent.
 */
enum Unit: string
{
    case Each = 'each';
    case Kilogram = 'kg';
    case Gram = 'g';
    case Litre = 'l';
    case Millilitre = 'ml';
    case Metre = 'm';

    public const int FRACTION_DIGITS = 3;

    public function label(): string
    {
        return match ($this) {
            self::Each => __('each'),
            self::Kilogram => __('kg'),
            self::Gram => __('g'),
            self::Litre => __('litre'),
            self::Millilitre => __('ml'),
            self::Metre => __('metre'),
        };
    }

    public function allowsFractions(): bool
    {
        return $this !== self::Each;
    }

    /** Digits allowed after the point in a quantity or a pack factor. */
    public function fractionDigits(): int
    {
        return $this->allowsFractions() ? self::FRACTION_DIGITS : 0;
    }

    /**
     * Whether a quantity (or a pack's factor) written as a decimal string
     * fits this unit: above zero, and whole for items sold each.
     */
    public function accepts(string $quantity): bool
    {
        if (preg_match('/^\d{1,9}(\.\d+)?$/D', $quantity) !== 1) {
            return false;
        }

        try {
            $value = BigDecimal::of($quantity)->strippedOfTrailingZeros();
        } catch (MathException) {
            return false;
        }

        return $value->isPositive() && $value->getScale() <= $this->fractionDigits();
    }
}
