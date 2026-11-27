<?php

namespace App\Domain\Licensing;

/**
 * What a plan limits (ADR 0016). Only active things count: shops not
 * archived, devices not deactivated, people not deactivated (the owner
 * included).
 */
enum Limit: string
{
    case Shops = 'shops';
    case Devices = 'devices';
    case Staff = 'staff';

    /**
     * The plans column holding the maximum.
     */
    public function column(): string
    {
        return 'max_'.$this->value;
    }
}
