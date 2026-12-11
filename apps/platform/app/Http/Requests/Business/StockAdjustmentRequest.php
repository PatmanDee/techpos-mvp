<?php

namespace App\Http\Requests\Business;

use App\Domain\Stock\Actions\AdjustStock;
use App\Domain\Stock\AdjustmentMode;
use App\Domain\Stock\AdjustmentReason;
use App\Domain\Stock\Data\AdjustmentData;
use App\Domain\Stock\Data\AdjustmentLineData;
use App\Domain\Stock\Models\StockAdjustment;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * INV-03, ADR 0027: a stock adjustment from the back office. The form makes
 * its own id (UUIDv7). Quantities are decimal strings in base units, at or
 * above zero; the mode says whether they are added, removed or the count.
 * Each reason allows only its modes, and "other" needs a note. The items
 * themselves are checked by AdjustStock.
 */
class StockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('adjust', StockAdjustment::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'store_id' => ['required', 'uuid'],
            'reason' => ['required', Rule::enum(AdjustmentReason::class)],
            'note' => ['nullable', 'string', 'max:500', Rule::requiredIf(fn (): bool => $this->input('reason') === AdjustmentReason::Other->value)],
            'lines' => ['required', 'array', 'min:1', 'max:'.AdjustStock::MAX_LINES],
            'lines.*.variant_id' => ['required', 'uuid', 'distinct'],
            'lines.*.mode' => ['required', Rule::enum(AdjustmentMode::class)],
            'lines.*.quantity' => ['required', 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.required' => __('Say what happened: a note is needed for "Other".'),
            'lines.required' => __('Add at least one item.'),
            'lines.min' => __('Add at least one item.'),
            'lines.max' => __('Adjust at most :max items at once.', ['max' => AdjustStock::MAX_LINES]),
            'lines.*.variant_id.distinct' => __('This item is already on the list.'),
            'lines.*.quantity.regex' => __('Enter a quantity of zero or more, with up to 3 decimals.'),
            'lines.*.quantity.required' => __('Enter a quantity.'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $reason = AdjustmentReason::tryFrom($this->string('reason')->value());
            $lines = $this->input('lines');

            if ($reason === null || ! is_array($lines)) {
                return;
            }

            foreach ($lines as $i => $line) {
                $mode = is_array($line) && is_string($line['mode'] ?? null) ? AdjustmentMode::tryFrom($line['mode']) : null;

                if ($mode !== null && ! $reason->allows($mode)) {
                    $validator->errors()->add("lines.{$i}.mode", $mode === AdjustmentMode::Set
                        ? __('Only opening stock and corrections may set the count.')
                        : __(':reason only takes stock out.', ['reason' => $reason->label()]));
                }
            }
        }];
    }

    public function toData(): AdjustmentData
    {
        /** @var list<array{variant_id: string, mode: string, quantity: string}> $lines */
        $lines = array_values((array) $this->validated('lines'));
        $note = trim($this->string('note')->value());

        return new AdjustmentData(
            id: $this->string('id')->value(),
            storeId: $this->string('store_id')->value(),
            reason: AdjustmentReason::from($this->string('reason')->value()),
            note: $note === '' ? null : $note,
            lines: array_map(fn (array $line): AdjustmentLineData => new AdjustmentLineData(
                variantId: $line['variant_id'],
                mode: AdjustmentMode::from($line['mode']),
                quantity: $line['quantity'],
            ), $lines),
        );
    }
}
