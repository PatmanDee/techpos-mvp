<?php

namespace App\Http\Controllers\Business;

use App\Domain\Customers\Models\Customer;
use App\Domain\Wallet\Actions\AdjustWallet;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\WalletAdjustRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * ADR 0032: adjusting a customer's store credit from their page.
 */
class CustomerWalletController extends Controller
{
    public function adjust(WalletAdjustRequest $request, Customer $customer, AdjustWallet $adjust): RedirectResponse
    {
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);

        $adjust->handle(
            $customer,
            $request->money(),
            $request->string('note')->trim()->value(),
            SetTenantContext::membership($request)?->id,
            $request->string('key')->value(),
        );
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.wallet.toasts.adjusted')]);

        return to_route('business.customers.show', $customer);
    }
}
