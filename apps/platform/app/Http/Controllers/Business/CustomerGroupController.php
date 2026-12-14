<?php

namespace App\Http\Controllers\Business;

use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Customers\Actions\ManageCustomerGroups;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerGroup;
use App\Http\Controllers\Controller;
use App\Http\Requests\Business\CustomerGroupRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CUS-04, ADR 0031: customer groups and the price level each buys at,
 * with how many active customers are in each. One page, like price
 * levels: add, rename, change the level, archive and restore in place.
 */
class CustomerGroupController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $members = Customer::query()->listed()->whereNull('archived_at')->whereNotNull('customer_group_id')
            ->toBase()->groupBy('customer_group_id')->selectRaw('customer_group_id, count(*) as customers')->pluck('customers', 'customer_group_id');
        $levels = PriceLevel::query()->pluck('name', 'id');

        return Inertia::render('business/customers/groups', [
            'groups' => array_values(CustomerGroup::query()->orderByRaw('archived_at is not null')->orderBy('name')->get()
                ->map(fn (CustomerGroup $group): array => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'price_level_id' => $group->price_level_id,
                    'level' => $group->price_level_id === null ? null : $levels[$group->price_level_id] ?? null,
                    'customers' => is_numeric($members[$group->id] ?? null) ? (int) $members[$group->id] : 0,
                    'archived' => $group->archived_at !== null,
                ])->all()),
            // Retail is "no level" here: a group with none buys at Retail.
            'levels' => array_values(PriceLevel::query()->whereNull('archived_at')->where(fn ($query) => $query->whereNull('key')->orWhere('key', '!=', 'retail'))->orderBy('position')->get(['id', 'name'])
                ->map(fn (PriceLevel $level): array => ['id' => $level->id, 'name' => $level->name])->all()),
        ]);
    }

    public function store(CustomerGroupRequest $request, ManageCustomerGroups $groups): RedirectResponse
    {
        $groups->create($request->name(), $request->priceLevelId());

        return $this->done('added');
    }

    public function update(CustomerGroupRequest $request, CustomerGroup $customerGroup, ManageCustomerGroups $groups): RedirectResponse
    {
        $groups->update($customerGroup, $request->name(), $request->priceLevelId());

        return $this->done('saved');
    }

    public function archive(CustomerGroup $customerGroup, ManageCustomerGroups $groups): RedirectResponse
    {
        Gate::authorize('manage', Customer::class);

        $groups->archive($customerGroup);

        return $this->done('archived');
    }

    public function restore(CustomerGroup $customerGroup, ManageCustomerGroups $groups): RedirectResponse
    {
        Gate::authorize('manage', Customer::class);

        $groups->restore($customerGroup);

        return $this->done('restored');
    }

    private function done(string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.customer_groups.toasts.'.$toast)]);

        return to_route('business.customer-groups.index');
    }
}
