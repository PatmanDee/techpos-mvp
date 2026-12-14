<?php

namespace App\Domain\Credit;

use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Credit\Models\AccountPayment;
use App\Domain\Customers\Models\Customer;
use App\Domain\Money\CreditBook;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleVoid;
use Brick\Money\Money;
use Carbon\CarbonImmutable;

/**
 * CRD-04, ADR 0033 part 8: a customer's statement for whole Harare days,
 * counting everyone merged into them, in their account currency: what they
 * owed before the first day, each entry with its receipt number or payment
 * reference and the running balance, what they owed at the end of the
 * last day and how that is aged. Entries are listed by when they happened.
 */
final readonly class AccountStatement
{
    public function __construct(private CreditAging $aging) {}

    /**
     * @return array{
     *     currency: string,
     *     opening: Money,
     *     lines: list<array{entry: AccountEntry, reference: string|null, original: Money|null, balance: Money}>,
     *     closing: Money,
     *     aging: array{days_0_30: Money, days_31_60: Money, days_61_90: Money, days_90_plus: Money, overdue: Money, unapplied: Money}
     * }|null
     */
    public function for(Customer $customer, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $currency = $customer->credit_currency;
        $aging = $this->aging->ofCustomer($customer, $to);

        if ($currency === null || $aging === null) {
            return null;
        }

        $start = $from->setTimezone(CreditAging::ZONE)->startOfDay()->utc();
        $end = $to->setTimezone(CreditAging::ZONE)->startOfDay()->addDay()->utc();
        $account = fn () => AccountEntry::query()->whereIn('customer_id', $customer->ids())->where('currency', $currency);

        $opening = Money::ofMinor((int) $account()->where('occurred_at', '<', $start)->sum('amount_minor'), $currency);
        $entries = $account()->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end)
            ->orderBy('occurred_at')->orderBy('id')->get();
        $references = self::references(array_values($entries->all()));

        $balance = $opening;
        $lines = [];

        foreach ($entries as $entry) {
            $amount = Money::ofMinor($entry->amount_minor, $currency);
            $balance = CreditBook::balance($currency, [$balance, $amount]);
            $lines[] = [
                'entry' => $entry,
                'reference' => $references[$entry->id] ?? null,
                'original' => $entry->original_currency === $currency ? null : Money::ofMinor($entry->original_minor, $entry->original_currency),
                'balance' => $balance,
            ];
        }

        return ['currency' => $currency, 'opening' => $opening, 'lines' => $lines, 'closing' => $balance, 'aging' => $aging];
    }

    /**
     * The receipt number of the sale, refund or voided sale, or the
     * payment's reference, for each entry that has one.
     *
     * @param  list<AccountEntry>  $entries
     * @return array<string, string>
     */
    private static function references(array $entries): array
    {
        $ids = fn (string $type): array => array_values(array_unique(array_map(
            fn (AccountEntry $entry): string => $entry->source_id,
            array_filter($entries, fn (AccountEntry $entry): bool => $entry->source_type === $type),
        )));

        $voidedSale = [];

        foreach (SaleVoid::query()->whereIn('id', $ids('void'))->get(['id', 'sale_id']) as $void) {
            $voidedSale[$void->id] = $void->sale_id;
        }

        $receipts = [];

        foreach (Sale::query()->whereIn('id', [...$ids('sale'), ...array_values($voidedSale)])->get(['id', 'receipt_number']) as $sale) {
            $receipts[$sale->id] = $sale->receipt_number;
        }

        /** @var array<string, array<string, string>> $bySource */
        $bySource = ['sale' => $receipts, 'refund' => [], 'void' => [], 'payment' => []];

        foreach (Refund::query()->whereIn('id', $ids('refund'))->get(['id', 'receipt_number']) as $refund) {
            $bySource['refund'][$refund->id] = $refund->receipt_number;
        }

        foreach ($voidedSale as $voidId => $saleId) {
            if (isset($receipts[$saleId])) {
                $bySource['void'][$voidId] = $receipts[$saleId];
            }
        }

        foreach (AccountPayment::query()->whereIn('id', $ids('payment'))->whereNotNull('reference')->get(['id', 'reference']) as $payment) {
            if ($payment->reference !== null) {
                $bySource['payment'][$payment->id] = $payment->reference;
            }
        }

        $references = [];

        foreach ($entries as $entry) {
            $reference = $bySource[$entry->source_type][$entry->source_id] ?? null;

            if ($reference !== null) {
                $references[$entry->id] = $reference;
            }
        }

        return $references;
    }
}
