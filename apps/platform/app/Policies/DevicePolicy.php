<?php

namespace App\Policies;

use App\Domain\Devices\Models\Device;
use App\Domain\Identity\Permission;
use App\Models\User;

/** DEV-02, DEV-03: registered devices and remote deactivation. */
class DevicePolicy extends BackOfficePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, Permission::ManageDevices);
    }

    public function deactivate(User $user, Device $device): bool
    {
        return $this->allows($user, Permission::ManageDevices);
    }
}
