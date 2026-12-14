<?php

namespace App\Http\Requests\Business;

use App\Domain\Purchasing\Actions\ReceiveStock;
use App\Domain\Purchasing\Data\ReceiptData;
use App\Domain\Purchasing\Data\ReceiptLineData;
use App\Domain\Purchasing\Models\GoodsReceipt;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Validator;

/**
 * SUP-03, ADR 0028: goods received from the back office. The form makes
 * its own id (UUIDv7). Quantities are decimal strings in purchase units;
 * costs are decimal strings per purchase unit in the receipt's currency;
 * the rate is units of that currency per 1 base unit, up to 6 decimals.
 * The same item may come twice only in different packs. The items, packs,
 * currency and rate are checked by ReceiveStock.
 */
class GoodsReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('receive', GoodsReceipt::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'store_id' => ['required', 'uuid'],
            'supplier_id' => ['nullable', 'uuid'],
            'supplier_invoice' => ['nullable', 'string', 'max:64'],
            'invoice_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'rate' => ['nullable', 'string', 'regex:/^\d{1,12}(\.\d{1,6})?$/'],
            'note' => ['nullable', 'string', 'max:500'],
            'purchase_order_id' => ['nullable', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:'.ReceiveStock::MAX_LINES],
            'lines.*.variant_id' => ['required', 'uuid'],
            'lines.*.pack_id' => ['nullable', 'uuid'],
            'lines.*.quantity' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
            'lines.*.unit_cost' => ['required', 'string', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'lines.*.supplier_code' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => __('Add at least one item.'),
            'lines.min' => __('Add at least one item.'),
            'lines.max' => __('Receive at most :max items at once.', ['max' => ReceiveStock::MAX_LINES]),
            'lines.*.quantity.regex' => __('Enter a quantity above zero, with up to 3 decimals.'),
            'lines.*.quantity.required' => __('Enter a quantity.'),
            'lines.*.unit_cost.regex' => __('Enter a cost of zero or more, with up to 2 decimals.'),
            'lines.*.unit_cost.required' => __('Enter what one cost.'),
            'rate.regex' => __('Enter the rate as a number with up to 6 decimals.'),
            'invoice_date.before_or_equal' => __('The invoice date cannot be in the future.'),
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

    public function toData(): ReceiptData
    {
        /** @var list<array{variant_id: string, pack_id?: string|null, quantity: string, unit_cost: string, supplier_code?: string|null}> $lines */
        $lines = array_values((array) $this->validated('lines'));

        return new ReceiptData(
            id: $this->string('id')->value(),
            storeId: $this->string('store_id')->value(),
            supplierId: $this->text('supplier_id'),
            supplierInvoice: $this->text('supplier_invoice'),
            invoiceDate: $this->text('invoice_date'),
            currency: $this->string('currency')->value(),
            rate: $this->text('rate'),
            note: $this->text('note'),
            lines: array_map(fn (array $line): ReceiptLineData => new ReceiptLineData(
                variantId: $line['variant_id'],
                packId: self::blank($line['pack_id'] ?? null),
                quantity: $line['quantity'],
                unitCost: $line['unit_cost'],
                supplierCode: self::blank($line['supplier_code'] ?? null),
            ), $lines),
            purchaseOrderId: $this->text('purchase_order_id'),
        );
    }

    private function text(string $key): ?string
    {
        return self::blank($this->input($key));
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
