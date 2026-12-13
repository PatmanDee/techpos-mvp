<?php

namespace App\Http\Requests\Business;

use App\Domain\Stock\Data\CountEntryData;
use App\Domain\Stock\Models\StockCount;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * CNT-02, CNT-03, ADR 0029: one entry on a stock count, a scan or a typed
 * amount in base units, below zero to take back an earlier one. The page
 * makes the id (UUIDv7). The unit and the item's total are checked by
 * RunStockCount.
 */
class StockCountEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('count', StockCount::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'variant_id' => ['required', 'uuid'],
            'quantity' => ['required', 'string', 'regex:/^-?\d{1,9}(\.\d{1,3})?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'quantity.required' => __('backoffice.counts.errors.quantity'),
            'quantity.regex' => __('backoffice.counts.errors.quantity'),
        ];
    }

    public function toData(): CountEntryData
    {
        return new CountEntryData(
            id: $this->string('id')->value(),
            variantId: $this->string('variant_id')->value(),
            quantity: $this->string('quantity')->value(),
        );
    }
}
