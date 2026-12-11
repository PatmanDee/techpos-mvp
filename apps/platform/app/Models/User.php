<?php

namespace App\Models;

use App\Domain\Identity\PhoneNumber;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * A person, identified by phone number (ADR 0005). Global, not tenant-owned:
 * access to a business is a membership (ADR 0003). Never hard-deleted,
 * because sales and the audit log refer to it.
 *
 * @property string $id UUIDv7
 * @property string $name
 * @property string|null $phone E.164; null for staff who only use a PIN on tablets (ADR 0015)
 * @property Carbon|null $phone_verified_at
 * @property string|null $email
 * @property string|null $password Null for staff who only use a PIN
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property bool $is_platform_operator ZimOrbit staff (ADR 0015); never fillable
 * @property bool $must_change_password
 * @property Carbon|null $first_password_expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'phone', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable, TwoFactorAuthenticatable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_platform_operator' => 'boolean',
            'must_change_password' => 'boolean',
            'first_password_expires_at' => 'datetime',
        ];
    }

    /**
     * A first password from an operator that was never replaced and is now
     * too old to use (ADR 0015).
     */
    public function hasExpiredFirstPassword(): bool
    {
        return $this->must_change_password
            && $this->first_password_expires_at !== null
            && $this->first_password_expires_at->isPast();
    }

    /**
     * The phone as a value, or null for staff who only use a PIN.
     */
    public function phoneNumber(): ?PhoneNumber
    {
        return $this->phone === null ? null : PhoneNumber::parse($this->phone);
    }

    public function hasVerifiedPhone(): bool
    {
        return $this->phone_verified_at !== null;
    }
}
