<?php

namespace App\Domain\Audit;

use App\Domain\Audit\Models\AuditLogEntry;
use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use App\Domain\Catalogue\Models\Product;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerGroup;
use App\Domain\Devices\Models\Device;
use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Domain\Payments\Models\PaymentMethod;
use App\Domain\Payments\PaymentMethodKey;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * LPV-03, ADR 0024: the audit log as the Activity page shows it. Each entry
 * becomes one plain sentence ("Added the category Bakery"), the person who
 * did it, and the till it came from. Sentences are built only from fields
 * known to be safe to show: names, codes, counts, currencies and rates.
 * Never raw ids, PIN data or cost amounts; an action this class does not
 * know is described by its name alone. Reads the current business.
 */
final class ActivityFeed
{
    /**
     * The areas to filter by, each the action prefixes it covers.
     */
    public const array AREAS = [
        'products' => ['product.', 'category.', 'price_level.'],
        'staff' => ['employee.', 'role.', 'pin.'],
        'shops' => ['store.', 'counter.', 'device.'],
        'money' => ['currency.', 'exchange_rate.', 'payment_method.', 'payment_fee.', 'payment_method_price.', 'payment_check.'],
        'sales' => ['sale.', 'refund.', 'exchange.', 'ticket.'],
        'stock' => ['stock.'],
        'suppliers' => ['supplier.'],
        'customers' => ['customer.', 'customer_group.', 'wallet.', 'credit.'],
        'shifts' => ['shift.', 'cash.', 'drawer.'],
        'expenses' => ['expense.'],
        'business' => ['business.'],
    ];

    /**
     * The column that names each kind of subject, for entries whose own
     * fields do not carry a name.
     */
    private const array LABELS = [
        Product::class => 'name',
        Category::class => 'name',
        PriceLevel::class => 'name',
        Role::class => 'name',
        Store::class => 'name',
        Counter::class => 'name',
        Device::class => 'name',
        BusinessCurrency::class => 'currency',
        CustomerGroup::class => 'name',
    ];

    /** @var array<string, string> */
    private array $labels = [];

    /** @var array<string, string> */
    private array $people = [];

    /** @var array<string, string> */
    private array $devices = [];

    /**
     * The entries in one area, by action prefix.
     *
     * @param  Builder<AuditLogEntry>  $query
     * @return Builder<AuditLogEntry>
     */
    public static function inArea(Builder $query, string $area): Builder
    {
        return $query->where(function (Builder $inner) use ($area): void {
            foreach (self::AREAS[$area] ?? [] as $prefix) {
                $inner->orWhere('action', 'like', addcslashes($prefix, '\\%_').'%');
            }
        });
    }

    public static function area(string $action): ?string
    {
        foreach (self::AREAS as $area => $prefixes) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($action, $prefix)) {
                    return $area;
                }
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, AuditLogEntry>  $entries
     * @return list<array{id: string, at: string, actor: string|null, via: string|null, area: string|null, summary: string}>
     */
    public function rows(Collection $entries): array
    {
        $this->load($entries);

        return array_values($entries->map(fn (AuditLogEntry $entry): array => [
            'id' => $entry->id,
            'at' => $entry->created_at->toIso8601String(),
            'actor' => $entry->actor_user_id === null ? null : ($this->people[$entry->actor_user_id] ?? null),
            'via' => $entry->device_id === null ? null : ($this->devices[$entry->device_id] ?? null),
            'area' => self::area($entry->action),
            'summary' => $this->summary($entry),
        ])->all());
    }

