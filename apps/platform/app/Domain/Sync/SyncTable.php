<?php

namespace App\Domain\Sync;

use App\Domain\Credit\Models\AccountPayment;
use App\Domain\Customers\ConsentPurpose;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerConsent;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Messaging\MessageChannel;
use App\Domain\Messaging\MessageKind;
use App\Domain\Messaging\Models\BusinessMessage;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Sales\Models\Refund;
use App\Domain\Sales\Models\RefundLine;
use App\Domain\Sales\Models\RefundPayout;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleChangePart;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\Models\SaleVoid;
use App\Domain\Sales\SaleLineKind;
use App\Domain\Shifts\CashEventKind;
use App\Domain\Shifts\CashEventReason;
use App\Domain\Shifts\Models\CashEvent;
use App\Domain\Shifts\Models\Shift;
use App\Domain\Shifts\Models\ShiftCount;
use App\Domain\Shifts\Models\ShiftCountLine;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\Models\StockAdjustment;
use App\Domain\Stock\Models\StockAdjustmentLine;
use App\Domain\Stock\Models\StockCountEntry;
use App\Domain\Tickets\Models\OpenTicket;
use App\Domain\Tickets\Models\OpenTicketVersion;
use App\Domain\Tickets\TicketVersionKind;
use Brick\Money\Currency;
use Brick\Money\Exception\UnknownCurrencyException;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * The tables a device may upload to (spec 9.3, ADR 0012), with the fields
 * it may set. Anything else in the payload, such as business_id, is
 * ignored: the business, store and device come from the device token.
 *
 * Money is integer minor units and decimals are strings: a JSON float is
 * refused (ADR 0002).
 */
enum SyncTable: string
{
    case Sales = 'sales';
    case SaleLines = 'sale_lines';
    case SaleTenders = 'sale_tenders';
    case SaleChangeParts = 'sale_change_parts';
    case Refunds = 'refunds';
    case RefundLines = 'refund_lines';
    case RefundPayouts = 'refund_payouts';
    case SaleVoids = 'sale_voids';
    case StockAdjustments = 'stock_adjustments';
    case StockAdjustmentLines = 'stock_adjustment_lines';
    case StockCountEntries = 'stock_count_entries';
    case OpenTickets = 'open_tickets';
    case OpenTicketVersions = 'open_ticket_versions';
    case Customers = 'customers';
    case CustomerConsents = 'customer_consents';
    case BusinessMessages = 'business_messages';
    case Shifts = 'shifts';
    case ShiftCounts = 'shift_counts';
    case ShiftCountLines = 'shift_count_lines';
    case CashEvents = 'cash_events';
    case AccountPayments = 'account_payments';

    /**
     * Append-only tables accept PUT only (ADR 0006). Every table synced so
     * far is append-only; mutable tables arrive with the catalogue. An open
     * ticket is written once by its till; only the server changes it after
     * (ADR 0030). A till only adds a customer and records consent; it
     * never changes or removes one (ADR 0031).
     */
    public function isAppendOnly(): bool
    {
        return true;
    }

    /**
     * Applied in this order within one upload, so a sale or refund exists
     * before its lines whatever order the device sent them in.
     */
    public function priority(): int
    {
        return match ($this) {
            // A customer is stored before the sale that names them (ADR 0031);
            // a shift before its counts and cash events (ADR 0034).
            self::Customers, self::Shifts => -1,
            self::Sales, self::Refunds, self::SaleVoids, self::StockAdjustments, self::StockCountEntries, self::OpenTickets,
            self::ShiftCounts, self::CashEvents, self::AccountPayments => 0,
            default => 1,
        };
    }

    /**
     * A record a device makes at the till (a sale, refund or void): the
     * server adds the shop, the device and the device time.
     */
    public function isTillRecord(): bool
    {
        return in_array($this, [self::Sales, self::Refunds, self::SaleVoids], true);
    }

