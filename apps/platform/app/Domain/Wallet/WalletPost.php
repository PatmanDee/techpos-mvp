<?php

namespace App\Domain\Wallet;

use Brick\Money\Money;
use Carbon\CarbonInterface;

/**
 * One wallet entry to write (ADR 0032): a credit above zero, a debit below.
 */
final readonly class WalletPost
{
    public function __construct(
        public string $customerId,
        public Money $amount,
        public WalletEntryKind $kind,
        public string $sourceType,
        public string $sourceId,
        public string $sourceLineId,
        public CarbonInterface $occurredAt,
        public ?string $storeId = null,
        public ?string $deviceId = null,
        public ?string $membershipId = null,
        public ?string $note = null,
    ) {}
}