    /**
     * Names for the page's people, tills and subjects: one query per kind.
     *
     * @param  Collection<int, AuditLogEntry>  $entries
     */
    private function load(Collection $entries): void
    {
        $memberships = Membership::query()
            ->whereIn('id', $entries->where('subject_type', Membership::class)->pluck('subject_id')->filter()->unique()->values())
            ->get(['id', 'user_id']);

        $userIds = $entries->pluck('actor_user_id')
            ->merge($memberships->pluck('user_id'))
            ->merge($entries->map(fn (AuditLogEntry $entry): mixed => $entry->after['user_id'] ?? null))
            ->filter(fn (mixed $id): bool => is_string($id) && Str::isUuid($id))
            ->unique()
            ->values();

        // People are global (not tenant data), so their names are read by id.
        foreach (User::query()->whereIn('id', $userIds)->pluck('name', 'id') as $id => $name) {
            $this->people[(string) $id] = self::text($name);
        }

        foreach ($memberships as $membership) {
            $this->labels[Membership::class.':'.$membership->id] = $this->people[$membership->user_id] ?? '';
        }

        $deviceIds = $entries->pluck('device_id')
            ->merge($entries->where('subject_type', Device::class)->pluck('subject_id'))
            ->filter()
            ->unique()
            ->values();

        foreach (Device::query()->whereIn('id', $deviceIds)->pluck('name', 'id') as $id => $name) {
            $this->devices[(string) $id] = self::text($name);
            $this->labels[Device::class.':'.$id] = self::text($name);
        }

        foreach (self::LABELS as $class => $column) {
            if ($class === Device::class) {
                continue;
            }

            $ids = $entries->where('subject_type', $class)->pluck('subject_id')->filter()->unique()->values();

            if ($ids->isEmpty()) {
                continue;
            }

            foreach ($class::query()->whereIn('id', $ids)->pluck($column, 'id') as $id => $label) {
                $this->labels[$class.':'.$id] = self::text($label);
            }
        }

        // CUS-05, ADR 0031: a customer's entries hold no personal details;
        // the name is read from the customer now, so erasing leaves none.
        $customerIds = $entries->where('subject_type', Customer::class)->pluck('subject_id')->filter()->unique()->values();

        foreach (Customer::query()->whereIn('id', $customerIds)->get(['id', 'name', 'erased_at']) as $customer) {
            $this->labels[Customer::class.':'.$customer->id] = $customer->erased_at === null
                ? $customer->name
                : self::text(__('backoffice.customers.erased_name'));
        }

        $methodIds = $entries->where('subject_type', PaymentMethod::class)->pluck('subject_id')->filter()->unique()->values();

        foreach (PaymentMethod::query()->whereIn('id', $methodIds)->get() as $method) {
            $this->labels[PaymentMethod::class.':'.$method->id] = $method->displayName();
        }
    }

