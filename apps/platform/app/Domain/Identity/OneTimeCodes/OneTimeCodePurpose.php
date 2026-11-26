<?php

namespace App\Domain\Identity\OneTimeCodes;

/**
 * The only reasons a one-time code is sent (ADR 0005).
 */
enum OneTimeCodePurpose: string
{
    case SignUp = 'sign_up';
    case PasswordReset = 'password_reset';
    case NewDevice = 'new_device';
}
