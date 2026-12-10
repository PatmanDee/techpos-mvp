<?php

namespace App\Domain\Sync;

use App\Domain\Money\Settlement\PayoutKind;
use App\Domain\Money\Settlement\TenderKind;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleChangePart;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SaleTender;
use App\Domain\Sales\SaleLineKind;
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

    /**
     * Append-only tables accept PUT only (ADR 0006). Every table synced so
     * far is append-only; mutable tables arrive with the catalogue.
     */
    public function isAppendOnly(): bool
    {
        return true;
    }

    /**
     * Applied in this order within one upload, so a sale exists before its
     * lines whatever order the device sent them in.
     */
    public function priority(): int
    {
        return match ($this) {
            self::Sales => 0,
            default => 1,
        };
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
        };
    }

    public function belongsToSale(): bool
    {
        return $this !== self::Sales;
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
            ],
            self::SaleLines => [
                'sale_id' => ['required', 'uuid'],
                'position' => $position,
                'item_id' => ['nullable', 'uuid'],
                'name' => ['required', 'string', 'max:255'],
                'unit_price_minor' => $minor,
                'quantity' => ['required', 'string', 'regex:/^\d{1,11}(\.\d{1,3})?$/D'],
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
                'approved_by_membership_id' => ['sometimes', 'nullable', 'uuid'],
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
        };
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