    private function summary(AuditLogEntry $entry): string
    {
        $after = $entry->after ?? [];
        $before = $entry->before ?? [];
        $text = fn (string $key, array $from = []): string => self::text(($from === [] ? $after : $from)[$key] ?? null);
        $name = fn (): string => self::first($text('name'), $text('name', $before), $this->subject($entry));
        $person = fn (): string => self::first($this->subject($entry), $this->people[self::text($after['user_id'] ?? null)] ?? '');
        $method = fn (string $value): string => PaymentMethodKey::tryFrom($value)?->label() ?? $value;

        [$key, $params] = match ($entry->action) {
            'product.created', 'product.archived', 'product.restored',
            'category.created', 'category.archived',
            'price_level.created', 'price_level.archived',
            'role.created', 'role.updated', 'role.archived',
            'counter.created', 'counter.archived',
            'store.created', 'store.updated',
            'payment_method.created', 'payment_method.updated', 'payment_method.archived', 'payment_method.restored',
            'device.registered', 'device.deactivated', 'device.recovery_started',
            'business.created' => [$entry->action, ['name' => $name()]],
            'product.updated' => [$entry->action, ['name' => $this->subject($entry)]],
            'product.image_added', 'product.image_removed', 'product.images_reordered' => [$entry->action, ['name' => self::first($text('product'), $this->subject($entry))]],
            'product.imported' => [$entry->action, ['file' => $text('file'), 'created' => $text('created'), 'updated' => $text('updated')]],
            'product.bulk_updated' => [$entry->action, ['count' => $text('products')]],
            'category.updated', 'price_level.updated', 'counter.updated' => [$entry->action, ['from' => $text('name', $before), 'name' => $text('name')]],
            'store.archived' => [$entry->action, ['name' => self::first($this->subject($entry), $text('code'))]],
            'employee.added' => [$entry->action, ['name' => $person(), 'role' => $text('role')]],
            'employee.role_changed' => [$entry->action, ['name' => $person(), 'from' => $text('role', $before), 'to' => $text('role')]],
            'employee.pin_set', 'employee.deactivated', 'pin.failed' => [$entry->action, ['name' => $person()]],
            'currency.enabled', 'currency.disabled', 'currency.updated' => [$entry->action, ['currency' => self::first($text('currency'), $this->subject($entry))]],
            'exchange_rate.set' => [
                $text('rate') === '' ? 'exchange_rate.removed' : ($text('shop') === '' ? $entry->action : 'exchange_rate.set_shop'),
                ['currency' => $text('currency'), 'rate' => $text('rate'), 'shop' => $text('shop')],
            ],
            'payment_fee.set', 'payment_method_price.set' => [$entry->action, ['method' => $method($text('method')), 'currency' => $text('currency')]],
            'sale.price_overridden' => [
                $text('approver') === '' ? $entry->action : 'sale.price_overridden_approved',
                ['item' => $text('item'), 'receipt' => $text('receipt'), 'from' => $text('from'), 'to' => $text('to'), 'approver' => $text('approver')],
            ],
            'sale.discount_approved' => [$entry->action, ['item' => $text('item'), 'receipt' => $text('receipt'), 'discount' => $text('discount'), 'approver' => $text('approver')]],
            'sale.cart_discount_approved' => [$entry->action, ['receipt' => $text('receipt'), 'discount' => $text('discount'), 'approver' => $text('approver')]],
            'sale.price_level_approved' => [$entry->action, ['receipt' => $text('receipt'), 'level' => $text('level'), 'approver' => $text('approver')]],
            // CRD-02, ADR 0033.
            'sale.credit_limit_approved' => [$entry->action, ['receipt' => $text('receipt'), 'amount' => $text('amount'), 'approver' => $text('approver')]],
            'refund.created' => [
                $text('sale_receipt') === '' ? 'refund.created_no_sale' : $entry->action,
                ['receipt' => $text('receipt'), 'sale_receipt' => $text('sale_receipt'), 'total' => $text('total')],
            ],
            'refund.approved' => [$entry->action, ['receipt' => $text('receipt'), 'total' => $text('total'), 'approver' => $text('approver')]],
            'sale.voided' => [$entry->action, ['receipt' => $text('receipt'), 'total' => $text('total'), 'approver' => $text('approver')]],
            // RET-04, ADR 0026 part 9.
            'exchange.made' => [$entry->action, [
                'receipt' => $text('receipt'), 'sale_receipt' => $text('sale_receipt'), 'returned' => $text('returned'),
                'credit' => $text('credit'), 'new_total' => $text('new_total'),
            ]],
            // LPV-01, ADR 0030: an open ticket deleted on a till.
            'ticket.deleted' => [$text('approver') === '' ? $entry->action : 'ticket.deleted_approved', [
                'ticket' => self::ticketName($text('number'), $text('name')),
                'total' => $text('total'),
                'lines' => trans_choice('backoffice.activity.lines', (int) $text('lines'), ['count' => $text('lines')]),
                'approver' => $text('approver'),
            ]],
            // TKT-02, ADR 0030 part 6b: tickets merged and split on a till.
            'ticket.merged' => [$entry->action.match ($text('flag')) {
                'ticket_merge_stale' => '_stale',
                'ticket_closed' => '_closed',
                default => '',
            }, [
                'ticket' => self::ticketName($text('number'), $text('name')),
                'into' => self::ticketName($text('into_number'), $text('into_name')),
                'total' => $text('total'),
                'lines' => trans_choice('backoffice.activity.lines', (int) $text('lines'), ['count' => $text('lines')]),
            ]],
            'ticket.split' => [$entry->action.($text('flag') === 'ticket_closed' ? '_closed' : ''), [
                'ticket' => self::ticketName($text('number'), $text('name')),
                'from' => self::ticketName($text('from_number'), $text('from_name')),
                'total' => $text('total'),
                'lines' => trans_choice('backoffice.activity.lines', (int) $text('lines'), ['count' => $text('lines')]),
            ]],
            'stock.adjusted' => [$text('lines') === '1' ? 'stock.adjusted_one' : $entry->action, [
                'shop' => $text('shop'),
                'count' => $text('lines'),
                'reason' => Str::lower(AdjustmentReason::tryFrom($text('reason'))?->label() ?? $text('reason')),
            ]],
            'stock.received' => [
                $entry->action.($text('supplier') === '' ? '' : '_from').($text('lines') === '1' ? '_one' : ''),
                ['count' => $text('lines'), 'supplier' => $text('supplier'), 'shop' => $text('shop'), 'number' => $text('number')],
            ],
            'stock.receipt_reversed' => [
                $entry->action.($text('lines') === '1' ? '_one' : ''),
                ['count' => $text('lines'), 'reverses' => $text('reverses'), 'shop' => $text('shop'), 'number' => $text('number')],
            ],
            // ADR 0029: stock counts.
            'stock.count_created', 'stock.count_updated', 'stock.count_finished', 'stock.count_reopened', 'stock.count_cancelled' => [
                $entry->action,
                ['number' => $text('number'), 'shop' => $text('shop')],
            ],
            'stock.count_started', 'stock.count_recount' => [
                $entry->action.($text('items') === '1' ? '_one' : ''),
                ['number' => $text('number'), 'shop' => $text('shop'), 'count' => $text('items')],
            ],
            'stock.counted' => [
                $entry->action.($text('items') === '1' ? '_one' : ''),
                ['number' => $text('number'), 'shop' => $text('shop'), 'count' => $text('items'), 'changed' => $text('changed')],
            ],
            'supplier.created', 'supplier.archived', 'supplier.restored' => [$entry->action, ['name' => $text('name')]],
            // SUP-09: an order sent to a supplier by WhatsApp.
            'supplier.order_sent' => [
                $entry->action.($text('lines') === '1' ? '_one' : ''),
                ['number' => $text('number'), 'supplier' => $text('supplier'), 'shop' => $text('shop'), 'count' => $text('lines')],
            ],
            'supplier.updated' => [$text('name', $before) === $text('name') ? $entry->action : 'supplier.renamed', ['from' => $text('name', $before), 'name' => $text('name')]],
            // CUS-01 to CUS-05, ADR 0031.
            'customer.created', 'customer.updated', 'customer.archived', 'customer.restored',
            'customer.exported', 'customer.merged' => [$entry->action, ['name' => $this->subject($entry)]],
            'customer.erased' => [$entry->action, []],
            'customer.consent_changed' => [
                'customer.consent_'.($text('purpose') === 'details' ? 'details' : 'messages').'_'.(($after['granted'] ?? null) === true ? 'granted' : 'withdrawn'),
                ['name' => $this->subject($entry)],
            ],
            // ADR 0032: a store credit adjustment, by its signed amount.
            'wallet.adjusted' => [$entry->action, ['name' => $this->subject($entry), 'amount' => self::amount($text('currency'), $after['amount_minor'] ?? null)]],
            // ADR 0033: the credit book, by currency and amount only.
            'credit.settings_changed' => ($after['enabled'] ?? false) === true
                ? ['credit.settings_on', ['name' => $this->subject($entry), 'limit' => self::amount($text('currency'), $after['limit_minor'] ?? null), 'days' => $text('terms_days')]]
                : ['credit.settings_off', ['name' => $this->subject($entry)]],
            'credit.payment_recorded', 'credit.adjusted', 'credit.opening_balance' => [
                $entry->action,
                ['name' => $this->subject($entry), 'amount' => self::amount($text('currency'), $after['amount_minor'] ?? null)],
            ],
            'credit.opening_imported' => [$entry->action, ['count' => $text('rows')]],
            // SHF-01 to SHF-10, ADR 0034: amounts by currency only, no names.
            'shift.opened' => [$entry->action, ['float' => self::amounts($after['float'] ?? null)]],
            'shift.closed', 'shift.variance_approved' => [$entry->action, ['variance' => self::amounts($after['variance'] ?? null), 'approver' => $text('approver')]],
            'shift.closed_by_office', 'drawer.no_sale' => [$entry->action, []],
            'cash.paid_in', 'cash.paid_out' => [$text('category') === '' ? $entry->action : 'cash.paid_out_expense', [
                'category' => Str::lower(ExpenseCategory::tryFrom($text('category'))?->label() ?? $text('category')),
                'amount' => self::amount($text('currency'), $after['amount_minor'] ?? null),
                'reason' => Str::lower(self::text(__('backoffice.shifts.reasons.'.$text('reason')))),
            ]],
            // EXP-01, ADR 0035: an expense recorded or reversed in the office.
            'expense.recorded', 'expense.reversed' => [$entry->action, [
                'amount' => self::amount($text('currency'), $after['amount_minor'] ?? null),
                'category' => Str::lower(ExpenseCategory::tryFrom($text('category'))?->label() ?? $text('category')),
            ]],
            // PAY-11, ADR 0036: a decision on an electronic payment.
            'payment_check.accepted', 'payment_check.not_received', 'payment_check.undone' => [$entry->action.($text('receipt') === '' ? '_account' : ''), [
                'method' => $method($text('method')),
                'amount' => self::amount($text('currency'), $after['amount_minor'] ?? null),
                'receipt' => $text('receipt'),
            ]],
            'cash.dropped' => [$entry->action, ['amount' => self::amount($text('currency'), $after['amount_minor'] ?? null)]],
            'customer_group.created', 'customer_group.archived', 'customer_group.restored' => [$entry->action, ['name' => $name()]],
            'customer_group.updated' => [$text('name', $before) === $text('name') ? $entry->action : 'customer_group.renamed', ['from' => $text('name', $before), 'name' => $text('name')]],
            'business.pricing_mode_changed' => [$entry->action, []],
            'business.negative_stock' => [$entry->action, [
                'choice' => Str::lower(trans()->has('backoffice.details.negative_stock_choices.'.$text('to'))
                    ? self::text(__('backoffice.details.negative_stock_choices.'.$text('to')))
                    : $text('to')),
            ]],
            'business.barcode_sharing' => [($after['shares_barcodes'] ?? false) === true ? 'business.barcode_sharing_on' : 'business.barcode_sharing_off', []],
            default => [null, []],
        };

        if ($key === null) {
            return Str::ucfirst(str_replace(['.', '_'], ' ', $entry->action));
        }

        $params = array_map(fn (string $value): string => $value === '' ? __('backoffice.activity.unknown_item') : $value, $params);
        $line = __('backoffice.activity.actions.'.str_replace('.', '_', $key), $params);

        return is_string($line) ? $line : $entry->action;
    }

    private function subject(AuditLogEntry $entry): string
    {
        return $entry->subject_type === null || $entry->subject_id === null
            ? ''
            : ($this->labels[$entry->subject_type.':'.$entry->subject_id] ?? '');
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }

    /** ADR 0030: "7, Table 4", or "7" for a ticket with no name. */
    private static function ticketName(string $number, string $name): string
    {
        return $name === '' ? $number : $number.', '.$name;
    }

    private static function first(string ...$values): string
    {
        foreach ($values as $value) {
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * A logged amount as the business reads it, e.g. "USD -1.25".
     */
    /**
     * "USD 20.00, ZAR 50.00" from amounts in minor units by currency code.
     */
    private static function amounts(mixed $byCode): string
    {
        if (! is_array($byCode)) {
            return '';
        }

        ksort($byCode);
        $parts = [];

        foreach ($byCode as $currency => $minor) {
            $parts[] = self::amount((string) $currency, $minor);
        }

        return implode(', ', array_filter($parts, fn (string $part): bool => $part !== ''));
    }

    private static function amount(string $currency, mixed $minor): string
    {
        if (! is_int($minor) || $currency === '') {
            return '';
        }

        return $currency.' '.(string) Money::ofMinor($minor, $currency)->getAmount();
    }
}
