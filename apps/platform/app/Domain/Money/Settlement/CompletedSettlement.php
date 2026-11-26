<?php

namespace App\Domain\Money\Settlement;

use App\Domain\Money\Balance;
use Brick\Money\Money;

/**
 * A fully paid sale: what was tendered, what was given back, and the
 * rounding line that makes it balance exactly.
 */
final readonly class CompletedSettlement
{
    /**
     * @param  list<Tender>  $tenders
     * @param  list<Surcharge>  $surcharges
     * @param  list<PayoutPart>  $change
     */
    public function __construct(
        /** Cart total plus method surcharges (minus method discounts). */
        public Money $total,
        public array $tenders,
        public array $surcharges,
        public array $change,
        /** Negative: the customer got more; positive: the shop kept a sub-coin remainder. */
        public Money $rounding,
    ) {}

    public function isBalanced(): bool
    {
        return Balance::isBalanced(
            $this->total,
            array_map(fn (Tender $t): Money => $t->inSaleCurrency, $this->tenders),
            array_map(fn (PayoutPart $p): Money => $p->inSaleCurrency, $this->change),
            $this->rounding,
        );
    }

    /**
     * Net cash into each currency's drawer: cash tendered minus cash change.
     * Electronic, wallet and account tenders never touch the drawer.
     *
     * @return array<string, Money>
     */
    public function drawerEffects(): array
    {
        $effects = [];

        foreach ($this->tenders as $tender) {
            if ($tender->kind === TenderKind::Cash) {
                $code = $tender->amount->getCurrency()->getCurrencyCode();
                $effects[$code] = ($effects[$code] ?? Money::zero($code))->plus($tender->amount);
            }
        }

        foreach ($this->change as $part) {
            if ($part->kind === PayoutKind::Cash) {
                $code = $part->amount->getCurrency()->getCurrencyCode();
                $effects[$code] = ($effects[$code] ?? Money::zero($code))->minus($part->amount);
            }
        }

        return $effects;
    }

    /**
     * Change credited to the customer's store-credit wallet (WAL-02).
     *
     * @return list<Money>
     */
    public function walletCredits(): array
    {
        return array_values(array_map(
            fn (PayoutPart $part): Money => $part->amount,
            array_filter($this->change, fn (PayoutPart $part): bool => $part->kind === PayoutKind::Wallet),
        ));
    }
}
