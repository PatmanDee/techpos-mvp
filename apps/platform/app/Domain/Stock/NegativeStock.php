<?php

namespace App\Domain\Stock;

/**
 * POS-09, ADR 0027 part 8: what the till does when a sale would take an
 * item below zero, as the owner chose. The till enforces it before Charge;
 * the server never refuses a completed sale, and in block mode flags one
 * that took stock below zero.
 */
enum NegativeStock: string
{
    case Allow = 'allow';
    case Warn = 'warn';
    case Block = 'block';
}
