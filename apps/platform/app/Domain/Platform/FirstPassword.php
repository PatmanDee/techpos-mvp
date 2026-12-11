<?php

namespace App\Domain\Platform;

use App\Models\User;

/**
 * The password an operator gives a new client (ADR 0015): the fixed prefix
 * and 4 random digits, e.g. @ZimOrbit#5821. Random, not taken from the phone
 * number, which is public. It must be replaced at first sign-in and expires
 * after a few days.
 */
final class FirstPassword
{
    public static function generate(): string
    {
        return config()->string('pos.first_password.prefix').str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Gives the person a new first password and returns it, once.
     */
    public static function issueTo(User $user): string
    {
        $password = self::generate();

        $user->forceFill([
            'password' => $password,
            'must_change_password' => true,
            'first_password_expires_at' => now()->addDays(config()->integer('pos.first_password.valid_days')),
        ])->save();

        return $password;
    }
}
