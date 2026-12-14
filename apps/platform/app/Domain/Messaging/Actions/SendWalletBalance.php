<?php

namespace App\Domain\Messaging\Actions;

use App\Domain\Customers\Models\Customer;
use App\Domain\Messaging\MessageDelivery;
use App\Domain\Messaging\MessageKind;
use App\Domain\Messaging\WalletBalanceMessage;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\WalletLedger;

/**
 * WAL-04, NOT-01, ADR 0032 part 9: sends a customer their store credit
 * balance, counting everyone merged into them, through the bound sender.
 */
final readonly class SendWalletBalance
{
    public function __construct(
        private WalletLedger $wallet,
        private WalletBalanceMessage $message,
        private SendCustomerMessage $send,
        private TenantContext $tenant,
    ) {}

    public function handle(Customer $customer, ?string $membershipId, string $key): MessageDelivery
    {
        $business = Business::query()->findOrFail($this->tenant->requireBusinessId());

        return $this->send->handle(
            $customer,
            MessageKind::WalletBalance,
            $this->message->text($customer, $business, $this->wallet->balancesOf($customer)),
            $membershipId,
            $key,
        );
    }
}
