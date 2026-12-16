<?php

namespace App\Domain\Demo;

use App\Domain\Currency\CurrentRates;
use App\Domain\Money\Cart\CartCalculator;
use App\Domain\Money\Cart\CartLine;
use App\Domain\Money\Cart\Discount;
use App\Domain\Money\Cart\TaxCategory;
use App\Domain\Money\ExchangeRates;
use App\Domain\Money\ReceiptNumber;
use App\Domain\Money\Refund\Refund;
use App\Domain\Money\Refund\RefundableLine;
use App\Domain\Money\Settlement\CashDenominations;
use App\Domain\Money\Settlement\Payout;
use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\PayoutPart;
use App\Domain\Money\Settlement\Settlement;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Payments\PaymentRules;
use App\Domain\Shifts\CashDefaults;
use App\Domain\Shifts\CashEventReason;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * Writes a demo day as the till would upload it: the shift, its sales,
 * refunds, voids and cash, each worked out by the money kernel, so the
 * server's own checks find nothing to flag but what the file leaves wrong on
 * purpose. Uploaded through ProcessUpload, never inserted.
 *
 * @phpstan-type Item array{op: 'PUT', table: string, id: string, data: array<string, mixed>, idempotency_key: string, device_ts: string}
 * @phpstan-type KeptLine array{id: string, item_id: string, line: RefundableLine}
 * @phpstan-type KeptSale array{id: string, currency: string, customer: string|null, rates: ExchangeRates, lines: array<string, KeptLine>}
 */
final class DemoTill
{
    /** Every key the command uploads starts with this: how it knows its own sales. */
    public const string KEY_PREFIX = 'demo-fill:';

    private int $receipts = 0;

    private string $shiftId = '';

    /** @var list<Item> */
    private array $items = [];

    /** @var array<string, KeptSale> Sales a later refund or void names, by the file's key */
    private array $kept = [];

    public function __construct(
        private readonly DemoShop $shop,
        private readonly CurrentRates $rates,
        private readonly PaymentRules $payments,
    ) {}

    /**
     * @return list<Item>
     */
    public function day(DemoRow $day, ?DemoRow $damage): array
    {
        $number = $day->int('day');
        $opened = $this->shop->at($number, $day->text('open'));
        $closed = $this->shop->at($number, $day->text('close'));
        $this->items = [];
        $this->shiftId = $this->put('shifts', ['opened_by_membership_id' => $this->shop->cashier->id], $opened);
        $this->count('open', array_map(fn (DemoRow $n): array => [$n->text(0), $n->int(1), $n->int(2)], $day->rows('float')), $opened);

        $events = [
            ...self::events($day->rows('sales'), $this->sale(...)),
            ...self::events($day->rows('refunds'), $this->refund(...)),
            ...self::events($day->rows('voids'), $this->void(...)),
            ...self::events($day->rows('cash'), $this->cash(...)),
            ...self::events($day->rows('payments'), $this->payment(...)),
            ...self::events($damage === null ? [] : [$damage], $this->damage(...)),
        ];
        usort($events, fn (array $a, array $b): int => $a[0]->text('time') <=> $b[0]->text('time'));

        foreach ($events as [$row, $write]) {
            $write($row, $this->shop->at($number, $row->text('time')));
        }

        $reason = $day->textOrNull('variance_reason');
        $this->count('close', $this->notes($day->amounts('counted')), $closed, [
            'reason' => $reason,
            'approved_by_membership_id' => $reason === null ? null : $this->shop->owner->id,
        ]);

        return $this->items;
    }

    /**
     * @param  list<DemoRow>  $rows
     * @param  Closure(DemoRow, CarbonImmutable): void  $write
     * @return list<array{0: DemoRow, 1: Closure(DemoRow, CarbonImmutable): void}>
     */
    private static function events(array $rows, Closure $write): array
    {
        return array_map(fn (DemoRow $row): array => [$row, $write], $rows);
    }

