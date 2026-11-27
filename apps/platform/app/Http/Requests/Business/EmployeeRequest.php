<?php

namespace App\Http\Requests\Business;

use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Models\Role;
use App\Http\Middleware\SetTenantContext;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * ONB-07, EMP-01: a new employee (name, phone, role), or a new role for an
 * existing one. Only roles the person may give are accepted: active ones,
 * and Owner only when they are an owner.
 */
class EmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->employee();

        return $employee === null
            ? $this->user()?->can('create', Membership::class) ?? false
            : $this->user()?->can('update', $employee) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $roleRule = [
            'required', 'string', 'uuid',
            function (string $attribute, mixed $value, Closure $fail): void {
                if ($this->role() === null) {
                    $fail(__('Choose one of the roles offered.'));
                }
            },
        ];

        if ($this->employee() !== null) {
            return ['role_id' => $roleRule];
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            // Optional for staff who only use a PIN (ADR 0015); AddEmployee decides.
            'phone' => ['nullable', 'string', 'max:32'],
            'role_id' => $roleRule,
            // Optional here; the PIN rules themselves live in SetPin.
            'pin' => ['nullable', 'string', 'max:8'],
        ];
    }

    public function role(): ?Role
    {
        $id = $this->input('role_id');

        return is_string($id)
            ? Role::assignableBy(SetTenantContext::requireMembership($this))->find($id)
            : null;
    }

    public function employee(): ?Membership
    {
        $membership = $this->route('membership');

        return $membership instanceof Membership ? $membership : null;
    }
}
