<?php

namespace App\Http\Controllers\Business;

use App\Domain\Tenancy\Actions\CreateBusiness;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Data\NewBusiness;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\StoreBusinessRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ONB-02 to ONB-05: business details, currencies and the first store.
 */
class OnboardingController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('onboarding/create', [
            'businessTypes' => array_map(
                fn (BusinessType $type): array => ['value' => $type->value, 'label' => $type->label()],
                BusinessType::cases(),
            ),
            'currencies' => NewBusiness::currencyCodes(),
            'baseCurrencies' => NewBusiness::baseCurrencyCodes(),
            'tinDigits' => config()->integer('pos.tax_ids.tin_digits'),
            'vatNumberDigits' => config()->integer('pos.tax_ids.vat_number_digits'),
        ]);
    }

    public function store(StoreBusinessRequest $request, CreateBusiness $createBusiness): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 401);

        $business = $createBusiness->handle($user, $request->toData());

        $request->session()->put(SetTenantContext::SESSION_KEY, $business->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Your business is ready.')]);

        return to_route('dashboard');
    }
}