    private function sale(DemoRow $sale, CarbonImmutable $at): void
    {
        $saleId = (string) Str::uuid7();
        $currency = $sale->text('currency');
        $level = $sale->textOrNull('level') ?? 'retail';
        $rates = $this->rates->for($this->shop->till->store_id, $at);
        $customer = $sale->textOrNull('customer');
        $cartLines = [];
        $lines = [];

        foreach ($sale->rows('lines') as $line) {
            $sku = $line->text('sku');
            $pack = $this->shop->pack($sku, $line->textOrNull('pack'));
            $item = $this->shop->items[$sku];
            $price = Money::ofMinor($pack === null ? $item->int($level.'_'.mb_strtolower($currency)) : $item->row('pack')->int($level), $currency);
            $discount = $line->intOrNull('discount');
            $id = (string) Str::uuid7();

            $cartLines[] = CartLine::of(
                id: $id,
                unitPrice: $price,
                quantity: $line->text('qty'),
                // Not registered for VAT, so none in its prices (ADR 0017).
                taxCategory: TaxCategory::of('standard', '0'),
                discount: $discount === null ? null : Discount::fixed(Money::ofMinor($discount, $currency)),
            );
            $lines[] = ['id' => $id, 'sku' => $sku, 'quantity' => $line->text('qty'), 'item_id' => $this->shop->variant($sku)->id, 'data' => [
                'name' => $this->shop->names[$sku].($pack === null ? '' : " ({$pack->name})"),
                'unit_price_minor' => self::minor($price),
                'list_price_minor' => self::minor($price),
                'pack_id' => $pack?->id,
                'pack_factor' => $pack?->factor,
                'approved_by_membership_id' => $discount !== null && $sale->flag('discount_approved') ? $this->shop->owner->id : null,
            ]];
        }

        $cartDiscount = $sale->intOrNull('cart_discount');
        $cart = CartCalculator::calculate(
            $currency,
            $cartLines,
            pricesIncludeTax: $this->shop->business->prices_include_tax,
            cartDiscount: $cartDiscount === null ? null : Discount::fixed(Money::ofMinor($cartDiscount, $currency)),
        );
        $settlement = new Settlement($cart->total, $rates, $this->smallestCash(), $this->shop->business->change_rounding);
        $paidBy = [];

        foreach ($sale->rows('tenders') as $tender) {
            $method = $this->shop->method($tender->text(0));
            $kind = $method->key?->kind() ?? TenderKind::Electronic;
            $fee = $kind === TenderKind::Electronic ? ($this->payments->feesInForce($method, $at)[$tender->text(1)] ?? null) : null;
            $settlement->pay($kind, $tender->text(0), Money::ofMinor($tender->int(2), $tender->text(1)), fee: $fee?->providerRule());
            $paidBy[] = ['payment_method_id' => $method->id, 'reference' => $tender->textOrNull(3)];
        }

        foreach ($sale->rows('change') as $part) {
            $settlement->giveChange(PayoutKind::from($part->text(0)), Money::ofMinor($part->int(2), $part->text(1)));
        }

        $done = $settlement->complete();

        $this->put('sales', [
            'receipt_number' => $this->receiptNumber(),
            'cashier_membership_id' => ($sale->text('by') === 'owner' ? $this->shop->owner : $this->shop->cashier)->id,
            'currency' => $currency,
            'base_currency' => $this->shop->business->base_currency,
            'rate' => self::decimal($rates->rateFor($currency)),
            'prices_include_tax' => $this->shop->business->prices_include_tax,
            'subtotal_minor' => self::minor($cart->subtotal),
            'discount_minor' => self::minor($cart->discountTotal),
            'cart_discount_minor' => $cartDiscount ?? 0,
            'tax_minor' => self::minor($cart->taxTotal),
            'total_minor' => self::minor($done->total),
            'rounding_minor' => self::minor($done->rounding),
            'price_level_id' => $this->shop->level($level)->id,
            'customer_id' => $customer === null ? null : $this->shop->customer($customer)->id,
            'shift_id' => $this->shiftId,
        ], $at, $saleId);

        $kept = [];

        foreach ($lines as $i => $line) {
            $totals = $cart->lines[$i];
            $this->put('sale_lines', $line['data'] + [
                'sale_id' => $saleId,
                'position' => $i + 1,
                'item_id' => $line['item_id'],
                'quantity' => $line['quantity'],
                'tax_category' => 'standard',
                'tax_rate' => '0',
                'discount_minor' => self::minor($totals->lineDiscount),
                'cart_discount_minor' => self::minor($totals->cartDiscount),
                'amount_minor' => self::minor($totals->amount),
                'tax_minor' => self::minor($totals->tax),
                'total_minor' => self::minor($totals->total),
            ], $at, $line['id']);
            $kept[$line['sku']] = [
                'id' => $line['id'],
                'item_id' => $line['item_id'],
                'line' => RefundableLine::of($line['id'], false, $line['quantity'], $totals->total, $totals->tax),
            ];
        }

        foreach ($done->tenders as $i => $tender) {
            $this->put('sale_tenders', $paidBy[$i] + [
                'sale_id' => $saleId,
                'position' => $i + 1,
                'kind' => $tender->kind->value,
                'method' => $tender->method,
                'currency' => $tender->amount->getCurrency()->getCurrencyCode(),
                'amount_minor' => self::minor($tender->amount),
                'rate' => self::decimal($tender->rate),
                'in_sale_currency_minor' => self::minor($tender->inSaleCurrency),
                'fee_minor' => $tender->fee === null ? null : self::minor($tender->fee),
            ], $at);
        }

        foreach ($done->change as $i => $part) {
            $this->put('sale_change_parts', ['sale_id' => $saleId, 'position' => $i + 1] + self::payoutPart($part), $at);
        }

        $key = $sale->textOrNull('key');

        if ($key !== null) {
            $this->kept[$key] = ['id' => $saleId, 'currency' => $currency, 'customer' => $customer, 'rates' => $rates, 'lines' => $kept];
        }
    }

