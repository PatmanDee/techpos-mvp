<?php

namespace App\Http\Controllers\Business;

use App\Domain\Credit\AccountStatement;
use App\Domain\Customers\Models\Customer;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\Credit\StatementRequest;
use Brick\Money\Money;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CRD-04, ADR 0033 part 8: a customer's statement for a period, a page
 * laid out to print or save as PDF from the browser.
 */
class CustomerStatementController extends Controller
{
    public function show(StatementRequest $request, Customer $customer, AccountStatement $statements, TenantContext $tenant): Response
    {
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);
        $from = $request->from();
        $to = $request->to();
        $statement = $statements->for($customer, $from, $to);
        abort_if($statement === null, 404);
        $business = Business::query()->findOrFail($tenant->requireBusinessId());

        return Inertia::render('business/customers/statement', [
            'business' => ['name' => $business->trading_name ?? $business->name, 'address' => $business->address],
            'customer' => ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone],
            'currency' => $statement['currency'],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'terms_days' => $customer->credit_terms_days,
            'opening' => self::money($statement['opening']),
            'lines' => array_map(fn (array $line): array => [
                'id' => $line['entry']->id,
                'at' => $line['entry']->occurred_at->toIso8601String(),
                'kind' => $line['entry']->kind->value,
                'reference' => $line['reference'],
                'note' => $line['entry']->note,
                'due_at' => $line['entry']->due_at?->toIso8601String(),
                'original' => $line['original'] === null ? null : self::money($line['original']),
                'amount' => self::money(Money::ofMinor($line['entry']->amount_minor, $statement['currency'])),
                'balance' => self::money($line['balance']),
            ], $statement['lines']),
            'closing' => self::money($statement['closing']),
            'aging' => array_map(self::money(...), $statement['aging']),
            'can_message' => $customer->phone !== null && $customer->consents_messages && Gate::allows('send', BusinessMessage::class),
        ]);
    }

    /**
     * @return array{currency: string, minor: int, amount: string}
     */
    private static function money(Money $money): array
    {
        return [
            'currency' => $money->getCurrency()->getCurrencyCode(),
            'minor' => $money->getMinorAmount()->toInt(),
            'amount' => (string) $money->getAmount(),
        ];
    }
}
