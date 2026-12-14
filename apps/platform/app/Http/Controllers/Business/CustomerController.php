<?php

namespace App\Http\Controllers\Business;

use App\Domain\Audit\Audit;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Credit\AccountCard;
use App\Domain\Customers\Actions\ManageCustomers;
use App\Domain\Customers\ConsentPurpose;
use App\Domain\Customers\CustomerHistory;
use App\Domain\Customers\CustomerPriceLevel;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerConsent;
use App\Domain\Customers\Models\CustomerGroup;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Money\CustomerSpend;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Wallet\Models\WalletEntry;
use App\Domain\Wallet\WalletLedger;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\CustomerEraseRequest;
use App\Http\Requests\Business\CustomerRequest;
use App\Http\Requests\Business\WalletAdjustRequest;
use App\Support\Http\Pagination;
use App\Support\Http\Sorting;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CUS-01 to CUS-05, ADR 0031: customers in the back office. The list (25
 * to a page, active or archived, by group, searchable by name or phone),
 * the form, one customer's page (details, spend, purchases, consent
 * history), consent changes, the data download and erasing.
 */
class CustomerController extends Controller
{
    public const int PER_PAGE = 25;

    public const int PURCHASES_PER_PAGE = 20;

    private const int WALLET_ENTRIES = 20;

