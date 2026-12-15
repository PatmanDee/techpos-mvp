<?php

namespace App\Domain\Profit;

use App\Domain\Devices\Models\Device;
use App\Domain\Expenses\Data\ExpenseFilters;
use App\Domain\Expenses\ExpenseList;
use App\Domain\Money\CustomerSpend;
use App\Domain\Money\SimpleProfit;
use App\Domain\Money\StockValue;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\SaleLineKind;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\Models\StockMovement;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

/**
 * Gathers a period's simple profit (EXP-03, ADR 0035) for Money\SimpleProfit,
 * in the base currency at stored rates and costs; nothing is worked out
 * again. Amounts are added up in the database per currency and rate (or per
 * unit cost), which is exact, and converted once by the money kernel.
 *
 * - A sale counts on its Harare day and a refund on its own. A voided sale
 *   is left out completely, with its refunds, cost and fees.
 * - The cost of goods is the cost on each sale's and refund's own stock
 *   movement. A damaged return moves no stock, so its cost stays.
 * - A line whose cost is not known, and what was refunded of it, is left
 *   out and listed, never counted as free.
 * - Stock losses are adjustments and count differences. Opening stock and
 *   goods received are not losses; own use is worked out apart.
 *
 * Reads the current business.
 */
final readonly class ProfitReport
{
    private const string COUNT_CORRECTION = 'count_correction';

    public function __construct(private TenantContext $tenant, private ExpenseList $expenses) {}

    public function of(ProfitFilters $filters): ProfitStatement
    {
        $base = Business::query()->findOrFail($this->tenant->requireBusinessId())->base_currency;
        $sales = $this->counted(Sale::query(), 'sales', 'sales.id', $filters);
        $refunds = $this->counted(Refund::query(), 'refunds', 'refunds.sale_id', $filters);
        $soldLines = $this->saleLines(clone $sales, $base);
        $refundLines = $this->refundLines(clone $refunds, $base);
        $uncostedSales = $this->rows((clone $soldLines)->whereNull('m.unit_cost_minor'), 'sales', 'l', 1);
        $uncostedRefunds = $this->rows((clone $refundLines)->whereRaw('not ('.self::REFUND_COVERED.')'), 'refunds', 'l', -1);
        $expenses = new ExpenseFilters(store: $filters->storeId, from: $filters->from, to: $filters->to);

        return new ProfitStatement(
            profit: SimpleProfit::of(
                base: $base,
                sales: $this->totals(clone $sales, 'sales', $base),
                refunds: $this->totals(clone $refunds, 'refunds', $base),
                uncostedSales: array_map(fn (array $row): array => [$row[2], $row[3]], $uncostedSales),
                uncostedRefunds: array_map(fn (array $row): array => [$row[2]->negated(), $row[3]], $uncostedRefunds),
                goods: [
                    ...$this->atCost((clone $soldLines)->whereNotNull('m.unit_cost_minor')->toBase(), 'm', $base),
                    ...$this->atCost((clone $refundLines)->whereRaw(self::REFUND_COVERED)->whereNotNull('rm.unit_cost_minor')->toBase(), 'rm', $base),
                ],
                fees: $this->fees(clone $sales, $base),
                expenses: $this->expenses->amounts($expenses),
                losses: $this->atCost($this->moved(self::lossReasons(), $filters)->whereNotNull('stock_movements.unit_cost_minor')->toBase(), 'stock_movements', $base),
            ),
            ownUse: StockValue::total($this->atCost($this->moved([AdjustmentReason::OwnUse->value], $filters)->whereNotNull('stock_movements.unit_cost_minor')->toBase(), 'stock_movements', $base), $base)->negated(),
            wholeBusiness: $filters->storeId === null ? null : $this->expenses->total(new ExpenseFilters(store: ExpenseFilters::WHOLE_BUSINESS, from: $filters->from, to: $filters->to), $base),
            uncostedItems: self::byItem([...$uncostedSales, ...$uncostedRefunds], $base),
            uncostedLosses: $this->uncostedLosses($filters),
            waitingTills: $this->waitingTills($filters),
            unreadable: $this->unreadable($sales, $refunds, $base),
        );
    }

    /**
     * Whether a refunded line is in the profit, like the line it came from:
     * surcharges and method discounts are; goods are when the sale's cost is
     * known, and the cost of what went back in stock. Before its sale has
     * arrived, only goods back in stock at a known cost are.
     */
    private const string REFUND_COVERED = "case
        when l.quantity = 0 or sl.kind in ('surcharge', 'method_discount') then true
        when sl.id is not null then m.unit_cost_minor is not null and (not l.restock or rm.unit_cost_minor is not null)
        else l.restock and rm.unit_cost_minor is not null
    end";

    /**
     * Damaged, expired, theft, other and corrections, and count differences.
     *
     * @return list<string>
     */
    private static function lossReasons(): array
    {
        $lost = array_filter(AdjustmentReason::cases(), fn (AdjustmentReason $r): bool => $r !== AdjustmentReason::Opening && $r !== AdjustmentReason::OwnUse);

        return [...array_values(array_map(fn (AdjustmentReason $r): string => $r->value, $lost)), self::COUNT_CORRECTION];
    }

    /**
     * The period's sales or refunds, without those of a voided sale.
     *
     * @template TModel of Sale|Refund
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function counted(Builder $query, string $table, string $saleId, ProfitFilters $filters): Builder
    {
        return $query
            ->where("{$table}.device_created_at", '>=', $filters->start())
            ->where("{$table}.device_created_at", '<', $filters->end())
            ->when($filters->storeId !== null, fn (Builder $q) => $q->where("{$table}.store_id", $filters->storeId))
            ->whereNotExists(fn (QueryBuilder $q) => $q->from('sale_voids')->whereColumn('sale_voids.sale_id', $saleId));
    }

    /**
     * Only rows whose stored rate can be used: above zero, 1 for the base
     * currency, and against the business's base.
     *
     * @template TModel of Sale|Refund
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $table
     * @return Builder<TModel>
     */
    private static function readable(Builder $query, string $table, string $base): Builder
    {
        return $query->whereRaw(self::usable($table)." and {$table}.base_currency = ?", [$base, $base]);
    }

    /**
     * @param  literal-string  $table
     * @return literal-string
     */
    private static function usable(string $table): string
    {
        return "({$table}.rate > 0 and ({$table}.currency <> ? or {$table}.rate = 1))";
    }

    /**
     * Totals less VAT, per currency and rate.
     *
     * @template TModel of Sale|Refund
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $table
     * @return list<array{0: Money, 1: string}>
     */
    private function totals(Builder $query, string $table, string $base): array
    {
        return self::rated(self::readable($query, $table, $base)->toBase()
            ->selectRaw("{$table}.currency, {$table}.rate, sum({$table}.total_minor - {$table}.tax_minor)::bigint as total")
            ->groupBy("{$table}.currency", "{$table}.rate"));
    }

    /**
     * PAY-12: the fees on the sales' tenders, at each tender's rate.
     *
     * @param  Builder<Sale>  $sales
     * @return list<array{0: Money, 1: string}>
     */
    private function fees(Builder $sales, string $base): array
    {
        return self::rated(self::readable($sales, 'sales', $base)->toBase()
            ->join('sale_tenders', 'sale_tenders.sale_id', '=', 'sales.id')
            ->whereNotNull('sale_tenders.fee_minor')
            ->whereRaw(self::usable('sale_tenders'), [$base])
            ->selectRaw('sale_tenders.currency, sale_tenders.rate, sum(sale_tenders.fee_minor)::bigint as total')
            ->groupBy('sale_tenders.currency', 'sale_tenders.rate'));
    }

    /**
     * The sales' lines of goods (l) and the stock each moved (m).
     *
     * @param  Builder<Sale>  $sales
     * @return Builder<Sale>
     */
    private function saleLines(Builder $sales, string $base): Builder
    {
        return self::readable($sales, 'sales', $base)
            ->join('sale_lines as l', 'l.sale_id', '=', 'sales.id')
            ->leftJoin('stock_movements as m', fn (JoinClause $join) => self::movement($join, 'm', 'sale', 'l.id'))
            ->whereRaw('coalesce(l.kind, ?) not in (?, ?)', [SaleLineKind::Item->value, SaleLineKind::Surcharge->value, SaleLineKind::MethodDiscount->value]);
    }

    /**
     * The refunds' lines (l), the line each came from (sl) with the stock it
     * moved (m), and the stock put back (rm).
     *
     * @param  Builder<Refund>  $refunds
     * @return Builder<Refund>
     */
    private function refundLines(Builder $refunds, string $base): Builder
    {
        return self::readable($refunds, 'refunds', $base)
            ->join('refund_lines as l', 'l.refund_id', '=', 'refunds.id')
            ->leftJoin('sale_lines as sl', 'sl.id', '=', 'l.sale_line_id')
            ->leftJoin('stock_movements as m', fn (JoinClause $join) => self::movement($join, 'm', 'sale', 'l.sale_line_id'))
            ->leftJoin('stock_movements as rm', fn (JoinClause $join) => self::movement($join, 'rm', 'refund', 'l.id'));
    }

    private static function movement(JoinClause $join, string $alias, string $type, string $lineId): void
    {
        $join->on("{$alias}.source_line_id", '=', $lineId)->on("{$alias}.business_id", '=', 'l.business_id')->where("{$alias}.source_type", $type);
    }

    /**
     * Lines less VAT per item, currency and rate, each times the sign.
     *
     * @template TModel of Sale|Refund
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $table
     * @param  literal-string  $lines
     * @return list<array{0: string|null, 1: string, 2: Money, 3: string}>
     */
    private function rows(Builder $query, string $table, string $lines, int $sign): array
    {
        $out = [];
        $rows = $query->toBase()
            ->selectRaw("{$lines}.item_id, {$lines}.name, {$table}.currency, {$table}.rate, sum({$lines}.total_minor - {$lines}.tax_minor)::bigint as total")
            ->groupBy("{$lines}.item_id", "{$lines}.name", "{$table}.currency", "{$table}.rate")
            ->get();

        foreach ($rows as $row) {
            $amount = Money::ofMinor(self::string($row->total), self::string($row->currency));
            $out[] = [is_string($row->item_id) ? $row->item_id : null, self::string($row->name), $sign < 0 ? $amount->negated() : $amount, self::string($row->rate)];
        }

        return $out;
    }

    /**
     * Quantities moved per unit cost.
     *
     * @param  literal-string  $movements
     * @return list<array{0: string, 1: Money}>
     */
    private function atCost(QueryBuilder $query, string $movements, string $base): array
    {
        $out = [];

        foreach ($query->selectRaw("{$movements}.unit_cost_minor as cost, sum({$movements}.quantity) as quantity")->groupBy("{$movements}.unit_cost_minor")->get() as $row) {
            $out[] = [self::string($row->quantity), Money::ofMinor(self::string($row->cost), $base)];
        }

        return $out;
    }

    /**
     * @param  list<string>  $reasons
     * @return Builder<StockMovement>
     */
    private function moved(array $reasons, ProfitFilters $filters): Builder
    {
        return StockMovement::query()
            ->whereIn('stock_movements.reason', $reasons)
            ->where('stock_movements.occurred_at', '>=', $filters->start())
            ->where('stock_movements.occurred_at', '<', $filters->end())
            ->when($filters->storeId !== null, fn (Builder $q) => $q->where('stock_movements.store_id', $filters->storeId));
    }

    /**
     * @return list<array{name: string, quantity: string}>
     */
    private function uncostedLosses(ProfitFilters $filters): array
    {
        $out = [];
        $rows = $this->moved(self::lossReasons(), $filters)->whereNull('stock_movements.unit_cost_minor')
            ->join('product_variants', 'product_variants.id', '=', 'stock_movements.variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->toBase()
            ->selectRaw("concat_ws(' ', products.name, product_variants.name) as name, trim_scale(-sum(stock_movements.quantity)) as quantity")
            ->groupBy('stock_movements.variant_id', 'products.name', 'product_variants.name')
            ->havingRaw('sum(stock_movements.quantity) <> 0')
            ->orderBy('name')
            ->get();

        foreach ($rows as $row) {
            $out[] = ['name' => self::string($row->name), 'quantity' => self::string($row->quantity)];
        }

        return $out;
    }

    /**
     * Each item's amount with no known cost, in the base currency. An item
     * renamed since is one item, under its latest listed name.
     *
     * @param  list<array{0: string|null, 1: string, 2: Money, 3: string}>  $rows
     * @return list<array{item_id: string|null, name: string, amount: Money}>
     */
    private static function byItem(array $rows, string $base): array
    {
        $items = [];

        foreach ($rows as [$itemId, $name, $amount, $rate]) {
            $key = $itemId ?? 'name:'.$name;
            $items[$key]['id'] = $itemId;
            $items[$key]['name'] = $name;
            $items[$key]['amounts'][] = [$amount, $rate];
        }

        $out = array_map(fn (array $item): array => [
            'item_id' => $item['id'],
            'name' => $item['name'],
            'amount' => CustomerSpend::of($item['amounts'], $base)->inBase,
        ], array_values($items));

        usort($out, fn (array $a, array $b): int => $b['amount']->compareTo($a['amount']) ?: strcmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * Active tills that have not synced since the period ended, so its sales
     * may be incomplete. While the period still runs, those not heard from
     * today.
     *
     * @return list<array{name: string, shop: string, last_sync_at: string|null}>
     */
    private function waitingTills(ProfitFilters $filters): array
    {
        $since = $filters->end()->min(CarbonImmutable::now(TaxRates::TIMEZONE)->startOfDay()->utc());

        return array_values(Device::query()->with('store')
            ->where('status', Device::ACTIVE)
            ->where('created_at', '<', $filters->end())
            ->where(fn (Builder $q) => $q->whereNull('last_sync_at')->orWhere('last_sync_at', '<', $since))
            ->when($filters->storeId !== null, fn (Builder $q) => $q->where('store_id', $filters->storeId))
            ->orderBy('name')
            ->get()
            ->map(fn (Device $device): array => [
                'name' => $device->name,
                'shop' => $device->store->name,
                'last_sync_at' => $device->last_sync_at?->copy()->setTimezone(TaxRates::TIMEZONE)->format('Y-m-d H:i'),
            ])->all());
    }

    /**
     * @param  Builder<Sale>  $sales
     * @param  Builder<Refund>  $refunds
     */
    private function unreadable(Builder $sales, Builder $refunds, string $base): int
    {
        return (clone $sales)->whereRaw('(not '.self::usable('sales').' or sales.base_currency <> ? or exists (select 1 from sale_tenders where sale_tenders.sale_id = sales.id and sale_tenders.fee_minor is not null and not '.self::usable('sale_tenders').'))', [$base, $base, $base])->count()
            + (clone $refunds)->whereRaw('(not '.self::usable('refunds').' or refunds.base_currency <> ?)', [$base, $base])->count();
    }

    /**
     * @return list<array{0: Money, 1: string}>
     */
    private static function rated(QueryBuilder $query): array
    {
        $out = [];

        foreach ($query->get() as $row) {
            $out[] = [Money::ofMinor(self::string($row->total), self::string($row->currency)), self::string($row->rate)];
        }

        return $out;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
