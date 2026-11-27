<?php

namespace App\Domain\Licensing;

/**
 * Worked out from the licence dates on every request (ADR 0016), so no job
 * is needed to change it: trial or active until the end date, grace for
 * the grace days after it, then suspended. An operator can also suspend at
 * once.
 */
enum LicenceStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Grace = 'grace';
    case Suspended = 'suspended';
}
