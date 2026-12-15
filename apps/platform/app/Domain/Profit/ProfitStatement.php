<?php

namespace App\Domain\Profit;

use App\Domain\Money\SimpleProfit;
use Brick\Money\Money;

/**
 * A period's profit and what the reader must know about it (ADR 0035).
 */
final readonly class ProfitStatement
{
    /**
     * @param  Money  $ownUse  Stock the owner used, at cost: shown, not subtracted.
     * @param  Money|null  $wholeBusiness  Expenses of no one shop, when one shop was asked for: not in the profit.
     * @param  list<array{item_id: string|null, name: string, amount: Money}>  $uncostedItems  Sold less refunded with no known cost, largest first.
     * @param  list<array{name: string, quantity: string}>  $uncostedLosses  Stock lost with no known cost.
     * @param  list<array{name: string, shop: string, last_sync_at: string|null}>  $waitingTills  Tills whose sales may still be missing.
     * @param  int  $unreadable  Sales and refunds left out because their exchange rate cannot be used.
     */
    public function __construct(
        public SimpleProfit $profit,
        public Money $ownUse,
        public ?Money $wholeBusiness,
        public array $uncostedItems,
        public array $uncostedLosses,
        public array $waitingTills,
        public int $unreadable,
    ) {}
}
