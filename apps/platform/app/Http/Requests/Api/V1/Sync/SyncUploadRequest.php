<?php

namespace App\Http\Requests\Api\V1\Sync;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Only the batch's shape is checked here. Each item is checked on its own,
 * so one bad item is refused without losing the rest (ADR 0012).
 */
class SyncUploadRequest extends FormRequest
{
    public const int MAX_ITEMS = 500;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * Device writes in the order they were made. Each item is
             * `{ op, table, id, data, idempotency_key, device_ts }`; op is PUT,
             * PATCH or DELETE; money is integer minor units.
             */
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_ITEMS],
        ];
    }

    /**
     * @return list<mixed>
     */
    public function uploadItems(): array
    {
        $items = $this->input('items');

        return is_array($items) ? array_values($items) : [];
    }
}
