import type { Auth } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            /** lang/<locale>/*.php groups for React (ADR 0014). */
            translations: Record<string, unknown>;
            sidebarOpen: boolean;
            /** The sidebar's count badges (ADR 0024); null where the person may not see one. */
            navCounts: {
                employees_without_pin: number | null;
                devices_not_synced: number | null;
                /** Items below zero or at their low-stock level (ADR 0027). */
                stock_attention: number | null;
                catalogue_suggestions: number | null;
            };
            [key: string]: unknown;
        };
    }
}
