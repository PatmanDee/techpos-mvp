import { usePage } from '@inertiajs/react';

/**
 * What the person may do in the current business, to show only the
 * navigation and buttons they can use. The server checks every request
 * again with policies (ADR 0014).
 */
export function usePermissions(): {
    can: (permission: string) => boolean;
    isOwner: boolean;
} {
    const { auth } = usePage().props;

    return {
        can: (permission: string) => auth.permissions.includes(permission),
        isOwner: auth.business?.is_owner ?? false,
    };
}
