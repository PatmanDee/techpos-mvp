<?php

namespace App\Domain\Customers;

/**
 * CUS-02, ADR 0031: where a consent was recorded. An erasure (CUS-05)
 * withdraws every purpose.
 */
enum ConsentSource: string
{
    case Till = 'till';
    case BackOffice = 'backoffice';
    case Erasure = 'erasure';
}
