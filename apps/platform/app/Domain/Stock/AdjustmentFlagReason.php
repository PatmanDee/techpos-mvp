<?php

namespace App\Domain\Stock;

/**
 * What the server found about an adjustment a till uploaded (ADR 0027 part
 * 8, ADR 0006). The adjustment is kept as the till made it; a flag is for
 * the owner. Lines that name an item the business cannot stock move
 * nothing; every other line moves stock as sent, because the goods moved.
 */
enum AdjustmentFlagReason: string
{
    /** The item was archived after the till last synced. Stock moves. */
    case ArchivedItem = 'archived_item';

    /** The item is not one of the business's. Nothing moves. */
    case UnknownItem = 'unknown_item';

    /** The item does not keep stock (a service). Nothing moves. */
    case NotTracked = 'not_tracked';

    /** Zero, or a fraction of an item sold each. Zero moves nothing. */
    case InvalidQuantity = 'invalid_quantity';

    /** The reason does not go that way, e.g. "damaged" adding stock. */
    case ReasonMismatch = 'reason_mismatch';

    /** "Other" without a note. */
    case NoteMissing = 'note_missing';

    /** The till's shop has been archived. */
    case ShopArchived = 'shop_archived';

    /** The person named by the till is not a member of the business. */
    case UnknownPerson = 'unknown_person';

    /**
     * The person may not adjust stock, and nobody who may adjust stock and
     * give approvals approved it (EMP-05).
     */
    case ApprovalMissing = 'approval_missing';

    public function label(): string
    {
        return match ($this) {
            self::ArchivedItem => __('The item was archived before this arrived.'),
            self::UnknownItem => __('The item is not one of your products. No stock moved.'),
            self::NotTracked => __('The item does not keep stock. No stock moved.'),
            self::InvalidQuantity => __('The quantity is zero, or a fraction of an item sold each.'),
            self::ReasonMismatch => __('The reason does not match the direction (for example, damaged stock added).'),
            self::NoteMissing => __('"Other" was chosen without a note.'),
            self::ShopArchived => __('The till\'s shop is archived.'),
            self::UnknownPerson => __('The person who adjusted is not one of your staff.'),
            self::ApprovalMissing => __('Made without stock rights or a manager\'s approval.'),
        };
    }
}
