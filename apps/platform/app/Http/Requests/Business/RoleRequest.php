<?php

namespace App\Http\Requests\Business;

use App\Domain\Identity\Data\RoleDefinition;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permission;
use App\Http\Middleware\SetTenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\MoneyException;
use Brick\Money\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * EMP-02, EMP-05: a custom role. Permissions come from the Permission enum,
 * without the owner-only ones. The maximum discount is a percentage with at
 * most two decimals; the refund limit is a decimal string in the base
 * currency, or empty for no limit.
 */
class RoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $role = $this->editedRole();

        return $role === null
            ? $this->user()?->can('create', Role::class) ?? false
            : $this->user()?->can('update', $role) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => [
                'required', 'string', 'max:64',
                function (string $attribute, mixed $value, Closure $fail): void {
                    $query = Role::query()->where('name', $value);
                    $role = $this->editedRole();

                    if ($role !== null) {
                        $query->whereKeyNot($role->id);
                    }

                    if ($query->exists()) {
                        $fail(__('Another role already has this name.'));
                    }
                },
            ],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in(self::grantable())],
            'max_discount_percent' => [
                'required', 'string', 'regex:/^\d{1,3}(\.\d{1,2})?$/D',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && BigDecimal::of($value)->isGreaterThan(100)) {
                        $fail(__('A discount is at most 100%.'));
                    }
                },
            ],
            'refund_limit' => [
                'nullable', 'string', 'regex:/^\d{1,12}(\.\d{1,4})?$/D',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && $this->parseRefundLimit($value) === null) {
                        $fail(__('Enter an amount the main currency can hold, for example 20.00.'));
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'permissions.*.in' => __('This permission cannot be given to a custom role.'),
            'max_discount_percent.regex' => __('Enter a percentage from 0 to 100, for example 5 or 12.5.'),
            'refund_limit.regex' => __('Enter an amount the main currency can hold, for example 20.00.'),
        ];
    }

    public function toDefinition(): RoleDefinition
    {
        $permissions = [];

        foreach ($this->array('permissions') as $value) {
            $permission = is_string($value) ? Permission::tryFrom($value) : null;

            if ($permission !== null) {
                $permissions[] = $permission;
            }
        }

        return new RoleDefinition(
            name: $this->string('name')->trim()->value(),
            permissions: $permissions,
            maxDiscountPercent: $this->string('max_discount_percent')->value(),
            refundLimit: $this->filled('refund_limit') ? $this->parseRefundLimit($this->string('refund_limit')->value()) : null,
        );
    }

    /**
     * @return list<string>
     */
    private static function grantable(): array
    {
        $values = [];

        foreach (Permission::cases() as $permission) {
            if (! in_array($permission, Permission::ownerOnly(), true)) {
                $values[] = $permission->value;
            }
        }

        return $values;
    }

    private function parseRefundLimit(string $amount): ?Money
    {
        try {
            return Money::of($amount, SetTenantContext::requireMembership($this)->business->base_currency);
        } catch (MathException|MoneyException) {
            return null;
        }
    }

    private function editedRole(): ?Role
    {
        $role = $this->route('role');

        return $role instanceof Role ? $role : null;
    }
}
