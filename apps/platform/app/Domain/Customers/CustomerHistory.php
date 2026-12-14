<?php

namespace App\Domain\Customers;

use App\Domain\Customers\Models\Customer;
use App\Domain\Money\CustomerSpend;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleVoid;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Builder;

/**
 * CUS-03, ADR 0031: what a customer bought. Their sales, and those of any
 * customer merged into them; a voided sale is listed but not counted, and
 * refunds are taken off at their sale's stored rate (CustomerSpend).
 * Reads the current business.
 */
final class CustomerHistory
{
    /**
     * @return Builder<Sale>
     */
    public function sales(Customer $customer): Builder
    {
        return Sale::query()->whereIn('customer_id', $customer->ids());
    }

    /**
     * @return array{spend: CustomerSpend, sales: int, last_at: string|null}
     */
    public function spend(Customer $customer, string $base): array
    {
        $sales = $this->sales($customer)
            ->whereNotIn('id', SaleVoid::query()->select('sale_id'))
            ->get(['id', 'currency', 'rate', 'total_minor', 'device_created_at']);

        $amounts = [];
        $last = null;

        foreach ($sales as $sale) {
            $amounts[] = [Money::ofMinor($sale->total_minor, $sale->currency), $sale->rate];

            if ($last === null || $sale->device_created_at->greaterThan($last)) {
                $last = $sale->device_created_at;
            }
        }

        $refunds = Refund::query()->whereIn('sale_id', $sales->pluck('id'))->get(['currency', 'rate', 'total_minor']);

        foreach ($refunds as $refund) {
            $amounts[] = [Money::ofMinor(-$refund->total_minor, $refund->currency), $refund->rate];
        }

        return [
            'spend' => CustomerSpend::of($amounts, $base),
            'sales' => $sales->count(),
            'last_at' => $last?->toIso8601String(),
        ];
    }
}