    /**
     * @return class-string<Model>
     */
    public function model(): string
    {
        return match ($this) {
            self::Sales => Sale::class,
            self::SaleLines => SaleLine::class,
            self::SaleTenders => SaleTender::class,
            self::SaleChangeParts => SaleChangePart::class,
            self::Refunds => Refund::class,
            self::RefundLines => RefundLine::class,
            self::RefundPayouts => RefundPayout::class,
            self::SaleVoids => SaleVoid::class,
            self::StockAdjustments => StockAdjustment::class,
            self::StockAdjustmentLines => StockAdjustmentLine::class,
            self::StockCountEntries => StockCountEntry::class,
            self::OpenTickets => OpenTicket::class,
            self::OpenTicketVersions => OpenTicketVersion::class,
            self::Customers => Customer::class,
            self::CustomerConsents => CustomerConsent::class,
            self::BusinessMessages => BusinessMessage::class,
            self::Shifts => Shift::class,
            self::ShiftCounts => ShiftCount::class,
            self::ShiftCountLines => ShiftCountLine::class,
            self::CashEvents => CashEvent::class,
            self::AccountPayments => AccountPayment::class,
        };
    }

    /**
     * A sale's line, tender or change part: refused if its sale is not here.
     * A refund or void only points at its sale and is never refused for it
     * (ADR 0026).
     */
    public function belongsToSale(): bool
    {
        return in_array($this, [self::SaleLines, self::SaleTenders, self::SaleChangeParts], true);
    }

    /**
     * A till's stock adjustment or one of its lines (ADR 0027 part 8): not
     * inserted as sent, but written through AdjustStock and the stock
     * ledger, adjustment and lines together.
     */
    public function isStockAdjustment(): bool
    {
        return $this === self::StockAdjustments || $this === self::StockAdjustmentLines;
    }

    /**
     * What a till counted of one item (ADR 0029 part 4b): not inserted as
     * sent, but written through RunStockCount::fromTill, which flags what
     * cannot count instead of refusing it.
     */
    public function isStockCountEntry(): bool
    {
        return $this === self::StockCountEntries;
    }

    /**
     * An open ticket or one of its versions (ADR 0030): written through
     * RecordTicket, which flags instead of refusing.
     */
    public function isTicket(): bool
    {
        return $this === self::OpenTickets || $this === self::OpenTicketVersions;
    }

    /**
     * A customer or a consent a till recorded (ADR 0031): written through
     * RecordTillCustomer, which merges a phone already taken instead of
     * refusing it.
     */
    public function isCustomer(): bool
    {
        return $this === self::Customers || $this === self::CustomerConsents;
    }

    /**
     * A message a till handed to WhatsApp (NOT-05, ADR 0032 part 9): the
     * server adds the shop, the device and the time. Kept even when its
     * customer has not arrived.
     */
    public function isMessageLog(): bool
    {
        return $this === self::BusinessMessages;
    }

    /**
     * A till's shift, count or cash event (ADR 0034): the server adds the
     * shop, the device and the device time, then RecordShiftActivity checks
     * it, flagging instead of refusing.
     */
    public function isShiftRecord(): bool
    {
        return in_array($this, [self::Shifts, self::ShiftCounts, self::CashEvents], true);
    }

    /**
     * A note or coin of a count: refused if its count is not here.
     */
    public function belongsToShiftCount(): bool
    {
        return $this === self::ShiftCountLines;
    }

