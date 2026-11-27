<?php

namespace App\Http\Requests\Business;

use App\Domain\Catalogue\Models\Category;
use App\Domain\Catalogue\Models\PriceLevel;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * PRD-01, PRD-09: the name of a category or a price level.
 */
class CatalogueNameRequest extends FormRequest
{
    public function authorize(): bool
    {
        $model = str_starts_with((string) $this->route()?->getName(), 'business.price-levels.') ? PriceLevel::class : Category::class;

        return Gate::allows($this->isMethod('post') ? 'create' : 'update', $model);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:64']];
    }

    public function name(): string
    {
        return $this->string('name')->trim()->value();
    }
}
