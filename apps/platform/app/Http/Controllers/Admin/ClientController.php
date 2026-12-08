<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Licensing\Data\LicenceTerms;
use App\Domain\Licensing\Entitlements;
use App\Domain\Licensing\Models\Licence;
use App\Domain\Licensing\Module;
use App\Domain\Platform\Actions\CreateClient;
use App\Domain\Platform\Actions\IssueFirstPassword;
use App\Domain\Platform\ClientDirectory;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Admin\Concerns\ActsAsOperator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreClientRequest;
use App\Models\User;
use App\Support\Http\Pagination;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ADR 0015, ADR 0016: the operator console's clients, with their licence
 * and basic health. Reading across businesses is allowed for operators by
 * row-level security; anything inside a business is read in that
 * business's context.
 */
class ClientController extends Controller
{
    use ActsAsOperator;

    public const int PER_PAGE = 25;

    private const string FIRST_PASSWORD = 'admin.first_password';

    public function index(Request $request, ClientDirectory $directory): Response
    {
        $filter = $request->string('filter')->value();
        $filter = in_array($filter, ClientDirectory::FILTERS, true) ? $filter : null;
        $clients = $directory->all();

        $counts = ['all' => count($clients)];
        foreach (ClientDirectory::FILTERS as $name) {
            $counts[$name] = count(array_filter($clients, fn (array $client): bool => ClientDirectory::matches($client, $name)));
        }

        $page = Pagination::items(
            $filter === null
                ? $clients
                : array_values(array_filter($clients, fn (array $client): bool => ClientDirectory::matches($client, $filter))),
            Pagination::perPage($request, self::PER_PAGE),
            $request,
        );

        return Inertia::render('admin/clients/index', [
            'clients' => array_values($page->items()),
            'pagination' => Pagination::props($page),
            'filter' => $filter,
            'counts' => $counts,
            'endingSoonDays' => LicenceTerms::config('ending_soon_days', 14),
        ]);
    }

    public function create(): Response
    {
        $default = LicenceTerms::trial();

        return Inertia::render('admin/clients/create', [
            'businessTypes' => array_map(
                fn (BusinessType $type): array => ['value' => $type->value, 'label' => $type->label()],
                BusinessType::cases(),
            ),
            'plans' => PlanController::offered(),
            'addOns' => ClientDirectory::addOns(),
            'defaults' => [
                'plan_id' => $default->plan->id,
                'starts_on' => $default->startsOn->toDateString(),
                'ends_on' => $default->endsOn?->toDateString(),
                'grace_days' => $default->graceDays,
                'is_trial' => $default->isTrial,
            ],
        ]);
    }

    public function store(StoreClientRequest $request, CreateClient $createClient): RedirectResponse
    {
        $result = $createClient->handle(
            $this->operator($request),
            $request->ownerName(),
            $request->ownerPhone(),
            $request->toBusiness(),
            $request->toLicenceTerms(),
        );

        $this->flashFirstPassword($request, $result['owner'], $result['first_password']);

        return to_route('admin.clients.show', $result['business']);
    }

    public function show(Request $request, Business $business, ClientDirectory $directory, Entitlements $entitlements, TenantContext $tenant): Response
    {
        $firstPassword = $request->session()->get(self::FIRST_PASSWORD);
        $summary = $directory->summary($business);
        $state = $entitlements->state($business->id);
        $licence = $state->licence;

        $history = $tenant->runAs($business->id, fn () => Licence::query()->with('plan')->orderByDesc('version')->get());
        $names = User::query()->whereIn('id', $history->pluck('created_by_user_id')->filter()->unique()->values())->pluck('name', 'id');

        return Inertia::render('admin/clients/show', [
            'client' => [
                ...$summary,
                'trading_name' => $business->trading_name,
                'business_type' => $business->business_type->label(),
                'vat_registered' => $business->vat_registered,
                'base_currency' => $business->base_currency,
                'licence' => [
                    'plan_id' => $licence->plan_id,
                    'plan' => $state->plan->name,
                    'add_ons' => $licence->add_ons,
                    'starts_on' => $licence->starts_on->toDateString(),
                    'ends_on' => $licence->ends_on?->toDateString(),
                    'grace_days' => $licence->grace_days,
                    'grace_ends_on' => $state->graceEndsOn?->toDateString(),
                    'is_trial' => $licence->is_trial,
                    'suspended_by_operator' => $licence->suspended_at !== null,
                    'status' => $state->status->value,
                    'days_left' => $state->daysLeft,
                    'grace_days_left' => $state->graceDaysLeft,
                    'modules' => Module::keys($state->modules),
                ],
                'usage' => $entitlements->usage($business->id),
                'monthly' => (string) $directory->monthlyCharge($state, $summary['shops'], $summary['devices']),
            ],
            'history' => array_values($history->map(fn (Licence $version): array => [
                'version' => $version->version,
                'change' => $version->change_type->value,
                'plan' => $version->plan->name,
                'add_ons' => $version->add_ons,
                'ends_on' => $version->ends_on?->toDateString(),
                'grace_days' => $version->grace_days,
                'suspended' => $version->suspended_at !== null,
                'note' => $version->note,
                'by' => $version->created_by_user_id === null ? null : $names->get($version->created_by_user_id),
                'at' => $version->created_at->toIso8601String(),
            ])->all()),
            'plans' => PlanController::offered(),
            'addOns' => ClientDirectory::addOns(),
            'defaultGraceDays' => LicenceTerms::config('grace_days', 7),
            // Shown once, right after it is issued.
            'firstPassword' => is_array($firstPassword) ? $firstPassword : null,
        ]);
    }

    public function firstPassword(Request $request, Business $business, IssueFirstPassword $issue): RedirectResponse
    {
        $result = $issue->handle($this->operator($request), $business);

        $this->flashFirstPassword($request, $result['owner'], $result['first_password']);

        return to_route('admin.clients.show', $business);
    }

    private function flashFirstPassword(Request $request, User $owner, string $password): void
    {
        $request->session()->flash(self::FIRST_PASSWORD, [
            'name' => $owner->name,
            'phone' => $owner->phone,
            'password' => $password,
            'expires_at' => $owner->first_password_expires_at?->toIso8601String(),
        ]);
    }
}
