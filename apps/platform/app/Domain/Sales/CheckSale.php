<?php

namespace App\Domain\Sales;

use App\Domain\Money\Balance;
use App\Domain\Money\Cart\CartCalculator;
use App\Domain\Money\Cart\CartLine;
use App\Domain\Money\Cart\CartTotals;
use App\Domain\Money\Cart\Discount;
use App\Domain\Money\Cart\TaxCategory;
use App\Domain\Money\ExchangeRates;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleChangePart;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use InvalidArgumentException;

/**
 * Recomputes an uploaded sale with the money kernel (LPV-07, ADR 0012) and
 * reports every difference from what the device stored. Nothing is
 * corrected: stored values are never recomputed, only checked.
 *
 * The check uses the sale's own copies of prices, tax rates and exchange
 * rates, so it finds device arithmetic errors and tampering, not price
 * changes made after the sale.
 */
final class CheckSale
{
    public function __construct(
        private readonly CheckApprovals $approvals = new CheckApprovals,
        private readonly CheckReferences $references = new CheckReferences,
    ) {}

    /**
     * @return array<string, array<string, mixed>> Details keyed by SaleFlagReason value.
     */
    public function handle(Sale $sale): array
    {
        $sale->loadMissing(['lines', 'tenders', 'changeParts']);

        $problems = [];

        $computed = null;

        if ($sale->lines->isEmpty()) {
            $problems[SaleFlagReason::NoLines->value] = ['lines' => 0];
        } else {
            $computed = $this->computed($sale);
            $totals = is_string($computed) ? ['error' => $computed] : $this->totalsDifferences($sale, $computed);

            if ($totals !== []) {
                $problems[SaleFlagReason::TotalsMismatch->value] = $totals;
            }
        }

        $approvals = $this->approvals->problems($sale, $computed instanceof CartTotals ? $computed : null);

        if ($approvals !== []) {
            $problems[SaleFlagReason::ApprovalMissing->value] = $approvals;
        }

        $references = $this->references->problems($sale);

        if ($references !== []) {
            $problems[SaleFlagReason::ReferenceMissing->value] = $references;
        }

        $rates = $this->rates($sale);

        if (is_string($rates)) {
            $problems[SaleFlagReason::RatesInconsistent->value] = ['error' => $rates];
        } else {
            $conversions = $this->conversionDifferences($sale, $rates);

            if ($conversions !== []) {
                $problems[SaleFlagReason::ConversionMismatch->value] = $conversions;
            }
        }

        if (! $this->isBalanced($sale)) {
            $problems[SaleFlagReason::Unbalanced->value] = [
                'total_minor' => $sale->total_minor,
                'rounding_minor' => $sale->rounding_minor,
                'tendered_minor' => $sale->tenders->sum('in_sale_currency_minor'),
                'change_minor' => $sale->changeParts->sum('in_sale_currency_minor'),
            ];
        }

        $notEnabled = $this->currenciesNotEnabled($sale);

        if ($notEnabled !== []) {
            $problems[SaleFlagReason::CurrencyNotEnabled->value] = ['currencies' => $notEnabled];
        }

        return $problems;
    }

