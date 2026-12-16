<?php

namespace App\Domain\Devices\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Devices\DeviceAccessToken;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Actions\CheckPassword;
use App\Domain\Identity\Actions\CheckSecondFactor;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DEV-02, ADR 0006, ADR 0025 slice 19: lets a retired till send what it
 * still holds. The same proof as registering (phone, password, second
 * factor, and the right to manage devices) gives a token that can only
 * upload, for an hour. The device stays retired and takes no place in the
 * plan; its sales are flagged as they arrive.
 */
final readonly class RecoverDevice
{
    public const string ABILITY = 'recover';

    public const int TOKEN_MINUTES = 60;

    public function __construct(
        private TenantContext $tenant,
        private CheckPassword $checkPassword,
        private CheckSecondFactor $secondFactor,
        private Audit $audit,
    ) {}

    /**
     * @return array{token: string, expires_at: CarbonImmutable}
     */
    public function handle(string $businessId, string $deviceId, string $phone, string $password, string $code): array
    {
        $user = $this->checkPassword->handle($phone, $password);
        $this->secondFactor->handle($user, $code);

        $this->tenant->setBusiness($businessId);
        $this->tenant->setUser($user->id);

        $membership = Membership::query()->with('role')->where('user_id', $user->id)->first();

        if ($membership === null || ! $membership->can(Permission::ManageDevices)) {
            throw new AuthorizationException(__('You may not manage devices.'));
        }

        $device = Device::query()->findOrFail($deviceId);

        if ($device->isActive()) {
            throw ValidationException::withMessages(['device' => __('This till is not retired.')]);
        }

        return DB::transaction(function () use ($device, $businessId): array {
            $device->tokens()->delete();

            $expires = CarbonImmutable::now()->addMinutes(self::TOKEN_MINUTES);
            $token = $device->createToken('pos-recovery', [self::ABILITY], $expires);
            DeviceAccessToken::query()->whereKey($token->accessToken->getKey())->update(['business_id' => $businessId]);

            $this->audit->record('device.recovery_started', $device, after: ['code' => $device->code, 'expires_at' => $expires->toIso8601ZuluString()]);

            return ['token' => $token->plainTextToken, 'expires_at' => $expires];
        });
    }
}
