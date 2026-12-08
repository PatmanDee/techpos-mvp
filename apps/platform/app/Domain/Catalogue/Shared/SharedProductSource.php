<?php

namespace App\Domain\Catalogue\Shared;

/**
 * Who created an entry in the shared catalogue (ADR 0023): an operator (the
 * console or its CSV upload), or businesses agreeing.
 */
enum SharedProductSource: string
{
    case Operator = 'operator';
    case Agreement = 'agreement';
}
