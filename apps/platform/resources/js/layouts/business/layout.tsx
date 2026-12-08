import type { PropsWithChildren } from 'react';

/**
 * Back-office pages outside Settings: lists, tables and the two-column
 * product form fill the content column (ADR 0024). Settings forms stay
 * narrower in their own layout.
 */
export default function BusinessLayout({ children }: PropsWithChildren) {
    return <div className="w-full px-4 py-6">{children}</div>;
}
