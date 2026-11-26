<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Identity\Pins\PinHasher;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Confirms who is acting on a registered device for a sensitive server-side
 * action (e.g. deactivating a device), by checking their PIN on the server.
 * Failures are audited (ADR 0005) and limited to 5 a minute per device and
 * person; the device enforces its own escalating lockout as well.
 */
final readonly class VerifyActingPin
{
    public const int MAX_ATTEMPTS_PER_MINUTE = 5;

    public function __construct(
        private PinHasher $hasher,
        private Audit $audit,
        private TenantContext $tenant,
    ) {}

    public function handle(string $membershipId, string $pin, Permission $required): Membership
    {
        $membership = Membership::query()->with('role')->find($membershipId);

        if ($membership === null) {
            throw new AuthorizationException(__('PIN not accepted.'));
        }

        $deviceId = Context::get('device_id');
        $key = 'acting-pin:'.(is_string($deviceId) ? $deviceId : 'none').':'.$membership->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS_PER_MINUTE)) {
            throw new TooManyRequestsHttpException(RateLimiter::availableIn($key), __('Too many PIN attempts.'));
        }

        if ($membership->pin_hash === null || ! $this->hasher->verify($pin, $membership->pin_hash)) {
            RateLimiter::hit($key, 60);
            $this->audit->record('pin.failed', $membership);

            throw new AuthorizationException(__('PIN not accepted.'));
        }

        RateLimiter::clear($key);

        if (! $membership->can($required)) {
            throw new AuthorizationException(__('You are not allowed to do this.'));
        }

        $this->tenant->setUser($membership->user_id);

        return $membership;
    }
}
