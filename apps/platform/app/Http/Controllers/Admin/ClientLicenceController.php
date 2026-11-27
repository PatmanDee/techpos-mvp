<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Licensing\Actions\ManageLicence;
use App\Domain\Licensing\LicenceState;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use App\Domain\Tenancy\Models\Business;
use App\Http\Controllers\Admin\Concerns\ActsAsOperator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\LicenceRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * ADR 0016: an operator changes a client's licence from its page: plan,
 * add-ons, renewal, suspension and reactivation. Each is a new licence
 * version, recorded in the operators' audit log.
 */
class ClientLicenceController extends Controller
{
    use ActsAsOperator;

    public function plan(LicenceRequest $request, Business $business, ManageLicence $licences): RedirectResponse
    {
        $plan = Plan::query()->findOrFail($request->string('plan_id')->value());
        $licences->changePlan($this->operator($request), $business, $plan);

        return $this->done($business, __('Plan changed to :plan.', ['plan' => $plan->name]));
    }

    public function addOns(LicenceRequest $request, Business $business, ManageLicence $licences): RedirectResponse
    {
        $licences->setAddOns($this->operator($request), $business, Module::fromKeys($request->array('add_ons')));

        return $this->done($business, __('Add-ons saved.'));
    }

    public function renew(LicenceRequest $request, Business $business, ManageLicence $licences): RedirectResponse
    {
        $endsOn = CarbonImmutable::createFromFormat('!Y-m-d', $request->string('ends_on')->value(), LicenceState::timezone()) ?: abort(422);

        $licences->renew($this->operator($request), $business, $endsOn, $request->integer('grace_days'), $request->note());

        return $this->done($business, __('Licence renewed to :date.', ['date' => $endsOn->toDateString()]));
    }

    public function suspend(LicenceRequest $request, Business $business, ManageLicence $licences): RedirectResponse
    {
        $licences->suspend($this->operator($request), $business, $request->note());

        return $this->done($business, __('Client suspended.'));
    }

    public function reactivate(LicenceRequest $request, Business $business, ManageLicence $licences): RedirectResponse
    {
        $licences->reactivate($this->operator($request), $business, $request->note());

        return $this->done($business, __('Client reactivated.'));
    }

    private function done(Business $business, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('admin.clients.show', $business);
    }
}
