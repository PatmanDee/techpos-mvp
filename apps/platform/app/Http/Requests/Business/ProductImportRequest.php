<?php

namespace App\Http\Requests\Business;

use App\Domain\Catalogue\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * MIG-03, ADR 0022: an uploaded product file: a CSV of up to 1 MB. Adding
 * and changing products are both needed.
 */
class ProductImportRequest extends FormRequest
{
    public const int MAX_KILOBYTES = 1024;

    public function authorize(): bool
    {
        return Gate::allows('create', Product::class) && Gate::allows('update', Product::class);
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
            'file.max' => __('A file can be up to 1 MB. Split it into smaller files.'),
        ];
    }
}
