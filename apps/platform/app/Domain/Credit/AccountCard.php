<?php

namespace App\Domain\Credit;

use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Domain\Money\CreditBook;
use App\Domain\Payments\Models\PaymentMethod;
use App\Http\Requests\Business\WalletAdjustRequest;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

/**
 * CRD-01 to CRD-03, ADR 0033: what the customer page shows of the credit
 * book: the terms, what is owed and still available, the latest entries,
 * and what the person looking may do with it.
 */
final readonly class AccountCard
{
    private const int ENTRIES = 20;

    public function __construct(private AccountLedger $ledger) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Customer $customer): array
    {
        $currency = $customer->credit_currency;
        $limit = $currency === null ? null : Money::ofMinor($customer->credit_limit_minor ?? 0, $currency);
        $balance = $this->ledger->balanceOf($customer);

        return [
            'enabled' => $customer->credit_enabled,
            'currency' => $currency,
            'limit' => $limit === null ? null : self::money($limit),
            'terms_days' => $customer->credit_terms_days,
            'balance' => $balance === null ? null : self::money($balance),
            'available' => $limit === null || $balance === null ? null : self::money(CreditBook::available($limit, $balance, [])),
            'over_limit' => $limit !== null && $balance !== null && CreditBook::exceeds($balance, $limit),
            'entries' => array_values(AccountEntry::query()->whereIn('customer_id', $customer->ids())
                ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::ENTRIES)->get()
                ->map(fn (AccountEntry $entry): array => [
                    'id' => $entry->id,
                    'kind' => $entry->kind->value,
                    'amount' => self::money(Money::ofMinor($entry->amount_minor, $entry->currency)),
                    'due_at' => $entry->due_at?->toIso8601String(),
                    'note' => $entry->note,
                    'at' => $entry->occurred_at->toIso8601String(),
                ])->all()),
            'has_opening' => AccountEntry::query()->where('source_type', 'opening')->where('source_line_id', $customer->id)->exists(),
            'can_manage' => Gate::allows('manage', AccountEntry::class),
            'currencies' => WalletAdjustRequest::currencies(),
            'methods' => array_map(fn (PaymentMethod $method): array => [
                'key' => $method->key->value ?? $method->id,
                'label' => $method->key?->label() ?? (string) $method->name,
                'needs_reference' => $method->needs_reference,
            ], array_values(PaymentWays::all())),
            'today' => CarbonImmutable::now('Africa/Harare')->toDateString(),
        ];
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
