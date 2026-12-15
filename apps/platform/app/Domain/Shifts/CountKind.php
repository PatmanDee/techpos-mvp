<?php

namespace App\Domain\Shifts;

/**
 * What a count is for (SHF-01, SHF-04, SHF-05, ADR 0034). A close, from
 * the till or from the back office, ends the shift.
 */
enum CountKind: string
{
    /** SHF-01: the opening float. */
    case Open = 'open';
    /** SHF-04: a count during the shift; it changes nothing. */
    case Mid = 'mid';
    /** SHF-05: the blind closing count. */
    case Close = 'close';
    /** ADR 0034: closed from the back office with no count, for a till that is lost or broken. */
    case OfficeClose = 'office_close';

    public function closes(): bool
    {
        return $this === self::Close || $this === self::OfficeClose;
    }
}
