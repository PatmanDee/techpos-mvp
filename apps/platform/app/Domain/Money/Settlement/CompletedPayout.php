<?php

namespace App\Domain\Money\Settlement;

use Brick\Money\Money;

/**
 * A finished payout (change or refund).
 */
final readonly class CompletedPayout
{
    /**
     * @param  list<PayoutPart>  $parts
     */
    public function __construct(
        public Money $owed,
        public array $parts,
        /** owed - sum(parts converted), in the sale currency. */
        public Money $rounding,
    ) {}

    /**
     * Cash leaving each currency's drawer, as negative amounts.
     *
     * @return array<string, Money>
     */
    public function drawerEffects(): array
    {
        $effects = [];

        foreach ($this->parts as $part) {
            if ($part->kind === PayoutKind::Cash) {
                $code = $part->amount->getCurrency()->getCurrencyCode();
                $effects[$code] = ($effects[$code] ?? Money::zero($code))->minus($part->amount);
            }
        }

        return $effects;
    }

    /**
     * @return list<Money>
     */
    public function walletCredits(): array
    {
        return array_values(array_map(
            fn (PayoutPart $part): Money => $part->amount,
            array_filter($this->parts, fn (PayoutPart $part): bool => $part->kind === PayoutKind::Wallet),
        ));
    }
}
