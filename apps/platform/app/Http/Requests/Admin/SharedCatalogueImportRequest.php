<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * MIG-01, ADR 0023: an operator's CSV of catalogue entries, up to 2 MB
 * (5,000 rows of barcode, name, brand, size and category fit easily).
 */
class SharedCatalogueImportRequest extends FormRequest
{
    public const int MAX_KILOBYTES = 2048;

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->is_platform_operator;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'extensions:csv,txt', 'max:'.self::MAX_KILOBYTES],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => __('Choose a CSV file.'),
            'file.extensions' => __('Upload a CSV file. In Excel or Google Sheets, save or download the sheet as CSV.'),
            'file.max' => __('A file can be up to 2 MB. Split it into smaller files.'),
        ];
    }
}
