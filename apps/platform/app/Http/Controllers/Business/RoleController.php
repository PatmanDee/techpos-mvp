<?php

namespace App\Http\Controllers\Business;

use App\Domain\Identity\Actions\ManageRoles;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Module;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\RoleRequest;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * EMP-01, EMP-02, EMP-05: system roles as they are, and custom roles with
 * the permission matrix and limits.
 */
class RoleController extends Controller
{
    public function index(Request $request, Entitlements $entitlements): Response
    {
        Gate::authorize('viewAny', Role::class);

        $baseCurrency = SetTenantContext::requireMembership($request)->business->base_currency;
        $members = Membership::query()
            ->whereNull('deactivated_at')
            ->get(['role_id'])
            ->countBy(fn (Membership $membership): string => $membership->role_id);

        $roles = array_map(fn (Role $role): array => [
            'id' => $role->id,
            'name' => $role->name,
            'system' => $role->key !== null,
            'permissions' => $role->permissions,
            'limits' => [
                'max_discount_percent' => $role->limits['max_discount_percent'],
                'refund_limit' => $role->limits['refund_limit_minor'] === null
                    ? null
                    : (string) Money::ofMinor($role->limits['refund_limit_minor'], $baseCurrency)->getAmount(),
            ],
            'members' => $members->get($role->id, 0),
            'archived' => $role->archived_at !== null,
        ], Role::inDisplayOrder(Role::query()->get()));

        return Inertia::render('business/roles/index', [
            'roles' => $roles,
            'permissionGroups' => self::permissionGroups($entitlements->modules(SetTenantContext::requireMembership($request)->business_id)),
            'baseCurrency' => $baseCurrency,
            'canEdit' => $request->user()?->can('create', Role::class) ?? false,
        ]);
    }

    public function store(RoleRequest $request, ManageRoles $roles): RedirectResponse
    {
        $roles->create($request->toDefinition());

        return $this->done(__('Role created.'));
    }

    public function update(RoleRequest $request, Role $role, ManageRoles $roles): RedirectResponse
    {
        $roles->update($role, $request->toDefinition());

        return $this->done(__('Role saved.'));
    }

    public function archive(Role $role, ManageRoles $roles): RedirectResponse
    {
        Gate::authorize('archive', $role);

        $roles->archive($role);

        return $this->done(__('Role archived.'));
    }

    /**
     * The permission matrix, grouped and labelled from lang/<locale>/backoffice.php.
     * Till permissions need Selling and stock permissions need Inventory
     * (ADR 0016); a role keeps any it already holds.
     *
     * @param  list<Module>  $modules
     * @return list<array{key: string, label: string, permissions: list<array{value: string, label: string, owner_only: bool}>}>
     */
    private static function permissionGroups(array $modules): array
    {
        $groups = [];
        $needs = ['selling' => Module::Selling, 'stock' => Module::Inventory];

        foreach (Permission::cases() as $permission) {
            $group = $permission->group();

            if (isset($needs[$group]) && ! in_array($needs[$group], $modules, true)) {
                continue;
            }

            // EXP-01, ADR 0035: recording expenses in the office needs Insights.
            if ($permission === Permission::ManageExpenses && ! in_array(Module::Insights, $modules, true)) {
                continue;
            }

            // PAY-11, ADR 0036: checking payments needs Payments.
            if ($permission === Permission::ReconcilePayments && ! in_array(Module::Payments, $modules, true)) {
                continue;
            }

            $groups[$group] ??= ['key' => $group, 'label' => self::label('backoffice.permission_groups.'.$group), 'permissions' => []];
            $groups[$group]['permissions'][] = [
                'value' => $permission->value,
                'label' => self::label('backoffice.permissions.'.str_replace('.', '_', $permission->value)),
                'owner_only' => in_array($permission, Permission::ownerOnly(), true),
            ];
        }

        return array_values($groups);
    }

    private static function label(string $key): string
    {
        $label = trans($key);

        return is_string($label) ? $label : $key;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('business.roles.index');
    }
}
