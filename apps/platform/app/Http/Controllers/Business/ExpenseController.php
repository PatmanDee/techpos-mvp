<?php

namespace App\Http\Controllers\Business;

use App\Domain\Credit\PaymentWays;
use App\Domain\Expenses\Actions\RecordExpense;
use App\Domain\Expenses\Actions\RecordPayOutAsExpense;
use App\Domain\Expenses\Actions\ReverseExpense;
use App\Domain\Expenses\Data\ExpenseFilters;
use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Expenses\ExpenseList;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Photos\ReceiptPhotos;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentMethodKey;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SetTenantContext;
use App\Http\Requests\Business\Expenses\ListExpensesRequest;
use App\Http\Requests\Business\Expenses\RecordPayOutRequest;
use App\Http\Requests\Business\Expenses\ReverseExpenseRequest;
use App\Http\Requests\Business\Expenses\StoreExpenseRequest;
use App\Http\Requests\Business\WalletAdjustRequest;
use App\Support\Http\Pagination;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * EXP-01, SHF-03, ADR 0035: Insights ▸ Expenses. The list with its total
 * and the till pay-outs not recorded yet, recording an expense paid outside
 * the till, reversing one, and the receipt photo.
 */
class ExpenseController extends Controller
{
    private const int PER_PAGE = 25;

    /** Pay-outs shown at once; recording one brings up the next. */
    private const int PAY_OUTS = 10;

    public function index(ListExpensesRequest $request, ExpenseList $list): Response
    {
        $filters = $request->filters();
        $base = SetTenantContext::requireMembership($request)->business->base_currency;
        $page = Pagination::query($list->query($filters), Pagination::perPage($request, self::PER_PAGE));
        $canManage = Gate::allows('manage', Expense::class);
        $methods = PaymentMethod::query()->get()->mapWithKeys(fn (PaymentMethod $m): array => [$m->id => $m->displayName()])->all();

        return Inertia::render('business/expenses/index', [
            'expenses' => [
                'data' => array_map(fn (Expense $expense): array => self::row($expense, $methods), array_values($page->items())),
                'pagination' => Pagination::props($page),
            ],
            'total' => ['currency' => $base, 'amount' => (string) $list->total($filters, $base)->getAmount()],
            'pay_outs' => $canManage ? self::payOuts($list, $filters) : null,
            'filters' => $filters->toQuery(),
            'options' => ['stores' => self::stores(), 'categories' => self::categories()],
            'can_manage' => $canManage,
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('manage', Expense::class);

        $methods = [];

        foreach (PaymentWays::all() as $key => $method) {
            $methods[] = ['value' => $key, 'label' => $method->displayName()];
        }

        return Inertia::render('business/expenses/create', [
            'stores' => self::stores(activeOnly: true),
            'categories' => self::categories(),
            'currencies' => WalletAdjustRequest::currencies(),
            'methods' => $methods,
            'today' => CarbonImmutable::now(TaxRates::TIMEZONE)->toDateString(),
        ]);
    }

    public function store(StoreExpenseRequest $request, RecordExpense $record): RedirectResponse
    {
        $record->handle($request->toExpense(), SetTenantContext::membership($request)?->id);
        self::toast('recorded');

        return to_route('business.expenses.index');
    }

    public function payOut(RecordPayOutRequest $request, string $event, RecordPayOutAsExpense $record): RedirectResponse
    {
        $record->handle(CashEvent::query()->findOrFail($event), $request->category(), SetTenantContext::membership($request)?->id, $request->boolean('confirmed'));
        self::toast('recorded');

        return self::toList();
    }

    public function reverse(ReverseExpenseRequest $request, string $expense, ReverseExpense $reverse): RedirectResponse
    {
        $reverse->handle(Expense::query()->findOrFail($expense), $request->string('reason')->trim()->value(), SetTenantContext::membership($request)?->id);
        self::toast('reversed');

        return self::toList();
    }

    public function photo(string $expense): HttpResponse
    {
        Gate::authorize('viewAny', Expense::class);

        $path = Expense::query()->findOrFail($expense)->photo_path;
        abort_if($path === null, 404);

        return ReceiptPhotos::disk()->response($path, null, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param  array<string, string>  $methods  Names by payment method id.
     * @return array<string, mixed>
     */
    private static function row(Expense $expense, array $methods): array
    {
        return [
            'id' => $expense->id,
            'day' => $expense->spent_on->format('Y-m-d'),
            'category' => $expense->category->label(),
            'shop' => self::text($expense->getAttribute('store_name')),
            'currency' => $expense->currency,
            'amount' => (string) $expense->money()->getAmount(),
            'rate' => rtrim(rtrim($expense->rate, '0'), '.'),
            'method' => $methods[$expense->payment_method_id ?? ''] ?? PaymentMethodKey::tryFrom($expense->method)?->label() ?? $expense->method,
            'note' => $expense->note,
            'by' => self::text($expense->getAttribute('member_name')),
            'till' => self::text($expense->getAttribute('till_name')),
            'has_photo' => $expense->photo_path !== null,
            'reversed' => $expense->getAttribute('reversed_id') !== null,
            'reversed_note' => self::text($expense->getAttribute('reversed_note')),
        ];
    }

    /**
     * @return array{count: int, data: list<array<string, string|null>>}
     */
    private static function payOuts(ExpenseList $list, ExpenseFilters $filters): array
    {
        $query = $list->payOuts($filters);

        return [
            'count' => (clone $query)->count(),
            'data' => array_values($query->limit(self::PAY_OUTS)->get()->map(fn (CashEvent $event): array => [
                'id' => $event->id,
                'at' => $event->device_created_at->copy()->setTimezone(TaxRates::TIMEZONE)->format('Y-m-d H:i'),
                'currency' => $event->currency,
                'amount' => $event->currency === null || $event->amount_minor === null ? null : (string) Money::ofMinor($event->amount_minor, $event->currency)->getAmount(),
                'reason' => $event->reason?->value,
                'note' => $event->note,
                'till' => self::text($event->getAttribute('till_name')),
                'by' => self::text($event->getAttribute('member_name')),
            ])->all()),
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private static function stores(bool $activeOnly = false): array
    {
        $query = Store::query()->orderBy('name');

        if ($activeOnly) {
            $query->whereNull('archived_at');
        }

        return array_values($query->get(['id', 'name'])->map(fn (Store $s): array => ['id' => $s->id, 'name' => $s->name])->all());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private static function categories(): array
    {
        return array_map(fn (ExpenseCategory $c): array => ['value' => $c->value, 'label' => $c->label()], ExpenseCategory::cases());
    }

    private static function toast(string $key): void
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('backoffice.expenses.toasts.'.$key)]);
    }

    /** Back to the list as it was filtered. */
    private static function toList(): RedirectResponse
    {
        return back(fallback: route('business.expenses.index'));
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