    public function belongsToRefund(): bool
    {
        return in_array($this, [self::RefundLines, self::RefundPayouts], true);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $minor = ['required', self::integer(...)];
        $currency = ['required', 'string', self::currency(...)];
        $position = ['required', self::integer(...), 'min:1', 'max:32767'];
        $rate = ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,6})?$/D'];
        $quantity = ['required', 'string', 'regex:/^\d{1,11}(\.\d{1,3})?$/D'];
        $packFactor = ['sometimes', 'nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/D'];
        $membership = ['sometimes', 'nullable', 'uuid'];
        $reason = ['sometimes', 'nullable', 'string', 'max:255'];

        return match ($this) {
            self::Sales => [
                'receipt_number' => ['required', 'string', 'max:40'],
                'cashier_membership_id' => ['present', 'nullable', 'uuid'],
                'currency' => $currency,
                'base_currency' => $currency,
                'rate' => $rate,
                'prices_include_tax' => ['present', self::boolean(...)],
                'subtotal_minor' => $minor,
                'discount_minor' => $minor,
                'cart_discount_minor' => $minor,
                'tax_minor' => $minor,
                'total_minor' => $minor,
                'rounding_minor' => $minor,
                'price_level_id' => ['sometimes', 'nullable', 'uuid'],
                'price_level_approved_by_membership_id' => ['sometimes', 'nullable', 'uuid'],
                'cart_discount_approved_by_membership_id' => ['sometimes', 'nullable', 'uuid'],
                // POS-07, ADR 0031: the customer attached at the till.
                'customer_id' => ['sometimes', 'nullable', 'uuid'],
                // CRD-02, ADR 0033: who let a sale on account go over the limit.
                'credit_approved_by_membership_id' => ['sometimes', 'nullable', 'uuid'],
                // ADR 0034: the till shift it was sold in.
                'shift_id' => ['sometimes', 'nullable', 'uuid'],
            ],
            self::SaleLines => [
                'sale_id' => ['required', 'uuid'],
                'position' => $position,
                'item_id' => ['nullable', 'uuid'],
                'name' => ['required', 'string', 'max:255'],
                'unit_price_minor' => $minor,
                'quantity' => $quantity,
                'tax_category' => ['required', 'string', 'max:32'],
                'tax_rate' => ['required', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/D'],
                'discount_minor' => $minor,
                'cart_discount_minor' => $minor,
                'amount_minor' => $minor,
                'tax_minor' => $minor,
                'total_minor' => $minor,
                'price_includes_tax' => ['sometimes', 'nullable', self::boolean(...)],
                'kind' => ['sometimes', 'nullable', Rule::enum(SaleLineKind::class)],
                'note' => ['sometimes', 'nullable', 'string', 'max:255'],
                'list_price_minor' => ['sometimes', 'nullable', self::integer(...)],
                'approved_by_membership_id' => $membership,
                'pack_id' => ['sometimes', 'nullable', 'uuid'],
                'pack_factor' => $packFactor,
            ],
            self::SaleTenders => [
                'sale_id' => ['required', 'uuid'],
                'position' => $position,
                'kind' => ['required', Rule::enum(TenderKind::class)],
                'method' => ['required', 'string', 'max:32'],
                'currency' => $currency,
                'amount_minor' => $minor,
                'rate' => $rate,
                'in_sale_currency_minor' => $minor,
                'fee_minor' => ['nullable', self::integer(...)],
                'payment_method_id' => ['sometimes', 'nullable', 'uuid'],
                'reference' => ['sometimes', 'nullable', 'string', 'max:64'],
                // RET-04, ADR 0026 part 9: an exchange tender's refund.
                'refund_id' => ['sometimes', 'nullable', 'uuid'],
            ],
            self::SaleChangeParts => [
                'sale_id' => ['required', 'uuid'],
                'position' => $position,
                'kind' => ['required', Rule::in([PayoutKind::Cash->value, PayoutKind::Wallet->value])],
                'currency' => $currency,
                'amount_minor' => $minor,
                'rate' => $rate,
                'in_sale_currency_minor' => $minor,
            ],
            self::Refunds => [
                'sale_id' => ['required', 'uuid'],
                'receipt_number' => ['required', 'string', 'max:40'],
                'cashier_membership_id' => ['present', 'nullable', 'uuid'],
                'approved_by_membership_id' => $membership,
                'currency' => $currency,
                'base_currency' => $currency,
                'rate' => $rate,
                'total_minor' => $minor,
                'tax_minor' => $minor,
                'rounding_minor' => $minor,
                'reason' => $reason,
                // WAL-03, ADR 0032: whose wallet, when the sale had no customer.
                'customer_id' => ['sometimes', 'nullable', 'uuid'],
                // ADR 0034: the till shift it was paid back in.
                'shift_id' => ['sometimes', 'nullable', 'uuid'],
            ],
            self::RefundLines => [
                'refund_id' => ['required', 'uuid'],
                'position' => $position,
                'sale_line_id' => ['required', 'uuid'],
                'item_id' => ['present', 'nullable', 'uuid'],
                'pack_id' => ['sometimes', 'nullable', 'uuid'],
                'pack_factor' => $packFactor,
                'name' => ['required', 'string', 'max:255'],
                'quantity' => $quantity,
                'total_minor' => $minor,
                'tax_minor' => $minor,
                'restock' => ['present', self::boolean(...)],
            ],
            self::RefundPayouts => [
                'refund_id' => ['required', 'uuid'],
                'position' => $position,
                'kind' => ['required', Rule::enum(PayoutKind::class)],
                'method' => ['present', 'nullable', 'string', 'max:32'],
                'payment_method_id' => ['sometimes', 'nullable', 'uuid'],
                'reference' => ['sometimes', 'nullable', 'string', 'max:64'],
                'currency' => $currency,
                'amount_minor' => $minor,
                'rate' => $rate,
                'in_sale_currency_minor' => $minor,
                // RET-04, ADR 0026 part 9: an exchange payout's new sale.
                'exchange_sale_id' => ['sometimes', 'nullable', 'uuid'],
            ],
            self::SaleVoids => [
                'sale_id' => ['required', 'uuid'],
                'cashier_membership_id' => ['present', 'nullable', 'uuid'],
                'approved_by_membership_id' => ['present', 'nullable', 'uuid'],
                'reason' => $reason,
                // ADR 0034: the void window is the sale's shift.
                'shift_id' => ['sometimes', 'nullable', 'uuid'],
            ],
            // Add or remove only: a till never sends a count (ADR 0027).
            self::StockAdjustments => [
                'reason' => ['required', Rule::enum(AdjustmentReason::class)],
                'note' => ['sometimes', 'nullable', 'string', 'max:500'],
                'membership_id' => ['present', 'nullable', 'uuid'],
                'approved_by_membership_id' => $membership,
            ],
            self::StockAdjustmentLines => [
                'adjustment_id' => ['required', 'uuid'],
                'position' => $position,
                'variant_id' => ['required', 'uuid'],
                'quantity' => ['required', 'string', 'regex:/^-?\d{1,11}(\.\d{1,3})?$/D'],
            ],
            // A scan or a typed amount, signed: below zero takes back an
            // earlier one (CNT-02). The time is the item's device_ts.
            self::StockCountEntries => [
                'count_id' => ['required', 'uuid'],
                'variant_id' => ['required', 'uuid'],
                'round' => ['required', self::integer(...), 'min:1', 'max:32767'],
                'quantity' => ['required', 'string', 'regex:/^-?\d{1,11}(\.\d{1,3})?$/D'],
                'membership_id' => ['present', 'nullable', 'uuid'],
            ],
            // ADR 0030: written once by the till that saved the ticket.
            self::OpenTickets => [
                'number' => ['required', self::integer(...), 'min:1', 'max:2147483647'],
                'created_by_membership_id' => ['present', 'nullable', 'uuid'],
            ],
            // A save, and a split's new ticket, carry the cart as the till
            // keeps it: money in whole minor units, quantities as decimal
            // strings (ADR 0002). A merge and a split name the other ticket
            // and the version they were made from (TKT-02, ADR 0030 part 6b).
            self::OpenTicketVersions => [
                'ticket_id' => ['required', 'uuid'],
                'kind' => ['required', Rule::enum(TicketVersionKind::class)],
                'based_on_id' => ['sometimes', 'nullable', 'required_if:kind,merged,split', 'uuid'],
                'related_ticket_id' => ['sometimes', 'nullable', 'required_if:kind,merged,split', 'uuid'],
                'name' => ['sometimes', 'nullable', 'string', 'max:60'],
                'currency' => ['nullable', 'required_if:kind,save,split', 'string', self::currency(...)],
                'cart' => ['nullable', 'required_if:kind,save,split', 'array'],
                'cart.lines' => ['required_with:cart', 'list', 'max:200'],
                'cart.lines.*' => ['array'],
                'cart.lines.*.name' => ['required', 'string', 'max:255'],
                'cart.lines.*.kind' => ['required', Rule::in(['item', 'custom'])],
                'cart.lines.*.variantId' => ['present', 'nullable', 'uuid'],
                'cart.lines.*.packId' => ['sometimes', 'nullable', 'uuid'],
                'cart.lines.*.quantity' => $quantity,
                'cart.lines.*.unitPrice' => ['required', 'array'],
                'cart.lines.*.unitPrice.currency' => $currency,
                'cart.lines.*.unitPrice.minor' => $minor,
                'cart.lines.*.listPrice.minor' => ['sometimes', self::integer(...)],
                'cart.lines.*.discount.fixed.minor' => ['sometimes', self::integer(...)],
                'cart.lines.*.discount.percent' => ['sometimes', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/D'],
                'cart.lines.*.taxCategory.code' => ['required', 'string', 'max:32'],
                'cart.lines.*.taxCategory.rate' => ['required', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/D'],
                'cart.cartDiscount' => ['sometimes', 'nullable', 'array'],
                'cart.cartDiscount.discount.fixed.minor' => ['sometimes', self::integer(...)],
                'cart.cartDiscount.discount.percent' => ['sometimes', 'string', 'regex:/^\d{1,3}(\.\d{1,4})?$/D'],
                'cart.level' => ['required_with:cart', 'string', 'max:64'],
                // ADR 0031: the customer the ticket is for, kept with it (CUS-03).
                'cart.customerId' => ['sometimes', 'nullable', 'uuid'],
                'total_minor' => ['nullable', 'required_if:kind,save,split', self::integer(...)],
                'sale_id' => ['nullable', 'required_if:kind,paid', 'uuid'],
                'reason' => $reason,
                'membership_id' => ['present', 'nullable', 'uuid'],
                'approved_by_membership_id' => $membership,
            ],
            // POS-07, CUS-01: quick-add at the till. The phone must be a
            // mobile number; TIN and VAT number are digits (ONB-02).
            self::Customers => [
                'name' => ['required', 'string', 'max:120'],
                'phone' => ['required', 'string', 'max:24', self::mobile(...)],
                'tin' => ['sometimes', 'nullable', 'string', 'digits:'.config()->integer('pos.tax_ids.tin_digits')],
                'vat_number' => ['sometimes', 'nullable', 'string', 'digits:'.config()->integer('pos.tax_ids.vat_number_digits')],
                'created_by_membership_id' => ['present', 'nullable', 'uuid'],
            ],
            // CUS-02: one purpose, given or withdrawn, with the wording read.
            self::CustomerConsents => [
                'customer_id' => ['required', 'uuid'],
                'purpose' => ['required', Rule::enum(ConsentPurpose::class)],
                'granted' => ['required', self::boolean(...)],
                'wording' => ['sometimes', 'nullable', 'string', 'max:16'],
                'membership_id' => ['present', 'nullable', 'uuid'],
            ],
            self::BusinessMessages => [
                'customer_id' => ['required', 'uuid'],
                'kind' => ['required', Rule::enum(MessageKind::class)],
                // A till only hands messages to WhatsApp itself.
                'channel' => ['required', Rule::in([MessageChannel::WaLink->value])],
                'sale_id' => ['sometimes', 'nullable', 'uuid'],
                'membership_id' => $membership,
            ],
            // SHF-01, ADR 0034: written once when the till opens the shift.
            self::Shifts => [
                'opened_by_membership_id' => ['present', 'nullable', 'uuid'],
            ],
            // SHF-01, SHF-04, SHF-05, SHF-07: a float, mid or closing count.
            // The till's expected cash (when it showed it) is minor units by
            // currency, for comparison only.
            self::ShiftCounts => [
                'shift_id' => ['required', 'uuid'],
                'kind' => ['required', Rule::in(['open', 'mid', 'close'])],
                'membership_id' => ['present', 'nullable', 'uuid'],
                'approved_by_membership_id' => $membership,
                'reason' => $reason,
                'expected' => ['sometimes', 'nullable', 'array:'.implode(',', self::CURRENCY_KEYS)],
                'expected.*' => [self::integer(...)],
            ],
            self::ShiftCountLines => [
                'count_id' => ['required', 'uuid'],
                'position' => $position,
                'currency' => $currency,
                'denomination_minor' => ['required', 'integer', self::integer(...), 'min:1'],
                'quantity' => ['required', 'integer', self::integer(...), 'min:0', 'max:1000000'],
                'loose' => ['required', self::boolean(...)],
            ],
            // SHF-02, SHF-04, SHF-10: no_sale moves no cash and has no
            // amount; "other" needs a note.
            self::CashEvents => [
                'shift_id' => ['present', 'nullable', 'uuid'],
                'kind' => ['required', Rule::enum(CashEventKind::class)],
                'currency' => ['nullable', 'required_unless:kind,no_sale', 'prohibited_if:kind,no_sale', 'string', self::currency(...)],
                'amount_minor' => ['nullable', 'required_unless:kind,no_sale', 'prohibited_if:kind,no_sale', 'integer', self::integer(...), 'min:1'],
                'reason' => ['nullable', 'required_if:kind,pay_in,pay_out', 'prohibited_if:kind,no_sale', Rule::enum(CashEventReason::class)],
                'note' => ['nullable', 'required_if:reason,other', 'string', 'max:255'],
                // SHF-03, ADR 0035: an expense's category and rate. Missing or
                // unknown ones are flagged, not refused.
                'expense_category' => ['sometimes', 'nullable', 'string', 'max:24'],
                'rate' => ['sometimes', ...array_replace($rate, [0 => 'nullable'])],
                'membership_id' => ['present', 'nullable', 'uuid'],
                'approved_by_membership_id' => $membership,
            ],
            // CRD-03, ADR 0034 slice 4c: a payment against an account taken on
            // a till. The till stores its rates and the converted amount;
            // the server never works them out again (ADR 0002).
            self::AccountPayments => [
                'customer_id' => ['required', 'uuid'],
                'payment_method_id' => ['sometimes', 'nullable', 'uuid'],
                'method' => ['required', 'string', 'max:32'],
                'currency' => $currency,
                'amount_minor' => ['required', 'integer', self::integer(...), 'min:1'],
                'rate' => $rate,
                'account_currency' => $currency,
                'account_minor' => ['required', 'integer', self::integer(...), 'min:1'],
                'account_rate' => $rate,
                'reference' => ['sometimes', 'nullable', 'string', 'max:64'],
                'membership_id' => ['present', 'nullable', 'uuid'],
                'shift_id' => ['sometimes', 'nullable', 'uuid'],
            ],
        };
    }

    /** Currencies a till may send expected cash in (ADR 0034). */
    private const array CURRENCY_KEYS = ['USD', 'ZWG', 'ZAR', 'BWP', 'MZN', 'ZMW', 'EUR', 'GBP', 'CNY'];

    /**
     * @param  Closure(string): mixed  $fail
     */
    private static function mobile(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! PhoneNumber::isValid($value)) {
            $fail("The {$attribute} must be a mobile number.");
        }
    }

    /**
     * A JSON integer, never a float or a numeric string.
     *
     * @param  Closure(string): mixed  $fail
     */
    private static function integer(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($value)) {
            $fail("The {$attribute} must be an integer number of minor units.");
        }
    }

    /**
     * @param  Closure(string): mixed  $fail
     */
    private static function currency(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match('/^[A-Z]{3}$/D', $value) === 1) {
            try {
                Currency::of($value);

                return;
            } catch (UnknownCurrencyException) {
                // Falls through to the failure below.
            }
        }

        $fail("The {$attribute} must be an ISO 4217 currency code.");
    }

    /**
     * A JSON true or false, never 1, 0 or a string.
     *
     * @param  Closure(string): mixed  $fail
     */
    private static function boolean(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_bool($value)) {
            $fail("The {$attribute} must be true or false.");
        }
    }
}
