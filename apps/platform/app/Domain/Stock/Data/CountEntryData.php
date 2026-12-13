<?php

namespace App\Domain\Stock\Data;

/**
 * One entry on a stock count (CNT-02, ADR 0029): a scan or a typed amount
 * in base units, below zero to take back an earlier one. The id is made by
 * the page (UUIDv7), so sending it again saves nothing twice.
 */
final readonly class CountEntryData
{
    public function __construct(
        public string $id,
        public string $variantId,
        public string $quantity,
    ) {}
}
