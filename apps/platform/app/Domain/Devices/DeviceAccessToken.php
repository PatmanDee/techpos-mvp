<?php

namespace App\Domain\Devices;

use App\Domain\Tenancy\TenantContext;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sanctum token that carries the business of the device it belongs to.
 *
 * The device row is tenant data, hidden by the business scope and by
 * row-level security until the business is known. Finding the token sets
 * the business context, so the device can then be loaded (ADR 0003).
 *
 * @property string|null $business_id
 */
class DeviceAccessToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    /**
     * @param  string  $token
     */
    public static function findToken($token): ?static
    {
        $found = parent::findToken($token);

        if ($found !== null && is_string($found->business_id)) {
            app(TenantContext::class)->setBusiness($found->business_id);
        }

        return $found;
    }
}
