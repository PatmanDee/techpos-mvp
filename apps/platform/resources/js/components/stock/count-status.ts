/** Where a stock count is (ADR 0029). */
export type CountStatus =
    | 'draft'
    | 'counting'
    | 'review'
    | 'posted'
    | 'cancelled';

/** The badge colour for each state of a count. */
export const STATUS_BADGE: Record<
    CountStatus,
    'secondary' | 'info' | 'warning' | 'success' | 'outline'
> = {
    draft: 'secondary',
    counting: 'info',
    review: 'warning',
    posted: 'success',
    cancelled: 'outline',
};
