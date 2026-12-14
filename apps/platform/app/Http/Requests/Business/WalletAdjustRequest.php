<?php

namespace App\Http\Requests\Business;

use App\Domain\Tenancy\Models\BusinessCurrency;
use App\Domain\Wallet\Models\WalletEntry;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * ADR 0032: a store credit adjustment. A currency the business uses, an
 * amount above zero in that currency's minor units, credit or debit, a
 * note saying why, and a key so a repeated submit writes once.
 */
class WalletAdjustRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('adjust', WalletEntry::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', Rule::in(self::currencies())],
            'amount' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/D'],
            'direction' => ['required', Rule::in(['credit', 'debit'])],
            'note' => ['required', 'string', 'max:255'],
            'key' => ['required', 'uuid'],
        ];
    }

    /**
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (BigDecimal::of($this->string('amount')->value())->isZero()) {
                    $validator->errors()->add('amount', self::line('backoffice.wallet.adjust.errors.amount'));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'currency.required' => self::line('backoffice.wallet.adjust.errors.currency'),
            'currency.in' => self::line('backoffice.wallet.adjust.errors.currency'),
            'amount.required' => self::line('backoffice.wallet.adjust.errors.amount'),
            'amount.regex' => self::line('backoffice.wallet.adjust.errors.amount'),
            'direction.required' => self::line('backoffice.wallet.adjust.errors.direction'),
            'direction.in' => self::line('backoffice.wallet.adjust.errors.direction'),
            'note.required' => self::line('backoffice.wallet.adjust.errors.note'),
            'note.max' => self::line('backoffice.wallet.adjust.errors.note_max'),
        ];
    }

    /**
     * The signed amount: below zero for a debit.
     */
    public function money(): Money
    {
        $amount = Money::of($this->string('amount')->value(), $this->string('currency')->value());

        return $this->string('direction')->value() === 'debit' ? $amount->negated() : $amount;
    }

    /**
     * @return list<string>
     */
    public static function currencies(): array
    {
        $codes = [];

        foreach (BusinessCurrency::query()->whereNull('archived_at')->orderBy('position')->get(['currency']) as $currency) {
            $codes[] = $currency->currency;
        }

        return $codes;
    }

    private static function line(string $key): string
    {
        $line = __($key);

        return is_string($line) ? $line : $key;
    }
}
