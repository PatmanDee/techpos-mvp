<?php

namespace App\Http\Requests\Admin;

use App\Domain\Licensing\Models\Plan;
use App\Domain\Licensing\Module;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ADR 0016: one of an operator's licence changes, chosen by the route:
 * change the plan, set the add-ons, renew, suspend or reactivate.
 */
class LicenceRequest extends FormRequest
{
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
        $note = ['note' => ['nullable', 'string', 'max:500']];

        return match ($this->route()?->getName()) {
            'admin.clients.plan' => ['plan_id' => ['required', 'uuid', Rule::exists(Plan::class, 'id')]],
            'admin.clients.add-ons' => [
                'add_ons' => ['nullable', 'array'],
                'add_ons.*' => ['string', Rule::in(Module::keys(Module::addOns()))],
            ],
            'admin.clients.renew' => [
                'ends_on' => ['required', 'date_format:Y-m-d'],
                'grace_days' => ['required', 'integer', 'min:0', 'max:90'],
                ...$note,
            ],
            default => $note,
        };
    }

    public function note(): ?string
    {
        return $this->filled('note') ? $this->string('note')->trim()->value() : null;
    }
}
