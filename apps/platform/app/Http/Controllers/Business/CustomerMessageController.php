<?php

namespace App\Http\Controllers\Business;

use App\Domain\Customers\Models\Customer;
use App\Domain\Messaging\Actions\SendWalletBalance;
use App\Domain\Messaging\Models\BusinessMessage;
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
    public function wallet(Request $request, Customer $customer, SendWalletBalance $send): RedirectResponse
    {
        Gate::authorize('send', BusinessMessage::class);
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);
        $request->validate(['key' => ['required', 'uuid']]);

        $delivery = $send->handle($customer, SetTenantContext::membership($request)?->id, $request->string('key')->value());

        if ($delivery->link !== null) {
            Inertia::flash('whatsapp', $delivery->link);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.messages.toasts.sent')]);
        }

        return to_route('business.customers.show', $customer);
    }
}
