<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Shared\Actions\SetBarcodeSharing;
use App\Domain\Stock\Actions\SetNegativeStock;
use App\Domain\Stock\NegativeStock;
use App\Domain\Tenancy\Actions\UpdateBusinessDetails;
use App\Domain\Tenancy\BusinessType;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\BarcodeSharingRequest;
use App\Http\Requests\Business\NegativeStockRequest;
use App\Http\Requests\Business\UpdateBusinessDetailsRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ONB-02: the business details page, with whether the business suggests
 * barcodes to the shared catalogue (MIG-01, ADR 0023).
 */
class BusinessDetailsController extends Controller
{
    public function edit(Request $request): Response
    {
        $business = SetTenantContext::requireMembership($request)->business;

        Gate::authorize('update', $business);

        return Inertia::render('business/details', [
            'business' => [
                'name' => $business->name,
                'trading_name' => $business->trading_name,
                'address' => $business->address,
                'business_type' => $business->business_type->value,
                'vat_registered' => $business->vat_registered,
                'tin' => $business->tin,
                'vat_number' => $business->vat_number,
                'base_currency' => $business->base_currency,
                'shares_barcodes' => $business->shares_barcodes,
                'negative_stock' => $business->negative_stock->value,
            ],
            'negativeStockOptions' => array_map(fn (NegativeStock $choice): string => $choice->value, NegativeStock::cases()),
            'businessTypes' => array_map(
                fn (BusinessType $type): array => ['value' => $type->value, 'label' => $type->label()],
                BusinessType::cases(),
            ),
            'tinDigits' => config()->integer('pos.tax_ids.tin_digits'),
            'vatNumberDigits' => config()->integer('pos.tax_ids.vat_number_digits'),
        ]);
    }

    public function update(UpdateBusinessDetailsRequest $request, UpdateBusinessDetails $update): RedirectResponse
    {
        $update->handle(SetTenantContext::requireMembership($request)->business, $request->toData());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Business details saved.')]);

        return to_route('business.details.edit');
    }

    /**
     * POS-09: allow, warn about or block sales below zero on the till.
     */
    public function negativeStock(NegativeStockRequest $request, SetNegativeStock $set): RedirectResponse
    {
        $set->handle(SetTenantContext::requireMembership($request)->business, $request->choice());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Negative stock setting saved.')]);

        return to_route('business.details.edit');
    }

    public function barcodeSharing(BarcodeSharingRequest $request, SetBarcodeSharing $set): RedirectResponse
    {
        $set->handle(SetTenantContext::requireMembership($request)->business, $request->shares());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Barcode sharing saved.')]);

        return to_route('business.details.edit');
    }
}
