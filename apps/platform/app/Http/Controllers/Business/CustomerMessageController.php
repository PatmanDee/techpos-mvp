<?php

namespace App\Http\Controllers\Business;

use App\Domain\Credit\Models\AccountEntry;
use App\Domain\Customers\Models\Customer;
use App\Domain\Messaging\Actions\SendAccountMessage;
use App\Domain\Messaging\Actions\SendWalletBalance;
use App\Domain\Messaging\MessageDelivery;
use App\Domain\Messaging\MessageKind;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * WAL-04, NOT-01, ADR 0032 part 9: sends a customer their store credit
 * balance, and (CRD-04, ADR 0033 part 9) their account statement or an
 * overdue reminder. With the wa.me sender the page then opens the flashed link in
 * the business's own WhatsApp.
 */
class CustomerMessageController extends Controller
{
    public function wallet(Request $request, Customer $customer, SendWalletBalance $send): RedirectResponse
    {
        Gate::authorize('send', BusinessMessage::class);
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);
        $request->validate(['key' => ['required', 'uuid']]);

        return $this->delivered($customer, $send->handle($customer, SetTenantContext::membership($request)?->id, $request->string('key')->value()));
    }

    /**
     * CRD-04, ADR 0033 part 9: the customer's account statement.
     */
    public function statement(Request $request, Customer $customer, SendAccountMessage $send): RedirectResponse
    {
        return $this->account($request, $customer, $send, MessageKind::AccountStatement);
    }

    /**
     * CRD-04, ADR 0033 part 9: a reminder of what is overdue on the account.
     */
    public function reminder(Request $request, Customer $customer, SendAccountMessage $send): RedirectResponse
    {
        return $this->account($request, $customer, $send, MessageKind::AccountReminder);
    }

    private function account(Request $request, Customer $customer, SendAccountMessage $send, MessageKind $kind): RedirectResponse
    {
        Gate::authorize('send', BusinessMessage::class);
        Gate::authorize('viewAny', AccountEntry::class);
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);
        $request->validate(['key' => ['required', 'uuid']]);

        return $this->delivered($customer, $send->handle($customer, $kind, SetTenantContext::membership($request)?->id, $request->string('key')->value()));
    }

    private function delivered(Customer $customer, MessageDelivery $delivery): RedirectResponse
    {
        if ($delivery->link !== null) {
            Inertia::flash('whatsapp', $delivery->link);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.messages.toasts.sent')]);
        }

        return to_route('business.customers.show', $customer);
    }
}
