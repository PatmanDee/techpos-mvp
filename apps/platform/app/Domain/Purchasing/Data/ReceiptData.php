<?php

namespace App\Domain\Purchasing\Data;

/**
 * Goods received as the form sends them (SUP-03, ADR 0028). The id is made
 * by the form (UUIDv7), so sending it again saves nothing twice. The rate
 * is units of the currency per 1 base unit; ignored for the base currency.
 * The order is the one the goods were ordered on (SUP-09), if any.
 */
final readonly class ReceiptData
{
    /**
     * @param  list<ReceiptLineData>  $lines
     */
    public function __construct(
        public string $id,
        public string $storeId,
        public ?string $supplierId,
        public ?string $supplierInvoice,
        public ?string $invoiceDate,
        public string $currency,
        public ?string $rate,
        public ?string $note,
        public array $lines,
        public ?string $purchaseOrderId = null,
    ) {}
}