    /**
     * The sale recomputed from its own lines, or why it cannot be. A method
     * surcharge or discount line is an adjustment: it may be negative and
     * takes no share of the cart discount (ADR 0025).
     */
    private function computed(Sale $sale): CartTotals|string
    {
        try {
            return CartCalculator::calculate(
                $sale->currency,
                array_values($sale->lines->map(fn (SaleLine $line): CartLine => CartLine::of(
                    id: $line->id,
                    unitPrice: $this->money($line->unit_price_minor, $sale->currency),
                    quantity: $line->quantity,
                    taxCategory: TaxCategory::of($line->tax_category, $line->tax_rate),
                    discount: $line->discount_minor === 0 ? null : Discount::fixed($this->money($line->discount_minor, $sale->currency)),
                    priceIncludesTax: $line->price_includes_tax,
                    adjustment: $line->kind?->isAdjustment() ?? false,
                ))->all()),
                pricesIncludeTax: $sale->prices_include_tax,
                cartDiscount: $sale->cart_discount_minor === 0 ? null : Discount::fixed($this->money($sale->cart_discount_minor, $sale->currency)),
            );
        } catch (InvalidArgumentException|MathException|MoneyException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function totalsDifferences(Sale $sale, CartTotals $computed): array
    {
        $differences = $this->saleDifferences($sale, $computed);
        $lines = [];

        foreach ($sale->lines->values() as $i => $line) {
            $result = $computed->lines[$i];
            $lineDifferences = $this->differences([
                'discount_minor' => [$line->discount_minor, $result->lineDiscount],
                'cart_discount_minor' => [$line->cart_discount_minor, $result->cartDiscount],
                'amount_minor' => [$line->amount_minor, $result->amount],
                'tax_minor' => [$line->tax_minor, $result->tax],
                'total_minor' => [$line->total_minor, $result->total],
            ]);

            if ($lineDifferences !== []) {
                $lines[$line->id] = $lineDifferences;
            }
        }

        return $lines === [] ? $differences : $differences + ['lines' => $lines];
    }

    /**
     * @return array<string, mixed>
     */
    private function saleDifferences(Sale $sale, CartTotals $computed): array
    {
        return $this->differences([
            'subtotal_minor' => [$sale->subtotal_minor, $computed->subtotal],
            'discount_minor' => [$sale->discount_minor, $computed->discountTotal],
            'tax_minor' => [$sale->tax_minor, $computed->taxTotal],
            'total_minor' => [$sale->total_minor, $computed->total],
        ]);
    }

    /**
     * @param  array<string, array{0: int, 1: Money}>  $pairs  Stored minor amount and computed money.
     * @return array<string, array{stored: int, computed: int}>
     */
    private function differences(array $pairs): array
    {
        $differences = [];

        foreach ($pairs as $field => [$stored, $computed]) {
            $computedMinor = $computed->getMinorAmount()->toInt();

            if ($stored !== $computedMinor) {
                $differences[$field] = ['stored' => $stored, 'computed' => $computedMinor];
            }
        }

        return $differences;
    }

    /**
     * The rate table the device used, or why it cannot be built: each
     * currency must carry one rate throughout the sale, and the base
     * currency the rate 1.
     */
    private function rates(Sale $sale): ExchangeRates|string
    {
        /** @var array<string, string> $rates */
        $rates = [$sale->currency => $sale->rate];
        $parts = [...$sale->tenders->all(), ...$sale->changeParts->all()];

        foreach ($parts as $part) {
            $known = $rates[$part->currency] ?? null;

            if ($known !== null && ! BigDecimal::of($known)->isEqualTo($part->rate)) {
                return "[{$part->currency}] has two rates in one sale: {$known} and {$part->rate}.";
            }

            $rates[$part->currency] = $part->rate;
        }

        try {
            return ExchangeRates::of($sale->base_currency, $rates);
        } catch (InvalidArgumentException|MoneyException $e) {
            return $e->getMessage();
        }
    }

    /**
     * @return array<string, array{stored: int, computed: int}>
     */
    private function conversionDifferences(Sale $sale, ExchangeRates $rates): array
    {
        $differences = [];

        /** @var list<SaleTender|SaleChangePart> $parts */
        $parts = [...$sale->tenders->all(), ...$sale->changeParts->all()];

        foreach ($parts as $part) {
            try {
                $computed = $rates->convert($this->money($part->amount_minor, $part->currency), $sale->currency)
                    ->getMinorAmount()->toInt();
            } catch (InvalidArgumentException|MathException|MoneyException) {
                $computed = null;
            }

            if ($computed !== $part->in_sale_currency_minor) {
                $differences[$part->id] = ['stored' => $part->in_sale_currency_minor, 'computed' => $computed ?? 0];
            }
        }

        return $differences;
    }

    private function isBalanced(Sale $sale): bool
    {
        try {
            return Balance::isBalanced(
                $this->money($sale->total_minor, $sale->currency),
                array_values($sale->tenders->map(fn (SaleTender $t): Money => $this->money($t->in_sale_currency_minor, $sale->currency))->all()),
                array_values($sale->changeParts->map(fn (SaleChangePart $c): Money => $this->money($c->in_sale_currency_minor, $sale->currency))->all()),
                $this->money($sale->rounding_minor, $sale->currency),
            );
        } catch (MoneyException) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function currenciesNotEnabled(Sale $sale): array
    {
        $used = [$sale->currency];

        foreach ([...$sale->tenders->all(), ...$sale->changeParts->all()] as $part) {
            $used[] = $part->currency;
        }

        $enabled = BusinessCurrency::query()->whereNull('archived_at')->get()
            ->map(fn (BusinessCurrency $currency): string => $currency->currency)
            ->all();

        $notEnabled = array_values(array_unique(array_diff($used, $enabled)));
        sort($notEnabled);

        return $notEnabled;
    }

    private function money(int $minor, string $currency): Money
    {
        return Money::ofMinor($minor, $currency);
    }
}
