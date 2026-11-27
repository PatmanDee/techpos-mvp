<?php

namespace App\Http\Requests\Business;

use App\Domain\Tenancy\Models\BusinessCurrency;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * CUR-01: one currency's settings. The smallest cash denomination is a
 * decimal string in that currency (never a float), or empty for no cash.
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
                function (string $attribute, mixed $value, Closure $fail): void {
                    $money = is_string($value) ? $this->parse($value) : null;

                    if ($money === null || ! $money->isPositive()) {
                        $fail(__('Enter an amount above zero that the currency can hold, for example 0.50.'));
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['smallest_cash.regex' => __('Enter an amount above zero that the currency can hold, for example 0.50.')];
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

    private function parse(string $amount): ?Money
    {
        try {
            return Money::of($amount, $this->code());
        } catch (MathException|MoneyException) {
            return null;
        }
    }
}
