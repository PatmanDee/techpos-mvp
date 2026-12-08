<?php

namespace App\Http\Controllers\Business;

use App\Domain\Identity\Actions\AddEmployee;
use App\Domain\Identity\Actions\ChangeRole;
use App\Domain\Identity\Actions\DeactivateEmployee;
use App\Domain\Identity\Actions\SetPin;
use App\Domain\Identity\Actions\SuggestPin;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\EmployeeRequest;
use App\Http\Requests\Business\SetPinRequest;
use App\Support\Http\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ONB-07, EMP-01, EMP-03: staff, their roles and PINs. Replaces the
 * stop-gap `pos:set-pin` command (ADR 0014).
 */
class EmployeeController extends Controller
{
    public const int PER_PAGE = 25;

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Membership::class);

        $actor = SetTenantContext::requireMembership($request);

        $page = Pagination::query(Membership::query()
            ->with(['user', 'role'])
            ->orderByRaw('deactivated_at is not null')
            ->orderBy('created_at')
            ->orderBy('id'), self::PER_PAGE);

        $employees = $page->getCollection()
            ->map(fn (Membership $membership): array => [
                'id' => $membership->id,
                'name' => $membership->user->name,
                'phone' => $membership->user->phone,
                'role_id' => $membership->role_id,
                'role' => $membership->role->name,
                'is_owner' => $membership->role->isOwner(),
                'has_pin' => $membership->pin_hash !== null,
                'pin_set_at' => $membership->pin_set_at?->toIso8601String(),
                'active' => $membership->isActive(),
                'is_you' => $membership->is($actor),
                'can_manage' => $request->user()?->can('update', $membership) ?? false,
            ])
            ->all();

        return Inertia::render('business/employees/index', [
            'employees' => array_values($employees),
            'pagination' => Pagination::props($page),
            'roles' => array_map(
                fn (Role $role): array => ['id' => $role->id, 'name' => $role->name, 'key' => $role->key?->value],
                Role::inDisplayOrder(Role::assignableBy($actor)->get()),
            ),
        ]);
    }

    public function store(EmployeeRequest $request, AddEmployee $addEmployee): RedirectResponse
    {
        $role = $request->role() ?? abort(422);

        $addEmployee->handle(
            SetTenantContext::requireMembership($request),
            $request->string('name')->trim()->value(),
            $request->filled('phone') ? $request->string('phone')->value() : null,
            $role,
            $request->filled('pin') ? $request->string('pin')->value() : null,
        );

        return $this->done($request->filled('pin')
            ? __('Employee added. Tills receive their PIN at the next sync.')
            : __('Employee added. Set their PIN so they can use a till.'));
    }

    public function update(EmployeeRequest $request, Membership $membership, ChangeRole $changeRole): RedirectResponse
    {
        $role = $request->role() ?? abort(422);

        $changeRole->handle(SetTenantContext::requireMembership($request), $membership, $role);

        return $this->done(__('Role changed.'));
    }

    /**
     * A free PIN to offer in the PIN boxes. Saves nothing.
     */
    public function suggestPin(SuggestPin $suggest): JsonResponse
    {
        Gate::authorize('create', Membership::class);

        return response()->json(['pin' => $suggest->handle()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function pin(SetPinRequest $request, Membership $membership, SetPin $setPin): RedirectResponse
    {
        $setPin->handle(SetTenantContext::requireMembership($request), $membership, $request->string('pin')->value());

        return $this->done(__('PIN saved. Tills receive it at their next sync.'));
    }

    public function deactivate(Request $request, Membership $membership, DeactivateEmployee $deactivate): RedirectResponse
    {
        Gate::authorize('deactivate', $membership);

        $deactivate->handle(SetTenantContext::requireMembership($request), $membership);

        return $this->done(__('Employee deactivated.'));
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.employees.index');
    }
}
