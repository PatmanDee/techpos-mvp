<?php

namespace App\Http\Controllers\Business;

use App\Domain\Credit\Actions\AdjustAccount;
use App\Domain\Credit\Actions\RecordAccountPayment;
use App\Domain\Credit\Actions\SetOpeningBalance;
use App\Domain\Credit\Actions\UpdateCreditSettings;
use App\Domain\Customers\Models\Customer;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\Credit\CreditAdjustRequest;
use App\Http\Requests\Business\Credit\CreditOpeningRequest;
use App\Http\Requests\Business\Credit\CreditPaymentRequest;
use App\Http\Requests\Business\Credit\CreditSettingsRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * CRD-01, CRD-03, CRD-07, ADR 0033: a customer's credit book account from
 * their page: terms, payments, adjustments and the opening balance.
 */
class CustomerCreditController extends Controller
{
    public function settings(CreditSettingsRequest $request, Customer $customer, UpdateCreditSettings $update): RedirectResponse
    {
        self::listed($customer);
        $update->handle($customer, $request->terms(), SetTenantContext::membership($request)?->id);

        return self::done($customer, 'settings');
    }

    public function payment(CreditPaymentRequest $request, Customer $customer, RecordAccountPayment $record): RedirectResponse
    {
        self::listed($customer);
        $method = $request->paymentMethod();
        $record->handle(
            $customer,
            $request->money(),
            $method->key->value ?? 'custom',
            $method->id,
            $request->reference(),
            SetTenantContext::membership($request)?->id,
            $request->string('key')->value(),
        );

        return self::done($customer, 'payment');
    }

    public function adjust(CreditAdjustRequest $request, Customer $customer, AdjustAccount $adjust): RedirectResponse
    {
        self::listed($customer);
        $adjust->handle(
            $customer,
            $request->signedAmount(),
            $request->string('note')->trim()->value(),
            SetTenantContext::membership($request)?->id,
            $request->string('key')->value(),
        );

        return self::done($customer, 'adjusted');
    }

    public function opening(CreditOpeningRequest $request, Customer $customer, SetOpeningBalance $opening): RedirectResponse
    {
        self::listed($customer);
        $opening->handle($customer, $request->string('amount')->value(), $request->string('on')->value(), SetTenantContext::membership($request)?->id);

        return self::done($customer, 'opening');
    }

    private static function listed(Customer $customer): void
    {
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);
    }

    private static function done(Customer $customer, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.credit.toasts.'.$toast)]);

        return to_route('business.customers.show', $customer);
    }
}
