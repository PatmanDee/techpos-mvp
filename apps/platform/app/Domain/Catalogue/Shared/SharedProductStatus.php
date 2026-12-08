<?php

namespace App\Domain\Catalogue\Shared;

/**
 * An entry in the shared catalogue (ADR 0023): published entries prefill
 * the product form; a rejected barcode is never published by agreement.
 */
enum SharedProductStatus: string
{
    case Published = 'published';
    case Rejected = 'rejected';
}
