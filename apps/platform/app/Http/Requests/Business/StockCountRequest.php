<?php

namespace App\Http\Requests\Business;

use App\Domain\Stock\Actions\RunStockCount;
use App\Domain\Stock\CountKind;
use App\Domain\Stock\Data\CountData;
use App\Domain\Stock\Models\StockCount;
use App\Http\Middleware\SetTenantContext;
use Brick\Money\Money;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * CNT-01, CNT-04, CNT-07, ADR 0029: setting up a stock count. The form
 * makes its own id (UUIDv7). The quantity threshold is in base units; the
 * value threshold is an amount in the base currency. The shop, categories,
 * suppliers and items are checked by RunStockCount.
 */
class StockCountRequest extends FormRequest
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
            'store_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::enum(CountKind::class)],
            'category_ids' => ['array', 'max:200'],
            'category_ids.*' => ['uuid', 'distinct'],
            'supplier_ids' => ['array', 'max:200'],
            'supplier_ids.*' => ['uuid', 'distinct'],
            'variant_ids' => ['array', 'max:500'],
            'variant_ids.*' => ['uuid', 'distinct'],
            'size' => ['nullable', 'integer', 'min:1', 'max:'.RunStockCount::MAX_CYCLE],
            'blind' => ['boolean'],
            'recount_over_quantity' => ['nullable', 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'recount_over_value' => ['nullable', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'size.min' => __('backoffice.counts.errors.size', ['max' => RunStockCount::MAX_CYCLE]),
            'size.max' => __('backoffice.counts.errors.size', ['max' => RunStockCount::MAX_CYCLE]),
            'recount_over_quantity.regex' => __('backoffice.counts.errors.threshold_quantity'),
            'recount_over_value.regex' => __('backoffice.counts.errors.threshold_value'),
        ];
    }

    public function toData(): CountData
    {
        $base = SetTenantContext::requireMembership($this)->business->base_currency;
        $value = $this->text('recount_over_value');
        $size = $this->input('size');

        return new CountData(
            id: $this->string('id')->value(),
            storeId: $this->string('store_id')->value(),
            kind: CountKind::from($this->string('kind')->value()),
            categoryIds: $this->ids('category_ids'),
            supplierIds: $this->ids('supplier_ids'),
            variantIds: $this->ids('variant_ids'),
            size: is_numeric($size) ? (int) $size : RunStockCount::DEFAULT_CYCLE,
            blind: $this->boolean('blind'),
            recountOverQuantity: $this->text('recount_over_quantity'),
            recountOverValueMinor: $value === null ? null : Money::of($value, $base)->getMinorAmount()->toInt(),
            note: $this->text('note'),
        );
    }

    /**
     * @return list<string>
     */
    private function ids(string $key): array
    {
        $ids = $this->validated($key, []);

        return array_values(array_filter(is_array($ids) ? $ids : [], is_string(...)));
    }

    private function text(string $key): ?string
    {
        $value = $this->input($key);
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
