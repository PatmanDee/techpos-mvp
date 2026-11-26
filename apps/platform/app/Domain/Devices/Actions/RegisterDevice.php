<?php

namespace App\Domain\Devices\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Devices\Data\DeviceRegistration;
use App\Domain\Devices\DeviceAccessToken;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\OneTimeCodes\OneTimeCodePurpose;
use App\Domain\Identity\OneTimeCodes\VerifyOneTimeCode;
use App\Domain\Identity\Permission;
use App\Domain\Identity\PhoneNumber;
use App\Domain\Tenancy\Models\Business;
use App\Domain\Tenancy\Models\Counter;
use App\Domain\Tenancy\Models\Store;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * DEV-01, ADR 0005: the one time a POS device sees an account password.
 *
 * 1. Phone and password must match (failure reveals nothing more).
 * 2. A second factor: the authenticator code, a recovery code (used once),
 *    or a new-device code sent by WhatsApp/SMS.
 * 3. The person must be an active member allowed to manage devices.
 * 4. The device gets the next code (POS1, POS2...) and its own token.
 */
final readonly class RegisterDevice
{
    public function __construct(
        private TenantContext $tenant,
        private TwoFactorAuthenticationProvider $totp,
        private VerifyOneTimeCode $oneTimeCodes,
        private Audit $audit,
    ) {}

    /**
     * @return array{device: Device, token: string}
     */
    public function handle(DeviceRegistration $data): array
    {
        $user = $this->authenticate($data);
        $this->verifySecondFactor($user, $data->code);

        if (! Str::isUuid($data->businessId)) {
            throw new AuthorizationException;
        }

        $this->tenant->setBusiness($data->businessId);
        $this->tenant->setUser($user->id);

        $membership = Membership::query()->with('role')->where('user_id', $user->id)->first();

        if ($membership === null || ! $membership->can(Permission::ManageDevices)) {
            throw new AuthorizationException(__('You may not register devices for this business.'));
        }

        $store = Store::query()->whereNull('archived_at')->find($data->storeId);

        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => __('Choose a store of this business.')]);
        }

        if ($data->counterId !== null && ! Counter::query()->where('store_id', $store->id)->whereKey($data->counterId)->exists()) {
            throw ValidationException::withMessages(['counter_id' => __('Choose a counter in this store.')]);
        }

        return DB::transaction(function () use ($data, $store, $user): array {
            // Serialise numbering per business.
            Business::query()->whereKey($data->businessId)->lockForUpdate()->firstOrFail();

            $device = Device::query()->create([
                'store_id' => $store->id,
                'counter_id' => $data->counterId,
                'code' => $this->nextCode(),
                'name' => $data->name,
                'platform' => $data->platform,
                'app_version' => $data->appVersion,
                'registered_by_user_id' => $user->id,
            ]);

            $token = $device->createToken('pos-device', ['device']);
            DeviceAccessToken::query()->whereKey($token->accessToken->getKey())->update(['business_id' => $data->businessId]);

            $this->audit->record('device.registered', $device, after: [
                'code' => $device->code,
                'store_id' => $store->id,
                'platform' => $device->platform,
                'app_version' => $device->app_version,
            ]);

            return ['device' => $device->setRelation('store', $store), 'token' => $token->plainTextToken];
        });
    }

    private function authenticate(DeviceRegistration $data): User
    {
        $phone = PhoneNumber::isValid($data->phone) ? PhoneNumber::parse($data->phone)->e164 : null;
        $user = $phone === null ? null : User::query()->where('phone', $phone)->first();

        if ($user === null || $user->password === null || ! Hash::check($data->password, $user->password)) {
            throw new AuthenticationException(__('The phone number or password is incorrect.'));
        }

        return $user;
    }

    private function verifySecondFactor(User $user, string $code): void
    {
        if ($user->two_factor_confirmed_at !== null && is_string($user->two_factor_secret)) {
            $secret = decrypt($user->two_factor_secret);

            if (is_string($secret) && $this->totp->verify($secret, $code)) {
                return;
            }

            if (in_array($code, $user->recoveryCodes(), true)) {
                $user->replaceRecoveryCode($code);

                return;
            }
        }

        if ($this->oneTimeCodes->handle(PhoneNumber::parse($user->phone), OneTimeCodePurpose::NewDevice, $code)) {
            return;
        }

        throw ValidationException::withMessages(['code' => __('The code is not valid.')]);
    }

    private function nextCode(): string
    {
        $highest = 0;

        foreach (Device::query()->pluck('code')->all() as $code) {
            if (is_string($code) && preg_match('/^POS(\d+)$/D', $code, $m) === 1) {
                $highest = max($highest, (int) $m[1]);
            }
        }

        return 'POS'.($highest + 1);
    }
}
