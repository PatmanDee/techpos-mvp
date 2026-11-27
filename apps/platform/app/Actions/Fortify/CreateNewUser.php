<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Domain\Identity\PhoneNumber;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;

/**
 * ONB-01: sign up with name, phone and password. The phone is normalised to
 * E.164 before the uniqueness check, so 0772... and +263772... are the same
 * person. The business is created in the onboarding wizard, not here.
 */
class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        // ADR 0015: public sign-up is off unless POS_SIGN_UP_OPEN is set.
        abort_unless(config()->boolean('pos.sign_up.open'), 404);

        $phone = is_string($input['phone'] ?? null) && PhoneNumber::isValid($input['phone'])
            ? PhoneNumber::parse($input['phone'])->e164
            : null;

        Validator::make(['phone' => $phone] + $input, [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', Rule::unique(User::class)],
            'password' => $this->passwordRules(),
        ], [
            'phone.required' => __('Enter a valid mobile number.'),
        ])->validate();

        return User::create([
            'name' => $input['name'],
            'phone' => $phone,
            'password' => $input['password'],
        ]);
    }
}
