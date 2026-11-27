<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Devices\Models\Device;
use App\Domain\Platform\Actions\CreateClient;
use App\Domain\Platform\Actions\IssueFirstPassword;
use App\Domain\Tenancy\BusinessType;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreClientRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ADR 0015: the operator console's clients. Reading across businesses is
 * allowed for operators by row-level security; anything inside a business
 * is read in that business's context.
 */
class ClientController extends Controller
{
    private const string FIRST_PASSWORD = 'admin.first_password';

    public function index(TenantContext $tenant): Response
    {
        $clients = Business::query()
            ->orderBy('created_at')
            ->get()
            ->map(fn (Business $business): array => $this->summary($tenant, $business))
            ->all();

        return Inertia::render('admin/clients/index', ['clients' => $clients]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/clients/create', [
            'businessTypes' => array_map(
                fn (BusinessType $type): array => ['value' => $type->value, 'label' => $type->label()],
                BusinessType::cases(),
            ),
        ]);
    }

    public function store(StoreClientRequest $request, CreateClient $createClient): RedirectResponse
    {
        $result = $createClient->handle(
            $this->operator($request),
            $request->ownerName(),
            $request->ownerPhone(),
            $request->toBusiness(),
        );

        $this->flashFirstPassword($request, $result['owner'], $result['first_password']);

        return to_route('admin.clients.show', $result['business']);
    }

    public function show(Request $request, Business $business, TenantContext $tenant): Response
    {
        $firstPassword = $request->session()->get(self::FIRST_PASSWORD);

        return Inertia::render('admin/clients/show', [
            'client' => [
                ...$this->summary($tenant, $business),
                'trading_name' => $business->trading_name,
                'business_type' => $business->business_type->label(),
                'vat_registered' => $business->vat_registered,
                'base_currency' => $business->base_currency,
            ],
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

    /**
     * @return array{id: string, name: string, created_at: string|null, owner: array{name: string, phone: string|null, waiting_for_first_sign_in: bool, two_factor: bool}|null, shops: int, devices: int}
     */
    private function summary(TenantContext $tenant, Business $business): array
    {
        $owner = IssueFirstPassword::ownerOf($tenant, $business);

        [$shops, $devices] = $tenant->runAs($business->id, fn (): array => [
            Store::query()->whereNull('archived_at')->count(),
            Device::query()->where('status', Device::ACTIVE)->count(),
        ]);

        return [
            'id' => $business->id,
            'name' => $business->trading_name ?? $business->name,
            'created_at' => $business->created_at?->toIso8601String(),
            'owner' => $owner === null ? null : [
                'name' => $owner->name,
                'phone' => $owner->phone,
                'waiting_for_first_sign_in' => $owner->must_change_password,
                'two_factor' => $owner->two_factor_confirmed_at !== null,
            ],
            'shops' => $shops,
            'devices' => $devices,
        ];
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

    private function operator(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->is_platform_operator, 404);

        return $user;
    }
}
