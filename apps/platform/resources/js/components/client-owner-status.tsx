import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';

/** A client as the operator console lists it (ADR 0015). */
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
