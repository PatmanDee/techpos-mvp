<?php

namespace App\Domain\Sync;

/**
 * Why an uploaded item was not applied (spec 9.3, ADR 0012). Each is a
 * client defect: the item is kept with its raw payload and logged, and the
 * device is told so it can stop retrying.
 */
enum UploadRefusal: string
{
    /** Missing or malformed fields. */
    case Invalid = 'invalid';

    /** A table devices do not upload to. */
    case UnknownTable = 'unknown_table';

    /** PATCH or DELETE on an append-only table. */
    case AppendOnly = 'append_only';

    /** A row with this id already exists. */
    case DuplicateId = 'duplicate_id';

    /** A sale line, tender or change part for a sale this business does not have. */
    case UnknownSale = 'unknown_sale';

    /** A refund line or payout for a refund this business does not have. */
    case UnknownRefund = 'unknown_refund';
}
