<?php

namespace App\Domain\Credit\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Credit\AccountEntryKind;
use App\Domain\Credit\AccountLedger;
use App\Domain\Credit\AccountPost;
use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Money\CreditBook;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\MoneyRuleViolation;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\Models\SaleVoid;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Account entries for what the tills recorded (CRD-01 to CRD-03, PAY-07,
 * ADR 0033). Like the wallet (ADR 0032), only the server writes them, and
 * each once: a repeated upload or a re-check writes nothing.
 *
 * - A sale charges each account tender to the customer's account, due
 *   after their terms. A tender in another currency than the account's is
 *   converted at the sale's stored rates (ADR 0002) and flagged.
 * - A refund takes its account payouts off the account of the customer
 *   named on it, else the sale's.
 * - A void undoes its sale's charges exactly, from the entries written.
 *
 * Entries go to the customer who survived any merge (ADR 0031). Nothing is
 * refused (ADR 0006); each method returns its problems, keyed by flag
 * reason (the same values in SaleFlagReason and ReversalFlagReason).
 */
final readonly class RecordAccountEntries
{
    public function __construct(private AccountLedger $ledger, private Audit $audit) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function forSale(Sale $sale): array
    {
        $sale->loadMissing('tenders');
        $tenders = $sale->tenders->filter(fn (SaleTender $t): bool => $t->kind === TenderKind::Account)->values();
        $first = $tenders->first();

        if ($first === null) {
            return [];
        }

        $customer = $sale->customer_id === null ? null : Customer::survivor($sale->customer_id);

        if ($customer === null) {
            return ['account_without_customer' => ['customer_id' => $sale->customer_id]];
        }

        $problems = self::customerProblems($customer);
        $at = CarbonImmutable::instance($sale->device_created_at);
        $charged = Money::zero($customer->credit_currency ?? $first->currency);
        $written = false;

        foreach ($tenders as $tender) {
            $original = Money::ofMinor($tender->amount_minor, $tender->currency);
            $amount = self::toAccount($original, $customer, $sale->base_currency, [$tender->currency => $tender->rate, $sale->currency => $sale->rate], $problems);

            if ($amount === null) {
                continue;
            }

            $entry = $this->ledger->post(new AccountPost(
                customerId: $customer->id,
                amount: $amount,
                original: $original,
                kind: AccountEntryKind::SaleCharge,
                sourceType: 'sale',
                sourceId: $sale->id,
                sourceLineId: $tender->id,
                occurredAt: $at,
                dueAt: $at->addDays($customer->credit_terms_days ?? 0),
                originalRate: ! self::converted($amount, $original) ? null : (string) $tender->rate,
                accountRate: ! self::converted($amount, $original) ? null : self::rateOf($amount, $sale->base_currency, [$tender->currency => $tender->rate, $sale->currency => $sale->rate]),
                storeId: $sale->store_id,
                deviceId: $sale->device_id,
                membershipId: $sale->cashier_membership_id,
                approvedBy: $sale->credit_approved_by_membership_id,
            ));

            if ($entry !== null) {
                $written = true;
                $charged = $charged->plus($amount);
            }
        }

        if (! $written) {
            return $problems;
        }

        if (! self::member($sale->cashier_membership_id)?->can(Permission::SellOnAccount)) {
            $problems['account_not_allowed'] = ['cashier_membership_id' => $sale->cashier_membership_id];
        }

        return $problems + $this->limit($sale, $customer, $charged);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function forRefund(Refund $refund, ?Sale $sale): array
    {
        $refund->loadMissing('payouts');
        $problems = $sale === null ? [] : $this->notReturned($refund, $sale);
        $payouts = $refund->payouts->filter(fn (RefundPayout $p): bool => $p->kind === PayoutKind::Account)->values();

        // Without the sale its customer is not known yet: wait for it.
        if ($payouts->isEmpty() || ($refund->customer_id === null && $sale === null)) {
            return $problems;
        }

        $customerId = $refund->customer_id ?? $sale?->customer_id;
        $customer = $customerId === null ? null : Customer::survivor($customerId);

        if ($customer === null) {
            return $problems + ['account_without_customer' => ['customer_id' => $customerId]];
        }

        $problems += self::customerProblems($customer);
        $at = CarbonImmutable::instance($refund->device_created_at);

        foreach ($payouts as $payout) {
            $original = Money::ofMinor($payout->amount_minor, $payout->currency);
            $rates = [$payout->currency => $payout->rate, $refund->currency => $refund->rate];
            $amount = self::toAccount($original, $customer, $refund->base_currency, $rates, $problems);

            if ($amount === null) {
                continue;
            }

            $this->ledger->post(new AccountPost(
                customerId: $customer->id,
                amount: $amount->negated(),
                original: $original->negated(),
                kind: AccountEntryKind::RefundCredit,
                sourceType: 'refund',
                sourceId: $refund->id,
                sourceLineId: $payout->id,
                occurredAt: $at,
                originalRate: ! self::converted($amount, $original) ? null : (string) $payout->rate,
                accountRate: ! self::converted($amount, $original) ? null : self::rateOf($amount, $refund->base_currency, $rates),
                storeId: $refund->store_id,
                deviceId: $refund->device_id,
                membershipId: $refund->cashier_membership_id,
            ));
        }

        return $problems;
    }

    /**
     * RET-06: undoes each charge the sale wrote, exactly as written.
     *
     * @return array<string, array<string, mixed>>
     */
    public function forVoid(SaleVoid $void, Sale $sale): array
    {
        $charges = AccountEntry::query()->where('source_type', 'sale')->where('source_id', $sale->id)->orderBy('id')->get();
        $at = CarbonImmutable::instance($void->device_created_at);

        foreach ($charges as $charge) {
            $this->ledger->post(new AccountPost(
                customerId: $charge->customer_id,
                amount: Money::ofMinor(-$charge->amount_minor, $charge->currency),
                original: Money::ofMinor(-$charge->original_minor, $charge->original_currency),
                kind: AccountEntryKind::VoidReversal,
                sourceType: 'void',
                sourceId: $void->id,
                sourceLineId: $charge->source_line_id,
                occurredAt: $at,
                originalRate: $charge->original_rate,
                accountRate: $charge->account_rate,
                storeId: $void->store_id,
                deviceId: $void->device_id,
                membershipId: $void->cashier_membership_id,
            ));
        }

        return [];
    }

    /**
     * CRD-02: over the limit is flagged unless someone who may allow it
     * approved the sale with their PIN; then it is audited.
     *
     * @return array<string, array<string, mixed>>
     */
    private function limit(Sale $sale, Customer $customer, Money $charged): array
    {
        if (! $customer->credit_enabled || $customer->credit_limit_minor === null || $customer->credit_currency === null) {
            return [];
        }

        $balance = $this->ledger->balanceOf($customer);
        $limit = Money::ofMinor($customer->credit_limit_minor, $customer->credit_currency);

        if ($balance === null || ! CreditBook::exceeds($balance, $limit)) {
            return [];
        }

        $approver = self::member($sale->credit_approved_by_membership_id);

        if ($approver?->can(Permission::OverrideCreditLimit) === true) {
            $this->audit->record('sale.credit_limit_approved', $sale, after: [
                'receipt' => $sale->receipt_number,
                'amount' => (string) $charged,
                'approver' => $approver->display_name,
            ]);

            return [];
        }

        return ['account_over_limit' => [
            'customer_id' => $customer->id,
            'balance_minor' => $balance->getMinorAmount()->toInt(),
            'limit_minor' => $customer->credit_limit_minor,
        ]];
    }

    /**
     * CRD-03, ADR 0033: what the account paid goes back to the account
     * before any other way.
     *
     * @return array<string, array<string, mixed>>
     */
    private function notReturned(Refund $refund, Sale $sale): array
    {
        $sale->loadMissing('tenders');
        $paid = 0;

        foreach ($sale->tenders as $tender) {
            $paid += $tender->kind === TenderKind::Account ? $tender->in_sale_currency_minor : 0;
        }

        if ($paid === 0) {
            return [];
        }

        $before = 0;
        $earlier = RefundPayout::query()
            ->whereIn('refund_id', Refund::query()->where('sale_id', $sale->id)->storedBefore($refund)->select('id'))
            ->where('kind', PayoutKind::Account->value)
            ->get(['in_sale_currency_minor']);

        foreach ($earlier as $payout) {
            $before += $payout->in_sale_currency_minor;
        }

        $now = 0;

        foreach ($refund->payouts as $payout) {
            $now += $payout->kind === PayoutKind::Account ? $payout->in_sale_currency_minor : 0;
        }

        try {
            $due = CreditBook::refundToAccount(
                Money::ofMinor($refund->total_minor, $refund->currency),
                Money::ofMinor($paid, $sale->currency),
                Money::ofMinor($before, $sale->currency),
            );
        } catch (MoneyRuleViolation) {
            // Another currency than the sale's: already flagged not_the_sale_terms.
            return [];
        }

        $dueMinor = $due->getMinorAmount()->toInt();

        return $dueMinor > $now
            ? ['account_not_returned' => ['due_minor' => $dueMinor, 'returned_minor' => $now]]
            : [];
    }

    /**
     * The amount in the customer's account currency: as it is, or converted
     * at the record's stored rates, flagged. Null, flagged, when it cannot
     * be converted. A customer who never had credit takes the amount's own
     * currency.
     *
     * @param  array<string, string>  $rates  Units per base unit, by currency, as stored.
     * @param  array<string, array<string, mixed>>  $problems
     */
    private static function toAccount(Money $original, Customer $customer, string $base, array $rates, array &$problems): ?Money
    {
        $account = $customer->credit_currency ?? $original->getCurrency()->getCurrencyCode();

        if ($original->getCurrency()->getCurrencyCode() === $account) {
            return $original;
        }

        $problems['account_currency_mismatch'] = ['currency' => $original->getCurrency()->getCurrencyCode(), 'account_currency' => $account];

        try {
            $stored = ExchangeRates::of($base, $rates);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $stored->supports($account) ? $stored->convert($original, $account) : null;
    }

    private static function converted(Money $amount, Money $original): bool
    {
        return ! $amount->getCurrency()->isEqualTo($original->getCurrency());
    }

    /**
     * @param  array<string, string>  $rates
     */
    private static function rateOf(Money $amount, string $base, array $rates): string
    {
        return (string) ExchangeRates::of($base, $rates)->rateFor($amount->getCurrency());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function customerProblems(Customer $customer): array
    {
        $problems = [];

        if ($customer->erased_at !== null) {
            $problems['account_customer_erased'] = ['customer_id' => $customer->id];
        }

        if (! $customer->credit_enabled) {
            $problems['account_not_enabled'] = ['customer_id' => $customer->id];
        }

        return $problems;
    }

    private static function member(?string $id): ?Membership
    {
        return $id === null ? null : Membership::query()->with('role')->find($id);
    }
}
