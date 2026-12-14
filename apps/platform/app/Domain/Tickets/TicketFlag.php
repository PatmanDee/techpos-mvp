<?php

namespace App\Domain\Tickets;

/**
 * Why a ticket version was flagged (ADR 0030, ADR 0006). The version is
 * stored regardless; the flag is set on insert and never changed.
 */
enum TicketFlag: string
{
    /**
     * The ticket was already paid or deleted when this version arrived:
     * another till closed it first, or this one was offline. A sale that
     * pays it stands, flagged with the same reason.
     */
    case Closed = 'ticket_closed';

    /** Another save was made from the same version, on another till or earlier. */
    case TwoTills = 'ticket_two_tills';

    /**
     * A deletion that needed a reason and someone who may void (the person
     * or an approver), and had neither (EMP-05).
     */
    case ApprovalMissing = 'ticket_approval_missing';

    /**
     * TKT-02, ADR 0030 part 6b: a merge made from an older save of the
     * ticket than the newest one: lines another till added since may not
     * be on the ticket it went into. The merge still stands.
     */
    case MergeStale = 'ticket_merge_stale';
}
