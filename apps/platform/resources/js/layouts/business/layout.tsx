import type { PropsWithChildren } from 'react';

/**
 * Business settings pages. The sidebar lists them (ADR 0014), so the page
 * itself carries only its content.
 */
export default function BusinessLayout({ children }: PropsWithChildren) {
    return <div className="w-full max-w-4xl px-4 py-6">{children}</div>;
}
