<?php

namespace App\Domain\Messaging;

use App\Domain\Customers\Models\Customer;
use App\Domain\Tenancy\Models\Business;
use Brick\Money\Money;

/**
 * WAL-04, ADR 0032 part 9: a customer's store credit as a message, every
 * currency they hold, in the words of the translation files.
 */
final readonly class WalletBalanceMessage
{
    /**
     * @param  list<Money>  $balances  From WalletLedger::balances, zero ones included.
     */
    public function text(Customer $customer, Business $business, array $balances): string
    {
        $held = [];

        foreach ($balances as $balance) {
            if (! $balance->isZero()) {
                $held[] = $balance->getCurrency()->getCurrencyCode().' '.(string) $balance->getAmount();
            }
        }

        $businessName = $business->trading_name ?? $business->name;

        if ($held === []) {
            return __('backoffice.messages.text.wallet_none', ['name' => $customer->name, 'business' => $businessName]);
        }

        $last = array_pop($held);
        $amounts = $held === [] ? $last : implode(', ', $held).' '.__('backoffice.messages.text.and').' '.$last;

        return __('backoffice.messages.text.wallet_balance', [
            'name' => $customer->name,
            'business' => $businessName,
            'amounts' => $amounts,
        ]);
    }
}
