<?php

namespace App\Domain\Licensing;

/**
 * Why a licence version was written (ADR 0016). Each is a new row; an old
 * version is never changed.
 */
enum LicenceChange: string
{
    case Started = 'started';
    case PlanChanged = 'plan_changed';
    case AddOnsChanged = 'add_ons_changed';
    case Renewed = 'renewed';
    case Suspended = 'suspended';
    case Reactivated = 'reactivated';
}
