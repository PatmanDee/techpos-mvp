<?php

namespace App\Domain\Credit\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Cash\Models\CashMovement;
use App\Domain\Credit\AccountEntryKind;
use App\Domain\Credit\AccountLedger;
use App\Domain\Credit\AccountPost;
use App\Domain\Credit\Models\AccountPayment;
use App\Domain\Customers\Models\Customer;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Shifts\Models\ShiftFlag;
use App\Domain\Shifts\ShiftFlagReason;
use Brick\Money\Money;
use Carbon\CarbonImmutable;

/**
 * CRD-03, ADR 0034 slice 4c: a payment against an account taken on a
 * till, after the upload stored it. The till's rates and converted amount
 * are kept as sent and never worked out again (ADR 0002). The entry goes
 * to the customer who survived any merge (ADR 0031); cash goes into the
 * shift's drawer as an account_payment movement. Nothing is refused (ADR
 * 0006): an unknown customer or another account currency is flagged and
 * posts nothing; an erased customer or credit not turned on is flagged
 * and posts, as is one taken by someone without credit.sell. Every write is keyed by the payment, so a retry writes once.
 */
final readonly class RecordTillAccountPayment
{
    public function __construct(private AccountLedger $ledger, private Audit $audit) {}

    /**
     * @return list<string> The flags, for the upload's answer.
     */
    public function handle(AccountPayment $payment): array
    {
        $paid = Money::ofMinor($payment->amount_minor, $payment->currency);
        $at = CarbonImmutable::instance($payment->occurred_at);

        if ($payment->method === 'cash' && $payment->store_id !== null && $payment->device_id !== null) {
            CashMovement::query()->firstOrCreate(
                ['source_type' => 'account_payment', 'source_id' => $payment->id, 'currency' => $payment->currency],
                [
                    'store_id' => $payment->store_id,
                    'device_id' => $payment->device_id,
                    'shift_id' => $payment->shift_id,
                    'amount_minor' => $payment->amount_minor,
                    'reason' => 'account_payment',
                    'occurred_at' => $at,
                ],
            );
        }

        $customer = Customer::survivor($payment->customer_id);

        if ($customer === null) {
            return $this->flag($payment, ShiftFlagReason::AccountCustomerMissing, ['customer_id' => $payment->customer_id]);
        }

        if ($customer->credit_currency !== null && $customer->credit_currency !== $payment->account_currency) {
            return $this->flag($payment, ShiftFlagReason::AccountCurrencyMismatch, [
                'account_currency' => $customer->credit_currency,
                'sent' => $payment->account_currency,
            ]);
        }

        $flags = [];

        if ($customer->erased_at !== null) {
            $flags = [...$flags, ...$this->flag($payment, ShiftFlagReason::AccountCustomerErased, [])];
        }

        if (! $customer->credit_enabled) {
            $flags = [...$flags, ...$this->flag($payment, ShiftFlagReason::AccountNotEnabled, [])];
        }

        $taker = $payment->membership_id === null ? null : Membership::query()->with('role')->find($payment->membership_id);

        if ($taker?->can(Permission::SellOnAccount) !== true) {
            $flags = [...$flags, ...$this->flag($payment, ShiftFlagReason::AccountPaymentNotAllowed, [])];
        }

        $converted = $payment->currency !== $payment->account_currency;

        $this->ledger->post(new AccountPost(
            customerId: $customer->id,
            amount: Money::ofMinor($payment->account_minor, $payment->account_currency)->negated(),
            original: $paid->negated(),
            kind: AccountEntryKind::Payment,
            sourceType: 'payment',
            sourceId: $payment->id,
            sourceLineId: $payment->id,
            occurredAt: $at,
            originalRate: $converted ? $payment->rate : null,
            accountRate: $converted ? $payment->account_rate : null,
            storeId: $payment->store_id,
            deviceId: $payment->device_id,
            membershipId: $payment->membership_id,
        ));

        $this->audit->record('credit.payment_recorded', $customer, after: [
            'currency' => $payment->currency,
            'amount_minor' => $payment->amount_minor,
        ]);

        return $flags;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return list<string>
     */
    private function flag(AccountPayment $payment, ShiftFlagReason $reason, array $details): array
    {
        ShiftFlag::query()->firstOrCreate(
            ['source_type' => 'account_payment', 'source_id' => $payment->id, 'reason' => $reason->value],
            ['shift_id' => $payment->shift_id, 'details' => $details],
        );

        return [$reason->value];
    }
}
