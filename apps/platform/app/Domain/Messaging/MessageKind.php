<?php

namespace App\Domain\Messaging;

/**
 * NOT-01: what a message to a customer is (ADR 0032 part 9). Statements,
 * reminders and the rest join as they are built.
 */
enum MessageKind: string
{
    case Receipt = 'receipt';
    case WalletBalance = 'wallet_balance';
}
