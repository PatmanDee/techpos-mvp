<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\PhoneNumber;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Hash;

/**
 * Phone and password, for the API (ADR 0005). Unknown numbers, people with
 * no password (PIN-only staff) and wrong passwords fail the same way.
 */
final class CheckPassword
{
    /**
     * @throws AuthenticationException
     */
    public function handle(string $phone, string $password): User
    {
        $e164 = PhoneNumber::isValid($phone) ? PhoneNumber::parse($phone)->e164 : null;
        $user = $e164 === null ? null : User::query()->where('phone', $e164)->first();

        if ($user === null || $user->password === null || ! Hash::check($password, $user->password)) {
            throw new AuthenticationException(__('The phone number or password is incorrect.'));
        }

        return $user;
    }
}
