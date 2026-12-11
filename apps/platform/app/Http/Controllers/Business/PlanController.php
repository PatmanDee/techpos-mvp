<?php

namespace App\Http\Controllers\Business;

use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ADR 0016: the owner's read-only view of the business's plan, modules,
 * limits used, licence dates and status. Only ZimOrbit changes them.
 */
class PlanController extends Controller
{
    public function show(Request $request, Entitlements $entitlements): Response
    {
        $business = SetTenantContext::requireMembership($request)->business;

        Gate::authorize('viewPlan', $business);

        $state = $entitlements->state($business->id);
        $licence = $state->licence;

        return Inertia::render('business/plan', [
            'plan' => [
                'name' => $state->plan->name,
                'price' => (string) $state->plan->price()->getAmount(),
            ],
            'modules' => array_map(fn (Module $module): array => [
                'key' => $module->value,
                'included' => $state->has($module),
            ], Module::cases()),
            'usage' => $entitlements->usage($business->id),
            'licence' => [
                'starts_on' => $licence->starts_on->toDateString(),
                'ends_on' => $licence->ends_on?->toDateString(),
                'grace_days' => $licence->grace_days,
                'grace_ends_on' => $state->graceEndsOn?->toDateString(),
                'is_trial' => $licence->is_trial,
                'status' => $state->status->value,
                'days_left' => $state->daysLeft,
                'grace_days_left' => $state->graceDaysLeft,
            ],
        ]);
    }
}
