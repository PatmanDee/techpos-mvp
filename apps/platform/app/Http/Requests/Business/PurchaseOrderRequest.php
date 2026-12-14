<?php

namespace App\Http\Requests\Business;

use App\Domain\Purchasing\Actions\OrderFromSupplier;
use App\Domain\Purchasing\Data\OrderData;
use App\Domain\Purchasing\Data\OrderLineData;
use App\Domain\Purchasing\Models\PurchaseOrder;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * SUP-09, ADR 0028 part 10: an order to a supplier from the back office.
 * The form makes its own id (UUIDv7). Quantities are decimal strings in
 * the pack asked for, or in single units. The same item may come twice
 * only in different packs. The shop, supplier, items and packs are checked
 * by OrderFromSupplier.
 */
class PurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('receive', PurchaseOrder::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'store_id' => ['required', 'uuid'],
            'supplier_id' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:300'],
            'lines' => ['required', 'array', 'min:1', 'max:'.OrderFromSupplier::MAX_LINES],
            'lines.*.variant_id' => ['required', 'uuid'],
            'lines.*.pack_id' => ['nullable', 'uuid'],
            'lines.*.quantity' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'supplier_id.required' => __('backoffice.orders.errors.supplier'),
            'lines.required' => __('Add at least one item.'),
            'lines.min' => __('Add at least one item.'),
            'lines.max' => __('backoffice.orders.errors.max_lines', ['max' => OrderFromSupplier::MAX_LINES]),
            'lines.*.quantity.regex' => __('Enter a quantity above zero, with up to 3 decimals.'),
            'lines.*.quantity.required' => __('Enter a quantity.'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $lines = $this->input('lines');

            if (! is_array($lines)) {
                return;
            }

            $seen = [];

            foreach ($lines as $line) {
                if (! is_array($line)) {
                    continue;
                }

                $key = self::scalar($line['variant_id'] ?? null).'|'.self::scalar($line['pack_id'] ?? null);

                if (isset($seen[$key])) {
                    $validator->errors()->add('lines', __('An item is on the list twice in the same pack. Put the quantities on one line.'));

                    return;
                }

                $seen[$key] = true;
            }
        }];
    }

    public function toData(): OrderData
    {
        /** @var list<array{variant_id: string, pack_id?: string|null, quantity: string}> $lines */
        $lines = array_values((array) $this->validated('lines'));

        return new OrderData(
            id: $this->string('id')->value(),
            storeId: $this->string('store_id')->value(),
            supplierId: $this->string('supplier_id')->value(),
            note: self::blank($this->input('note')),
            lines: array_map(fn (array $line): OrderLineData => new OrderLineData(
                variantId: $line['variant_id'],
                packId: self::blank($line['pack_id'] ?? null),
                quantity: $line['quantity'],
            ), $lines),
        );
    }

    private static function blank(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
