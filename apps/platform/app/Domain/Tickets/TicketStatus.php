<?php

namespace App\Domain\Tickets;

/**
 * Where an open ticket stands (TKT-03, ADR 0030), worked out by the server
 * from its versions: the first version that pays, deletes or merges it
 * closes it.
 */
enum TicketStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Deleted = 'deleted';

    /** TKT-02, ADR 0030 part 6b: its lines went into another ticket. */
    case Merged = 'merged';
}
