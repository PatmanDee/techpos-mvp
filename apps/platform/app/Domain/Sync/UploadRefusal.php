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

    /**
     * A stock adjustment line without its adjustment in the same upload: a
     * till writes both in one transaction (ADR 0027 part 8).
     */
    case UnknownAdjustment = 'unknown_adjustment';

    /**
     * A stock count entry for a count this business does not have: a till
     * only counts in counts the server sent it, and an entry cannot be
     * stored without its count (ADR 0029 part 4b).
     */
    case UnknownCount = 'unknown_count';

    /**
     * A version of an open ticket this business does not have: a till
     * uploads the ticket with its first version (ADR 0030).
     */
    case UnknownTicket = 'unknown_ticket';

    /**
     * A consent for a customer this business does not have: a till uploads
     * the customer first (ADR 0031).
     */
    case UnknownCustomer = 'unknown_customer';

    /**
     * A note or coin for a shift count this business does not have: a till
     * uploads the count with its lines (ADR 0034).
     */
    case UnknownShiftCount = 'unknown_shift_count';
}
