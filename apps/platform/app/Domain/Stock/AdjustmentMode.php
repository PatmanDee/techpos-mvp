<?php

namespace App\Domain\Stock;

/**
 * How an adjustment line changes stock (ADR 0027): add or remove a
 * quantity, or set the count, which the server turns into the difference
 * from the level it holds. Setting is for the back office only.
 */
enum AdjustmentMode: string
{
    case Add = 'add';
    case Remove = 'remove';
    case Set = 'set';
}