    private function refund(DemoRow $refund, CarbonImmutable $at): void
    {
        $sale = $this->keptSale($refund->text('sale'));
        $refundId = (string) Str::uuid7();
        $quantities = [];
        $back = [];

        foreach ($refund->rows('lines') as $line) {
            $sold = $sale['lines'][$line->text(0)];
            $quantities[$sold['id']] = $line->text(1);
            $back[$sold['id']] = ['item_id' => $sold['item_id'], 'name' => $this->shop->names[$line->text(0)], 'restock' => $line->flag(2)];
        }

        $totals = Refund::lines($sale['currency'], array_values(array_map(fn (array $line): RefundableLine => $line['line'], $sale['lines'])), [], $quantities);
        $payout = new Payout($totals->total, $sale['rates'], $this->smallestCash(), $this->shop->business->change_rounding);

        foreach ($refund->rows('payouts') as $part) {
            $payout->give(PayoutKind::from($part->text(0)), Money::ofMinor($part->int(2), $part->text(1)));
        }

        $done = $payout->complete();

        $this->put('refunds', [
            'sale_id' => $sale['id'],
            'receipt_number' => $this->receiptNumber(),
            'cashier_membership_id' => $this->shop->cashier->id,
            // A cashier may not refund alone (RET-06).
            'approved_by_membership_id' => $this->shop->owner->id,
            'currency' => $sale['currency'],
            'base_currency' => $this->shop->business->base_currency,
            'rate' => self::decimal($sale['rates']->rateFor($sale['currency'])),
            'total_minor' => self::minor($totals->total),
            'tax_minor' => self::minor($totals->tax),
            'rounding_minor' => self::minor($done->rounding),
            'reason' => $refund->text('reason'),
            'customer_id' => $sale['customer'] === null ? null : $this->shop->customer($sale['customer'])->id,
            'shift_id' => $this->shiftId,
        ], $at, $refundId);

        foreach ($totals->lines as $i => $line) {
            $this->put('refund_lines', $back[$line->id] + [
                'refund_id' => $refundId,
                'position' => $i + 1,
                'sale_line_id' => $line->id,
                'quantity' => self::decimal($line->quantity),
                'total_minor' => self::minor($line->total),
                'tax_minor' => self::minor($line->tax),
            ], $at);
        }

        foreach ($done->parts as $i => $part) {
            $this->put('refund_payouts', ['refund_id' => $refundId, 'position' => $i + 1, 'method' => $part->method] + self::payoutPart($part), $at);
        }
    }

    private function void(DemoRow $void, CarbonImmutable $at): void
    {
        $this->put('sale_voids', [
            'sale_id' => $this->keptSale($void->text('sale'))['id'],
            'cashier_membership_id' => $this->shop->cashier->id,
            'approved_by_membership_id' => $this->shop->owner->id,
            'reason' => $void->text('reason'),
            'shift_id' => $this->shiftId,
        ], $at);
    }

    private function cash(DemoRow $event, CarbonImmutable $at): void
    {
        $currency = $event->text('currency');
        $isExpense = $event->textOrNull('reason') === CashEventReason::Expense->value;

        $this->put('cash_events', [
            'shift_id' => $this->shiftId,
            'kind' => $event->text('kind'),
            'currency' => $currency,
            'amount_minor' => $event->int('amount'),
            'reason' => $event->textOrNull('reason'),
            'note' => $event->textOrNull('note'),
            'expense_category' => $isExpense ? $event->text('category') : null,
            'rate' => $isExpense ? self::decimal($this->rates->for($this->shop->till->store_id, $at)->rateFor($currency)) : null,
            'membership_id' => $this->shop->cashier->id,
            'approved_by_membership_id' => $event->flag('approved') ? $this->shop->owner->id : null,
        ], $at);
    }

