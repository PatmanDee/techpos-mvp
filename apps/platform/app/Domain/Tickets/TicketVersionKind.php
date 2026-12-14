<?php

namespace App\Domain\Tickets;

/**
 * What a till did to an open ticket (ADR 0030). Each is one append-only
 * version.
 */
enum TicketVersionKind: string
{
    /** TKT-01, TKT-02: the cart saved, whole. */
    case Save = 'save';

    /** A till loaded it, so other tills can say "Open on Till 2". */
    case Open = 'open';

    /** A sale paid it; the version names the sale. */
    case Paid = 'paid';

    /** Deleted, with a reason and any approver (LPV-01). */
    case Deleted = 'deleted';

    /**
     * TKT-02, ADR 0030 part 6b: its lines went into another ticket (the
     * related ticket), which saved them. Closes this one.
     */
    case Merged = 'merged';

    /**
     * TKT-02, ADR 0030 part 6b: a new ticket's first version, holding lines
     * moved out of another ticket (the related ticket).
     */
    case Split = 'split';

    public function closes(): bool
    {
        return $this === self::Paid || $this === self::Deleted || $this === self::Merged;
    }

    /** The versions that carry a cart: a save, and a split's new ticket. */
    public function hasCart(): bool
    {
        return $this === self::Save || $this === self::Split;
    }
}
