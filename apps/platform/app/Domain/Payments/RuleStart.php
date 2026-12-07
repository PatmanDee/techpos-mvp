<?php

namespace App\Domain\Payments;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * When a method price or fee rule starts (ADR 0019), as for exchange rates
 * (ADR 0018): now, or at a later time within 90 days.
 */
final class RuleStart
{
    public const int MAX_DAYS_AHEAD = 90;

    /**
     * The moment the rule starts: the chosen time, or now when none.
     */
    public static function resolve(?CarbonImmutable $effectiveAt): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        if ($effectiveAt !== null && ($effectiveAt->lessThanOrEqualTo($now) || $effectiveAt->greaterThan($now->addDays(self::MAX_DAYS_AHEAD)))) {
            throw ValidationException::withMessages(['effective_at' => __('Choose a time after now and within :days days.', ['days' => self::MAX_DAYS_AHEAD])]);
        }

        return $effectiveAt ?? $now;
    }
}
