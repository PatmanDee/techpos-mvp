<?php

namespace App\Http\Requests\Business;

use App\Domain\Purchasing\Data\ReversalData;
use App\Domain\Purchasing\Models\GoodsReceipt;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * ADR 0028: lines of a receipt to reverse in full, with the new reversing
 * receipt's id (UUIDv7, made by the form) and an optional note.
 */
class ReceiptReversalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('reverse', GoodsReceipt::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'uuid'],
            'line_ids' => ['required', 'array', 'min:1'],
            'line_ids.*' => ['required', 'uuid', 'distinct'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'line_ids.required' => __('Choose the lines to reverse.'),
            'line_ids.min' => __('Choose the lines to reverse.'),
        ];
    }

    public function toData(): ReversalData
    {
        /** @var list<string> $lineIds */
        $lineIds = array_values((array) $this->validated('line_ids'));
        $note = trim($this->string('note')->value());

        return new ReversalData(
            id: $this->string('id')->value(),
            lineIds: $lineIds,
            note: $note === '' ? null : $note,
        );
    }
}
