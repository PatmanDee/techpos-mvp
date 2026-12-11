<?php

namespace App\Domain\Stock;

/**
 * Why stock was adjusted (INV-03, ADR 0027). The spec's six reasons, and
 * opening stock for loading starting quantities before stock takes exist.
 * Losses only take stock out; opening stock and corrections may also set
 * the count; "other" needs a note.
 */
enum AdjustmentReason: string
{
    case Opening = 'opening';
    case Damaged = 'damaged';
    case Expired = 'expired';
    case Theft = 'theft';
    case OwnUse = 'own_use';
    case Correction = 'correction';
    case Other = 'other';

    /**
     * @return list<AdjustmentMode>
     */
    public function modes(): array
    {
        return match ($this) {
            self::Opening, self::Correction => [AdjustmentMode::Set, AdjustmentMode::Add, AdjustmentMode::Remove],
            self::Other => [AdjustmentMode::Add, AdjustmentMode::Remove],
            self::Damaged, self::Expired, self::Theft, self::OwnUse => [AdjustmentMode::Remove],
        };
    }

    public function allows(AdjustmentMode $mode): bool
    {
        return in_array($mode, $this->modes(), true);
    }

    public function needsNote(): bool
    {
        return $this === self::Other;
    }

    public function label(): string
    {
        return match ($this) {
            self::Opening => __('Opening stock'),
            self::Damaged => __('Damaged'),
            self::Expired => __('Expired'),
            self::Theft => __('Theft'),
            self::OwnUse => __('Own use'),
            self::Correction => __('Correction'),
            self::Other => __('Other'),
        };
    }
}
