<?php

namespace App\Http\Controllers\Business;

use App\Domain\Customers\Models\Customer;
use App\Domain\Messaging\Actions\SendCustomerMessage;
use App\Domain\Messaging\MessageKind;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Messaging\WalletBalanceMessage;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\WalletLedger;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * WAL-04, NOT-01, ADR 0032 part 9: sends a customer their store credit
 * balance. With the wa.me sender the page then opens the flashed link in
 * the business's own WhatsApp.
 */
class CustomerMessageController extends Controller
{
    public function wallet(Request $request, Customer $customer, SendCustomerMessage $send, WalletLedger $wallet, TenantContext $tenant): RedirectResponse
    {
        Gate::authorize('send', BusinessMessage::class);
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);
        $request->validate(['key' => ['required', 'uuid']]);

        $business = Business::query()->findOrFail($tenant->requireBusinessId());
        // WAL-01: entries post to the customer who survived a merge; older
        // ones may still name a customer merged into them.
        $ids = [$customer->id];

        foreach (Customer::query()->where('merged_into_id', $customer->id)->pluck('id') as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }

        $text = WalletBalanceMessage::text($customer, $business, $wallet->balances($ids));

        $delivery = $send->handle(
            $customer,
            MessageKind::WalletBalance,
            $text,
            SetTenantContext::membership($request)?->id,
            $request->string('key')->value(),
        );

        if ($delivery->link !== null) {
            Inertia::flash('whatsapp', $delivery->link);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.messages.toasts.sent')]);
        }

        return to_route('business.customers.show', $customer);
    }
}
