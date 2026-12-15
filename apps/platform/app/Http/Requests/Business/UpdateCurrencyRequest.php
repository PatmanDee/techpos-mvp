<?php

namespace App\Http\Requests\Business;

use App\Domain\Money\RoundingDirection;
use App\Domain\Tenancy\Models\BusinessCurrency;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * CUR-01, CUR-05: one currency's settings. The smallest cash denomination
 * and the price step are decimal strings in that currency (never floats);
 * empty means no cash, or no step. Without the price step fields the
 * current step is kept.
 *
 * SHF-04, ADR 0034: the notes and coins counted at a cash-up (each at least
 * the smallest cash denomination) and the variance threshold. Without those
 * fields the current ones are kept; an empty list means the defaults.
 */
class UpdateCurrencyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', BusinessCurrency::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'priced_in' => ['required', 'boolean'],
            'smallest_cash' => [
                'nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,4})?$/D',
                $this->positiveAmount(...),
            ],
            'price_step' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,4})?$/D', $this->positiveAmount(...)],
            'price_rounding' => ['sometimes', Rule::enum(RoundingDirection::class)],
            'denominations' => ['sometimes', 'nullable', 'array', 'max:20'],
            'denominations.*' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,4})?$/D', $this->positiveAmount(...), $this->countable(...)],
            'variance_threshold' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,4})?$/D', $this->holdable(...)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'smallest_cash.regex' => __('Enter an amount above zero that the currency can hold, for example 0.50.'),
            'price_step.regex' => __('Enter an amount above zero that the currency can hold, for example 0.50.'),
            'denominations.*.regex' => __('backoffice.currencies.errors.denomination'),
            'variance_threshold.regex' => __('backoffice.currencies.errors.threshold'),
        ];
    }

    public function code(): string
    {
        $code = $this->route('currency');

        return is_string($code) ? $code : '';
    }

    public function smallestCash(): ?Money
    {
        return $this->filled('smallest_cash') ? $this->parse($this->string('smallest_cash')->value()) : null;
    }

    /**
     * CUR-05: the new price step and its direction, or null to keep the
     * current ones.
     *
     * @return array{step: Money|null, rounding: RoundingDirection}|null
     */
    public function priceStep(): ?array
    {
        if (! $this->has('price_step') && ! $this->has('price_rounding')) {
            return null;
        }

        return [
            'step' => $this->filled('price_step') ? $this->parse($this->string('price_step')->value()) : null,
            'rounding' => $this->enum('price_rounding', RoundingDirection::class) ?? RoundingDirection::Nearest,
        ];
    }

    /**
     * SHF-04: the notes and coins, largest first, and the variance threshold;
     * null keeps the current ones.
     *
     * @return array{denominations: list<Money>|null, threshold: Money|null}|null
     */
    public function cashCount(): ?array
    {
        if (! $this->has('denominations') && ! $this->has('variance_threshold')) {
            return null;
        }

        $denominations = [];

        foreach ((array) $this->input('denominations', []) as $value) {
            $money = is_string($value) ? $this->parse($value) : null;

            if ($money !== null) {
                $denominations[$money->getMinorAmount()->toInt()] = $money;
            }
        }

        krsort($denominations);

        return [
            'denominations' => $denominations === [] ? null : array_values($denominations),
            'threshold' => $this->filled('variance_threshold') ? $this->parse($this->string('variance_threshold')->value()) : null,
        ];
    }

    /**
     * A note or coin smaller than the smallest cash denomination cannot be
     * in the drawer.
     */
    private function countable(string $attribute, mixed $value, Closure $fail): void
    {
        $money = is_string($value) ? $this->parse($value) : null;
        $smallest = $this->smallestCash();

        if ($money !== null && $smallest !== null && $money->isLessThan($smallest)) {
            $fail(__('backoffice.currencies.errors.denomination_small', ['smallest' => (string) $smallest->getAmount()]));
        }
    }

    private function holdable(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $this->parse($value) === null) {
            $fail(__('backoffice.currencies.errors.threshold'));
        }
    }

    private function positiveAmount(string $attribute, mixed $value, Closure $fail): void
    {
        $money = is_string($value) ? $this->parse($value) : null;

        if ($money === null || ! $money->isPositive()) {
            $fail(__('Enter an amount above zero that the currency can hold, for example 0.50.'));
        }
    }

    private function parse(string $amount): ?Money
    {
        try {
            return Money::of($amount, $this->code());
        } catch (MathException|MoneyException) {
            return null;
        }
    }
}
