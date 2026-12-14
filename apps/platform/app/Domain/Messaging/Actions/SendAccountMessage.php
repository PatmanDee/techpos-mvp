<?php

namespace App\Domain\Messaging\Actions;

use App\Domain\Credit\AccountLedger;
use App\Domain\Credit\CreditAging;
use App\Domain\Customers\Models\Customer;
use App\Domain\Messaging\AccountMessage;
use App\Domain\Messaging\MessageDelivery;
use App\Domain\Messaging\MessageKind;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Support\Translation;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * CRD-04, NOT-01, ADR 0033 part 9: sends a customer their account
 * statement, or a reminder of what is overdue, counting everyone merged
 * into them, as at the end of today in Harare, through the bound sender.
 * A reminder with nothing overdue is refused before anything is sent.
 */
final readonly class SendAccountMessage
{
    public function __construct(
        private AccountLedger $ledger,
        private CreditAging $aging,
        private AccountMessage $message,
        private SendCustomerMessage $send,
        private TenantContext $tenant,
    ) {}

    public function handle(Customer $customer, MessageKind $kind, ?string $membershipId, string $key): MessageDelivery
    {
        $balance = $this->ledger->balanceOf($customer);
        $aging = $this->aging->ofCustomer($customer, CarbonImmutable::now(CreditAging::ZONE));

        if ($balance === null || $aging === null) {
            throw ValidationException::withMessages(['key' => Translation::line('backoffice.messages.errors.no_account', ['name' => $customer->name])]);
        }

        $business = Business::query()->findOrFail($this->tenant->requireBusinessId());

        if ($kind === MessageKind::AccountReminder) {
            if (! $aging['overdue']->isPositive()) {
                throw ValidationException::withMessages(['key' => Translation::line('backoffice.messages.errors.nothing_overdue', ['name' => $customer->name])]);
            }

            $text = $this->message->reminder($customer, $business, $aging['overdue']);
        } else {
            $text = $this->message->statement($customer, $business, $balance, $aging['overdue']);
        }

        return $this->send->handle($customer, $kind, $text, $membershipId, $key);
    }
}