    private function payment(DemoRow $payment, CarbonImmutable $at): void
    {
        $rates = $this->rates->for($this->shop->till->store_id, $at);
        $currency = $payment->text('currency');
        $amount = Money::ofMinor($payment->int('amount'), $currency);
        $account = $this->shop->business->base_currency;

        $this->put('account_payments', [
            'customer_id' => $this->shop->customer($payment->text('customer'))->id,
            'payment_method_id' => $this->shop->method('cash')->id,
            'method' => 'cash',
            'currency' => $currency,
            'amount_minor' => self::minor($amount),
            'rate' => self::decimal($rates->rateFor($currency)),
            'account_currency' => $account,
            'account_minor' => self::minor($rates->convert($amount, $account)),
            'account_rate' => self::decimal($rates->rateFor($account)),
            'membership_id' => $this->shop->cashier->id,
            'shift_id' => $this->shiftId,
        ], $at);
    }

    private function damage(DemoRow $damage, CarbonImmutable $at): void
    {
        $id = $this->put('stock_adjustments', [
            'reason' => $damage->text('reason'),
            'note' => $damage->text('note'),
            'membership_id' => $this->shop->owner->id,
        ], $at);

        foreach ($damage->rows('lines') as $i => $line) {
            $this->put('stock_adjustment_lines', [
                'adjustment_id' => $id,
                'position' => $i + 1,
                'variant_id' => $this->shop->variant($line->text(0))->id,
                'quantity' => '-'.$line->text(1),
            ], $at);
        }
    }

    /**
     * A blind count: the till sends no expected cash (SHF-05).
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $notes  Currency, note, how many.
     * @param  array<string, mixed>  $data
     */
    private function count(string $kind, array $notes, CarbonImmutable $at, array $data = []): void
    {
        $id = $this->put('shift_counts', $data + [
            'shift_id' => $this->shiftId,
            'kind' => $kind,
            'membership_id' => $this->shop->cashier->id,
        ], $at);

        foreach ($notes as $i => [$currency, $note, $quantity]) {
            $this->put('shift_count_lines', [
                'count_id' => $id,
                'position' => $i + 1,
                'currency' => $currency,
                'denomination_minor' => $note,
                'quantity' => $quantity,
                'loose' => false,
            ], $at);
        }
    }

    /**
     * The fewest notes that make up the cash counted.
     *
     * @param  array<string, int>  $counted  Minor units by currency.
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function notes(array $counted): array
    {
        $notes = [];

        foreach ($counted as $code => $left) {
            foreach (CashDefaults::denominations(BusinessCurrency::query()->where('currency', $code)->firstOrFail()) as $note) {
                if ($left >= $note) {
                    $notes[] = [$code, $note, intdiv($left, $note)];
                    $left %= $note;
                }
            }

            if ($left !== 0) {
                throw new UnexpectedValueException("The demo count in {$code} is not whole notes.");
            }
        }

        return $notes;
    }

    private function smallestCash(): CashDenominations
    {
        $smallest = [];

        foreach (BusinessCurrency::query()->whereNull('archived_at')->get() as $currency) {
            if ($currency->smallest_cash_minor !== null) {
                $smallest[$currency->currency] = $currency->smallest_cash_minor;
            }
        }

        return CashDenominations::ofMinor($smallest);
    }

    /**
     * @return KeptSale
     */
    private function keptSale(string $key): array
    {
        return $this->kept[$key] ?? throw new UnexpectedValueException("No earlier demo sale is called [{$key}].");
    }

    private function receiptNumber(): string
    {
        return ReceiptNumber::format($this->shop->till->receiptPrefix(), ++$this->receipts);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payoutPart(PayoutPart $part): array
    {
        return [
            'kind' => $part->kind->value,
            'currency' => $part->amount->getCurrency()->getCurrencyCode(),
            'amount_minor' => self::minor($part->amount),
            'rate' => self::decimal($part->rate),
            'in_sale_currency_minor' => self::minor($part->inSaleCurrency),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function put(string $table, array $data, CarbonImmutable $at, ?string $id = null): string
    {
        $id ??= (string) Str::uuid7();
        $this->items[] = [
            'op' => 'PUT',
            'table' => $table,
            'id' => $id,
            'data' => ['id' => $id] + $data,
            'idempotency_key' => self::KEY_PREFIX."{$table}:{$id}",
            'device_ts' => $at->format('Y-m-d\TH:i:sP'),
        ];

        return $id;
    }

    private static function minor(Money $money): int
    {
        return $money->getMinorAmount()->toInt();
    }

    private static function decimal(BigDecimal $number): string
    {
        return (string) $number->strippedOfTrailingZeros();
    }
}
