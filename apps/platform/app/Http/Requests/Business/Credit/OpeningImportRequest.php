<?php

namespace App\Http\Requests\Business\Credit;

use App\Domain\Catalogue\Import\CsvFile;
use App\Domain\Credit\Models\AccountEntry;
use App\Support\Translation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

/**
 * CRD-07, MIG-07, ADR 0033 part 10: a file of opening balances, a CSV of
 * up to 1 MB, from someone who may manage credit.
 */
class OpeningImportRequest extends FormRequest
{
    private const int MAX_KILOBYTES = 1024;

    public function authorize(): bool
    {
        return Gate::allows('manage', AccountEntry::class);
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
            'file.required' => Translation::line('backoffice.credit.import.errors.file'),
            'file.file' => Translation::line('backoffice.credit.import.errors.file'),
            'file.extensions' => Translation::line('backoffice.credit.import.errors.extensions'),
            'file.max' => Translation::line('backoffice.credit.import.errors.max'),
        ];
    }

    public function csv(): CsvFile
    {
        $file = $this->file('file');

        return CsvFile::read($file instanceof UploadedFile ? (string) $file->get() : '');
    }
}
