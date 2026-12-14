<?php

namespace App\Domain\Credit;

use Brick\Money\Money;
use Carbon\CarbonInterface;

/**
 * One account entry to write (ADR 0033): above zero adds to what is owed,
 * below zero takes away. `amount` is in the account currency; `original`
 * is what was paid or charged, with both rates when it was converted.
 */
final readonly class AccountPost
{
    public function __construct(
        public string $customerId,
        public Money $amount,
        public Money $original,
        public AccountEntryKind $kind,
        public string $sourceType,
        public string $sourceId,
        public string $sourceLineId,
        public CarbonInterface $occurredAt,
        public ?CarbonInterface $dueAt = null,
        public ?string $originalRate = null,
        public ?string $accountRate = null,
        public ?string $storeId = null,
        public ?string $deviceId = null,
        public ?string $membershipId = null,
        public ?string $approvedBy = null,
        public ?string $note = null,
    ) {}
}
