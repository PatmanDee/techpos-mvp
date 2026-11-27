import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import type { LicenceStatus } from '@/types/auth';

const colours: Record<LicenceStatus, string> = {
    trial: 'border-sky-300 bg-sky-50 text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100',
    active: 'border-green-300 bg-green-50 text-green-900 dark:border-green-800 dark:bg-green-950 dark:text-green-100',
    grace: 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100',
    suspended:
        'border-red-300 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100',
};

/**
 * A licence status (ADR 0016), labelled from the console's or the back
 * office's strings.
 */
export function LicenceStatusBadge({
    status,
    group,
}: {
    status: LicenceStatus;
    group: 'admin' | 'backoffice';
}) {
    const { t } = useTrans();

    return (
        <Badge
            variant="outline"
            className={cn(colours[status])}
            data-test="licence-status"
            data-status={status}
        >
            {group === 'admin'
                ? t(`admin.status.${status}`)
                : t(`backoffice.licence.status.${status}`)}
        </Badge>
    );
}
