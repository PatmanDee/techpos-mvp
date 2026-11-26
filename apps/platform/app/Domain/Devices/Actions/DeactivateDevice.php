<?php

namespace App\Domain\Devices\Actions;

use App\Domain\Audit\Audit;
use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Models\Membership;
use App\Domain\Identity\Permission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * DEV-02: remotely deactivates a lost or stolen device. Its tokens are
 * revoked at once. (Uploading its unsynced sales before wiping follows the
 * rules in ADR 0006, implemented with the sync endpoint in Stage 4.)
 */
final readonly class DeactivateDevice
{
    public function __construct(private Audit $audit) {}

    public function handle(Membership $actor, Device $device): Device
    {
        if (! $actor->can(Permission::ManageDevices)) {
            throw new AuthorizationException(__('You may not manage devices.'));
        }

        if (! $device->isActive()) {
            return $device;
        }

        return DB::transaction(function () use ($actor, $device): Device {
            $device->forceFill([
                'status' => Device::DEACTIVATED,
                'deactivated_at' => now(),
                'deactivated_by_user_id' => $actor->user_id,
            ])->save();

            $device->tokens()->delete();

            $this->audit->record('device.deactivated', $device, before: ['status' => Device::ACTIVE], after: ['status' => Device::DEACTIVATED]);

            return $device;
        });
    }
}
