import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';
import type { LicenceStatus } from '@/types/auth';

/** A client as the operator console lists it (ADR 0015, ADR 0016). */
export type ClientSummary = {
    id: string;
    name: string;
    created_at: string | null;
    owner: {
        name: string;
        phone: string | null;
        waiting_for_first_sign_in: boolean;
        two_factor: boolean;
    } | null;
    shops: number;
    devices: number;
    // The licence and basic health (ADR 0016).
    plan: string;
    status: LicenceStatus;
    ends_on: string | null;
    days_left: number | null;
    grace_days_left: number | null;
    health: {
        devices: number;
        staff: number;
        last_sync_at: string | null;
        last_seen_at: string | null;
    };
};

export function OwnerStatus({ owner }: { owner: ClientSummary['owner'] }) {
    const { t } = useTrans();

    if (owner === null) {
        return null;
    }

    if (owner.waiting_for_first_sign_in) {
        return (
            <Badge variant="outline">
                {t('admin.clients.waiting_first_sign_in')}
            </Badge>
        );
    }

    return (
        <Badge variant={owner.two_factor ? 'secondary' : 'outline'}>
            {owner.two_factor
                ? t('admin.clients.active')
                : t('admin.clients.no_two_factor')}
        </Badge>
    );
}

/** Days left in the licence, or in grace (ADR 0016). */
export function DaysLeft({ client }: { client: ClientSummary }) {
    const { t } = useTrans();

    if (client.status === 'grace') {
        return (
            <>
                {t('admin.clients.grace_days_left', {
                    count: client.grace_days_left ?? 0,
                })}
            </>
        );
    }

    if (client.status === 'suspended') {
        return null;
    }

    return (
        <>
            {client.days_left === null
                ? t('admin.clients.no_end')
                : t('admin.clients.days_left', { count: client.days_left })}
        </>
    );
}
