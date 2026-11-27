<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Licensing\Actions\ManagePlans;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use App\Domain\Platform\ClientDirectory;
use App\Domain\Tenancy\Models\Business;
use App\Http\Controllers\Admin\Concerns\ActsAsOperator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ADR 0016: operators manage the plans (modules, limits, USD price per shop
 * per month) and the add-on prices.
 */
class PlanController extends Controller
{
    use ActsAsOperator;

    public function index(Entitlements $entitlements): Response
    {
        $onPlan = Business::query()->pluck('id')
            ->map(fn (mixed $id): string => is_string($id) ? $entitlements->state($id)->plan->id : '')
            ->countBy()
            ->all();

        return Inertia::render('admin/plans/index', [
            'plans' => array_values(Plan::query()->orderBy('position')->get()->map(fn (Plan $plan): array => [
                ...self::present($plan),
                'archived' => $plan->archived_at !== null,
                'clients' => $onPlan[$plan->id] ?? 0,
            ])->all()),
            'addOns' => ClientDirectory::addOns(),
            'modules' => array_map(fn (Module $module): array => ['key' => $module->value], PlanRequest::bundleable()),
        ]);
    }

    public function store(PlanRequest $request, ManagePlans $plans): RedirectResponse
    {
        $plan = $plans->create($this->operator($request), $request->toDefinition());

        return $this->done(__('Plan :plan added.', ['plan' => $plan->name]));
    }

    public function update(PlanRequest $request, Plan $plan, ManagePlans $plans): RedirectResponse
    {
        $plans->update($this->operator($request), $plan, $request->toDefinition());

        return $this->done(__('Plan :plan saved.', ['plan' => $plan->name]));
    }

    public function archive(Request $request, Plan $plan, ManagePlans $plans): RedirectResponse
    {
        $plans->archive($this->operator($request), $plan);

        return $this->done(__('Plan :plan archived.', ['plan' => $plan->name]));
    }

    public function addOnPrice(PlanRequest $request, string $module, ManagePlans $plans): RedirectResponse
    {
        $addOn = Module::from($module);
        $plans->setAddOnPrice($this->operator($request), $addOn, $request->price());

        return $this->done(__(':module price saved.', ['module' => $addOn->label()]));
    }

    /**
     * Plans offered for new and changed licences.
     *
     * @return list<array{id: string, key: string, name: string, price: string, modules: list<string>, max_shops: int|null, max_devices: int|null, max_staff: int|null}>
     */
    public static function offered(): array
    {
        return array_values(Plan::query()->offered()->get()->map(self::present(...))->all());
    }

    /**
     * @return array{id: string, key: string, name: string, price: string, modules: list<string>, max_shops: int|null, max_devices: int|null, max_staff: int|null}
     */
    private static function present(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'key' => $plan->key,
            'name' => $plan->name,
            'price' => (string) $plan->price()->getAmount(),
            'modules' => Module::keys($plan->modules()),
            'max_shops' => $plan->max_shops,
            'max_devices' => $plan->max_devices,
            'max_staff' => $plan->max_staff,
        ];
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('admin.plans.index');
    }
}
