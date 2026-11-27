import { Link, usePage } from '@inertiajs/react';
import { Lock, TriangleAlert } from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { formatDay } from '@/lib/format';
import { plan } from '@/routes/business';

/**
 * ADR 0016: in grace, the days left before the back office becomes
 * read-only; once suspended, that it is read-only and tills have stopped
 * syncing. Nothing shows while the licence is in trial or active.
 */
export function LicenceBanner() {
    const { auth } = usePage().props;
    const { t } = useTrans();
    const { can } = usePermissions();
    const licence = auth.licence;

    if (
        licence === null ||
        (licence.status !== 'grace' && licence.status !== 'suspended')
    ) {
        return null;
    }

    const suspended = licence.status === 'suspended';

    return (
        <div className="px-4 pt-4" data-test="licence-banner">
            <Alert
                className={
                    suspended
                        ? 'border-red-300 bg-red-50 text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-100'
                        : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100'
                }
            >
                {suspended ? <Lock /> : <TriangleAlert />}
                <AlertTitle>
                    {suspended
                        ? t('backoffice.licence.banner.suspended_title')
                        : t('backoffice.licence.banner.grace_title')}
                </AlertTitle>
                <AlertDescription className="text-current">
                    <p>
                        {suspended
                            ? t('backoffice.licence.banner.suspended')
                            : t('backoffice.licence.banner.grace', {
                                  count: licence.grace_days_left ?? 0,
                                  date: licence.ends_on
                                      ? formatDay(licence.ends_on)
                                      : '',
                              })}
                    </p>
                    {can('billing.manage') && (
                        <Link
                            href={plan()}
                            className="font-medium underline underline-offset-4"
                        >
                            {t('backoffice.licence.banner.see_plan')}
                        </Link>
                    )}
                </AlertDescription>
            </Alert>
        </div>
    );
}
