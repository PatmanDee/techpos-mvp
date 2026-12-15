<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\ProductVariant;
use App\Domain\Profit\ProfitFilters;
use App\Domain\Profit\ProfitReport;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\ProfitRequest;
use Brick\Money\Money;
use Inertia\Inertia;
use Inertia\Response;

/**
 * EXP-03, ADR 0035: Insights ▸ Profit, for a period and a shop or all.
 */
class ProfitController extends Controller
{
    /** Items without a cost listed by name; the page says how many more. */
    private const int ITEMS = 20;

    public function __invoke(ProfitRequest $request, ProfitReport $report): Response
    {
        $filters = $request->filters();
        $statement = $report->of($filters);
        $profit = $statement->profit;
        $items = array_slice($statement->uncostedItems, 0, self::ITEMS);
        // A sale line keeps the variant; its cost is set on the product's page.
        $products = ProductVariant::query()->whereKey(array_filter(array_column($items, 'item_id')))->pluck('product_id', 'id')->all();
        $amount = fn (Money $money): string => (string) $money->getAmount();

        return Inertia::render('business/profit', [
            'currency' => $profit->profit->getCurrency()->getCurrencyCode(),
            'figures' => [
                'sales' => $amount($profit->sales),
                'refunds' => $amount($profit->refunds),
                'left_out' => $amount($profit->leftOut),
                'cost_of_goods' => $amount($profit->costOfGoods),
                'fees' => $amount($profit->fees),
                'expenses' => $amount($profit->expenses),
                'stock_losses' => $amount($profit->stockLosses),
                'profit' => $amount($profit->profit),
            ],
            'covered_percent' => $profit->coveredPercent,
            'own_use' => $amount($statement->ownUse),
            'whole_business' => $statement->wholeBusiness === null ? null : $amount($statement->wholeBusiness),
            'uncosted_items' => array_map(fn (array $item): array => [
                'name' => $item['name'],
                'product_id' => $products[$item['item_id'] ?? ''] ?? null,
                'amount' => $amount($item['amount']),
            ], $items),
            'uncosted_count' => count($statement->uncostedItems),
            'uncosted_losses' => array_slice($statement->uncostedLosses, 0, self::ITEMS),
            'uncosted_losses_count' => count($statement->uncostedLosses),
            'waiting_tills' => $statement->waitingTills,
            'unreadable' => $statement->unreadable,
            'filters' => ['store' => $filters->storeId, 'from' => $filters->from->format('Y-m-d'), 'to' => $filters->to->format('Y-m-d')],
            'presets' => ProfitFilters::presets(),
            'stores' => Store::query()->orderBy('name')->get(['id', 'name'])->map(fn (Store $s): array => ['id' => $s->id, 'name' => $s->name])->all(),
        ]);
    }
}
