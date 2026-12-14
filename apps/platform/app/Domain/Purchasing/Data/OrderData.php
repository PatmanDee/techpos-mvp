<?php

namespace App\Domain\Purchasing\Data;

/**
 * An order to a supplier as the form sends it (SUP-09, ADR 0028 part 10).
 * The id is made by the form (UUIDv7), so sending it again saves nothing
 * twice.
 */
final readonly class OrderData
{
    /**
     * @param  list<OrderLineData>  $lines
     */
    public function __construct(
        public string $id,
        public string $storeId,
        public string $supplierId,
        public ?string $note,
        public array $lines,
    ) {}
}