    private const array SORTS = ['name', 'created_at'];

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Customer::class);

        $archived = $request->string('status')->value() === 'archived';
        $q = trim($request->string('q')->value());
        $group = $request->string('group')->value();
        $sorting = Sorting::from($request, self::SORTS, 'name');
        $digits = preg_replace('/\D/', '', $q) ?? '';

        $query = Customer::query()->listed()
            ->when($archived, fn ($query) => $query->whereNotNull('archived_at'), fn ($query) => $query->whereNull('archived_at'))
            ->when($group !== '', fn ($query) => $query->where('customer_group_id', $group))
            ->when($q !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'ilike', '%'.addcslashes($q, '%_\\').'%')
                ->when(strlen($digits) >= 3, fn ($phone) => $phone->orWhere('phone', 'like', '%'.ltrim($digits, '0').'%'))))
            ->orderBy($sorting->key, $sorting->direction())
            ->orderBy('id');

        $page = Pagination::query($query, Pagination::perPage($request, self::PER_PAGE));
        /** @var list<Customer> $customers */
        $customers = array_values($page->getCollection()->all());
        $spend = $this->spendOf($customers);
        $groups = CustomerGroup::query()->pluck('name', 'id');
        $levels = PriceLevel::query()->pluck('name', 'id');

        return Inertia::render('business/customers/index', [
            'customers' => array_map(fn (Customer $customer): array => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'group' => $customer->customer_group_id === null ? null : $groups[$customer->customer_group_id] ?? null,
                'level' => $customer->price_level_id === null ? null : $levels[$customer->price_level_id] ?? null,
                'consents_messages' => $customer->consents_messages,
                'spend' => isset($spend[$customer->id]) ? self::money($spend[$customer->id]['spend']->inBase) : null,
                'last_at' => $spend[$customer->id]['last_at'] ?? null,
                'archived' => $customer->archived_at !== null,
            ], $customers),
            'pagination' => Pagination::props($page),
            'filters' => ['status' => $archived ? 'archived' : 'active', 'q' => $q === '' ? null : $q, 'group' => $group === '' ? null : $group],
            'sort' => $sorting->props(),
            'groups' => $this->groups(),
            'counts' => [
                'active' => Customer::query()->listed()->whereNull('archived_at')->count(),
                'archived' => Customer::query()->listed()->whereNotNull('archived_at')->count(),
            ],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('manage', Customer::class);

        return $this->form(null);
    }

    public function store(CustomerRequest $request, ManageCustomers $customers): RedirectResponse
    {
        $customer = $customers->create($request->toData(), $request->messagesConsent(), SetTenantContext::membership($request)?->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.customers.toasts.added')]);

        return to_route('business.customers.show', $customer);
    }

    public function show(Request $request, Customer $customer, CustomerHistory $history, CustomerPriceLevel $levels, WalletLedger $wallet, AccountCard $account): Response
    {
        Gate::authorize('viewAny', Customer::class);
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);

        $spend = $history->spend($customer, $this->baseCurrency());
        $page = Pagination::query(
            $history->sales($customer)->orderByDesc('device_created_at')->orderByDesc('id'),
            self::PURCHASES_PER_PAGE,
        );
        /** @var list<Sale> $sales */
        $sales = array_values($page->getCollection()->all());
        $saleIds = array_map(fn (Sale $sale): string => $sale->id, $sales);
        $voided = SaleVoid::query()->whereIn('sale_id', $saleIds)->pluck('sale_id')->all();
        $refunded = [];

        foreach (Refund::query()->whereIn('sale_id', $saleIds)->get(['sale_id', 'total_minor']) as $refund) {
            $refunded[$refund->sale_id] = ($refunded[$refund->sale_id] ?? 0) + $refund->total_minor;
        }
        $level = $levels->of($customer);

        return Inertia::render('business/customers/show', [
            'customer' => [
                ...$this->profile($customer),
                'group' => $customer->customer_group_id === null ? null : CustomerGroup::query()->whereKey($customer->customer_group_id)->value('name'),
                'own_level' => $customer->price_level_id === null ? null : PriceLevel::query()->whereKey($customer->price_level_id)->value('name'),
                'buys_at' => $level === null ? null : PriceLevel::query()->whereKey($level)->value('name'),
                'consents_details' => $customer->consents_details,
                'consents_messages' => $customer->consents_messages,
                'created_via' => $customer->created_via,
                'created_at' => $customer->created_at?->toIso8601String(),
                'archived' => $customer->archived_at !== null,
            ],
            // WAL-01, ADR 0032: store credit per currency and the latest entries.
            'wallet' => [
                'balances' => array_map(self::money(...), $wallet->balancesOf($customer)),
                'entries' => array_values(WalletEntry::query()->where('customer_id', $customer->id)
                    ->orderByDesc('occurred_at')->orderByDesc('id')->limit(self::WALLET_ENTRIES)->get()
                    ->map(fn (WalletEntry $entry): array => [
                        'id' => $entry->id,
                        'kind' => $entry->kind->value,
                        'amount' => self::money(Money::ofMinor($entry->amount_minor, $entry->currency)),
                        'note' => $entry->note,
                        'at' => $entry->occurred_at->toIso8601String(),
                    ])->all()),
                'currencies' => WalletAdjustRequest::currencies(),
                'can_adjust' => Gate::allows('adjust', WalletEntry::class),
                // WAL-04, ADR 0032 part 9: only with a number and consent (CUS-02).
                'can_message' => $customer->phone !== null && $customer->consents_messages && Gate::allows('send', BusinessMessage::class),
            ],
            // CRD-01 to CRD-03, ADR 0033: the credit book card.
            'credit' => $account->for($customer),
            'spend' => [
                'in_base' => self::money($spend['spend']->inBase),
                'per_currency' => array_map(self::money(...), $spend['spend']->perCurrency),
                'sales' => $spend['sales'],
                'last_at' => $spend['last_at'],
            ],
            'purchases' => [
                'data' => array_map(fn (Sale $sale): array => [
                    'id' => $sale->id,
                    'receipt_number' => $sale->receipt_number,
                    'at' => $sale->device_created_at->toIso8601String(),
                    'total' => self::money(Money::ofMinor($sale->total_minor, $sale->currency)),
                    'refunded' => isset($refunded[$sale->id]) ? self::money(Money::ofMinor($refunded[$sale->id], $sale->currency)) : null,
                    'voided' => in_array($sale->id, $voided, true),
                ], $sales),
                'pagination' => Pagination::props($page),
            ],
            'consents' => $this->consents($customer),
            'can' => ['manage' => Gate::allows('manage', Customer::class), 'erase' => Gate::allows('erase', Customer::class)],
        ]);
    }

    public function edit(Customer $customer): Response
    {
        Gate::authorize('manage', Customer::class);
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);

        return $this->form($customer);
    }

    public function update(CustomerRequest $request, Customer $customer, ManageCustomers $customers): RedirectResponse
    {
        abort_if($customer->erased_at !== null || $customer->merged_into_id !== null, 404);

        $customers->update($customer, $request->toData());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.customers.toasts.saved')]);

        return to_route('business.customers.show', $customer);
    }

    public function archive(Customer $customer, ManageCustomers $customers): RedirectResponse
    {
        Gate::authorize('manage', Customer::class);

        $customers->archive($customer);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.customers.toasts.archived')]);

        return back();
    }

    public function restore(Customer $customer, ManageCustomers $customers): RedirectResponse
    {
        Gate::authorize('manage', Customer::class);

        $customers->restore($customer);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.customers.toasts.restored')]);

        return back();
    }

    public function consent(Request $request, Customer $customer, ManageCustomers $customers): RedirectResponse
    {
        Gate::authorize('manage', Customer::class);
        abort_if($customer->erased_at !== null, 404);

        $request->validate([
            'purpose' => ['required', Rule::enum(ConsentPurpose::class)],
            'granted' => ['required', 'boolean'],
        ]);

        $customers->changeConsent($customer, ConsentPurpose::from($request->string('purpose')->value()), $request->boolean('granted'), SetTenantContext::membership($request)?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.customers.toasts.consent')]);

        return back();
    }

    /**
     * CUS-05: everything kept about the customer, as one JSON file.
     */
    public function export(Customer $customer, CustomerHistory $history, Audit $audit): StreamedResponse
    {
        Gate::authorize('manage', Customer::class);
        abort_if($customer->erased_at !== null, 404);

        $sales = $history->sales($customer)->orderBy('device_created_at')->get(['id', 'receipt_number', 'currency', 'total_minor', 'device_created_at']);
        $data = [
            'exported_at' => now()->toIso8601String(),
            'customer' => [
                ...$this->profile($customer),
                'group' => $customer->customer_group_id === null ? null : CustomerGroup::query()->whereKey($customer->customer_group_id)->value('name'),
                'created_at' => $customer->created_at?->toIso8601String(),
            ],
            'consents' => $this->consents($customer),
            'purchases' => array_values($sales->map(fn (Sale $sale): array => [
                'receipt_number' => $sale->receipt_number,
                'at' => $sale->device_created_at->toIso8601String(),
                'total' => self::money(Money::ofMinor($sale->total_minor, $sale->currency)),
            ])->all()),
        ];

        $audit->record('customer.exported', $customer);

        return response()->streamDownload(
            function () use ($data): void {
                echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            },
            'customer-'.$customer->id.'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    public function erase(CustomerEraseRequest $request, Customer $customer, ManageCustomers $customers): RedirectResponse
    {
        abort_if($customer->merged_into_id !== null, 404);

        $customers->erase($customer, SetTenantContext::membership($request)?->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.customers.toasts.erased')]);

        return to_route('business.customers.index');
    }

    private function form(?Customer $customer): Response
    {
        return Inertia::render('business/customers/form', [
            'customer' => $customer === null ? null : [
                ...$this->profile($customer),
                'archived' => $customer->archived_at !== null,
            ],
            'groups' => $this->groups(),
            'levels' => array_values(PriceLevel::query()->whereNull('archived_at')->orderBy('position')->get(['id', 'name'])
                ->map(fn (PriceLevel $level): array => ['id' => $level->id, 'name' => $level->name])->all()),
            'digits' => ['tin' => config()->integer('pos.tax_ids.tin_digits'), 'vat_number' => config()->integer('pos.tax_ids.vat_number_digits')],
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    private function profile(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'address' => $customer->address,
            'tin' => $customer->tin,
            'vat_number' => $customer->vat_number,
            'notes' => $customer->notes,
            'customer_group_id' => $customer->customer_group_id,
            'price_level_id' => $customer->price_level_id,
        ];
    }

    /**
     * @return list<array{id: string, name: string, archived: bool}>
     */
    private function groups(): array
    {
        return array_values(CustomerGroup::query()->orderByRaw('archived_at is not null')->orderBy('name')->get()
            ->map(fn (CustomerGroup $group): array => ['id' => $group->id, 'name' => $group->name, 'archived' => $group->archived_at !== null])
            ->all());
    }

    /**
     * The consent history, newest first, with who recorded it and where.
     *
     * @return list<array{purpose: string, granted: bool, source: string, by: string|null, device: string|null, at: string}>
     */
    private function consents(Customer $customer): array
    {
        $consents = CustomerConsent::query()->where('customer_id', $customer->id)
            ->orderByDesc('occurred_at')->orderByDesc('created_at')->orderBy('purpose')->get();
        $people = Membership::query()->whereIn('id', $consents->pluck('membership_id')->filter()->unique())->pluck('display_name', 'id');
        $devices = Device::query()->whereIn('id', $consents->pluck('device_id')->filter()->unique())->pluck('name', 'id');

        return array_values($consents->map(fn (CustomerConsent $consent): array => [
            'purpose' => $consent->purpose->value,
            'granted' => $consent->granted,
            'source' => $consent->source->value,
            'by' => $consent->membership_id === null ? null : self::name($people[$consent->membership_id] ?? null),
            'device' => $consent->device_id === null ? null : self::name($devices[$consent->device_id] ?? null),
            'at' => $consent->occurred_at->toIso8601String(),
        ])->all());
    }

    /**
     * Spend and last visit of the customers on one page, in a few queries.
     *
     * @param  list<Customer>  $customers
     * @return array<string, array{spend: CustomerSpend, last_at: string|null}>
     */
    private function spendOf(array $customers): array
    {
        if ($customers === []) {
            return [];
        }

        $ids = array_map(fn (Customer $customer): string => $customer->id, $customers);
        $rootOf = array_combine($ids, $ids);

        foreach (Customer::query()->whereIn('merged_into_id', $ids)->get(['id', 'merged_into_id']) as $merged) {
            $rootOf[$merged->id] = (string) $merged->merged_into_id;
        }

        $sales = Sale::query()->whereIn('customer_id', array_keys($rootOf))
            ->whereNotIn('id', SaleVoid::query()->select('sale_id'))
            ->get(['id', 'customer_id', 'currency', 'rate', 'total_minor', 'device_created_at']);
        $refunds = Refund::query()->whereIn('sale_id', $sales->pluck('id'))->get(['sale_id', 'currency', 'rate', 'total_minor'])->groupBy('sale_id');

        /** @var array<string, list<array{0: Money, 1: string}>> $amounts */
        $amounts = [];
        /** @var array<string, string> $last */
        $last = [];

        foreach ($sales as $sale) {
            $root = $rootOf[(string) $sale->customer_id] ?? null;

            if ($root === null) {
                continue;
            }

            $amounts[$root][] = [Money::ofMinor($sale->total_minor, $sale->currency), $sale->rate];
            $at = $sale->device_created_at->toIso8601String();
            $last[$root] = max($last[$root] ?? '', $at);

            foreach ($refunds[$sale->id] ?? [] as $refund) {
                $amounts[$root][] = [Money::ofMinor(-$refund->total_minor, $refund->currency), $refund->rate];
            }
        }

        $base = $this->baseCurrency();
        $result = [];

        foreach ($amounts as $root => $list) {
            $result[$root] = ['spend' => CustomerSpend::of($list, $base), 'last_at' => $last[$root] ?? null];
        }

        return $result;
    }

    private function baseCurrency(): string
    {
        return Business::query()->findOrFail(app(TenantContext::class)->requireBusinessId())->base_currency;
    }

    /**
     * Minor units for sums, and the decimal string to show (ADR 0002).
     *
     * @return array{currency: string, minor: int, amount: string}
     */
    private static function money(Money $money): array
    {
        return [
            'currency' => $money->getCurrency()->getCurrencyCode(),
            'minor' => $money->getMinorAmount()->toInt(),
            'amount' => (string) $money->getAmount(),
        ];
    }

    private static function name(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
