<?php

namespace App\Http\Requests\Business\Expenses;

use App\Domain\Credit\PaymentWays;
use App\Domain\Expenses\Data\NewExpense;
use App\Domain\Expenses\ExpenseCategory;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Tax\TaxRates;
use App\Domain\Tenancy\Models\Store;
use App\Http\Requests\Business\WalletAdjustRequest;
use App\Support\Translation;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * EXP-01, ADR 0035: an expense paid outside the till: what for, an amount
 * above zero in a currency the business uses, how and when it was paid (not
 * a day to come), the shop or the whole business, and an optional note and
 * receipt photo. The key makes a repeated submit write once; `confirmed` is
 * set once the person has seen the duplicate warning.
 */
class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage', Expense::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'key' => ['required', 'uuid'],
            'store_id' => ['nullable', 'uuid'],
            'category' => ['required', Rule::enum(ExpenseCategory::class)],
            'currency' => ['required', 'string', Rule::in(WalletAdjustRequest::currencies())],
            'amount' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,2})?$/D'],
            'method' => ['required', 'string', Rule::in(array_keys(PaymentWays::all()))],
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::now(TaxRates::TIMEZONE)->toDateString()],
            'note' => ['nullable', 'required_if:category,other', 'string', 'max:255'],
            'photo' => ['nullable', 'file', 'max:5120', 'mimes:jpeg,jpg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp'],
            'confirmed' => ['nullable', 'boolean'],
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
                    $validator->errors()->add('amount', Translation::line('backoffice.expenses.errors.amount'));
                }

                if ($this->filled('store_id') && Store::query()->whereKey($this->string('store_id')->value())->doesntExist()) {
                    $validator->errors()->add('store_id', Translation::line('backoffice.expenses.errors.shop'));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $line = fn (string $key): string => Translation::line('backoffice.expenses.errors.'.$key);

        return [
            'store_id.uuid' => $line('shop'),
            'category.required' => $line('category'),
            'category.enum' => $line('category'),
            'currency.required' => $line('currency'),
            'currency.in' => $line('currency'),
            'amount.required' => $line('amount'),
            'amount.regex' => $line('amount'),
            'method.required' => $line('method'),
            'method.in' => $line('method'),
            'spent_on.required' => $line('day'),
            'spent_on.date_format' => $line('day'),
            'spent_on.before_or_equal' => $line('future'),
            'note.required_if' => $line('note'),
            'note.max' => $line('note_long'),
            'photo.max' => $line('photo_size'),
            // PHP refused the upload before Laravel saw it (upload_max_filesize).
            'photo.uploaded' => $line('photo_size'),
            'photo.file' => $line('photo_type'),
            'photo.mimes' => $line('photo_type'),
            'photo.mimetypes' => $line('photo_type'),
        ];
    }

    public function toExpense(): NewExpense
    {
        $method = PaymentWays::all()[$this->string('method')->value()];
        $photo = $this->file('photo');
        $contents = $photo instanceof UploadedFile ? $photo->get() : false;
        $note = $this->string('note')->trim()->value();

        return new NewExpense(
            key: $this->string('key')->lower()->value(),
            storeId: $this->filled('store_id') ? $this->string('store_id')->value() : null,
            category: ExpenseCategory::from($this->string('category')->value()),
            amount: Money::of($this->string('amount')->value(), $this->string('currency')->value()),
            method: $method->key->value ?? 'custom',
            paymentMethodId: $method->id,
            spentOn: CarbonImmutable::parse($this->string('spent_on')->value(), TaxRates::TIMEZONE)->startOfDay(),
            note: $note === '' ? null : $note,
            photo: is_string($contents) ? $contents : null,
            confirmed: $this->boolean('confirmed'),
        );
    }
}
