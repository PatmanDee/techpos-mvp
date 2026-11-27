<?php

namespace App\Http\Controllers;

use App\Domain\Tenancy\BusinessOverview;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The business summary and setup checklist (ONB-02 to ONB-07).
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, BusinessOverview $overview): Response
    {
        $membership = SetTenantContext::membership($request);
        $user = $request->user();

        abort_unless($membership !== null && $user instanceof User, 403);

        return Inertia::render('dashboard', [
            'business' => $overview->summary($membership->business),
            'counts' => $overview->counts(),
            'checklist' => $overview->checklist($membership->business, $user),
        ]);
    }
}
