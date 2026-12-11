import { Head } from '@inertiajs/react';
import { CheckCircle2, Circle } from 'lucide-react';
import Heading from '@/components/heading';
import { LicenceStatusBadge } from '@/components/licence-status-badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';
import { formatDay } from '@/lib/format';
import { plan as planRoute } from '@/routes/business';
import type { LicenceStatus } from '@/types/auth';

type Usage = { used: number; max: number | null };

type Props = {
    plan: { name: string; price: string };
    modules: { key: string; included: boolean }[];
    usage: { shops: Usage; devices: Usage; staff: Usage };
    licence: {
        starts_on: string;
        ends_on: string | null;
        grace_days: number;
        grace_ends_on: string | null;
        is_trial: boolean;
        status: LicenceStatus;
        days_left: number | null;
        grace_days_left: number | null;
    };
};

/**
 * ADR 0016: the business's plan and licence, read-only. Only ZimOrbit
 * changes them, from the operator console.
 */
export default function Plan({ plan, modules, usage, licence }: Props) {
    const { t } = useTrans();

    const used = (item: Usage): string =>
        item.max === null
            ? t('backoffice.plan.used_no_limit', { used: item.used })
            : t('backoffice.plan.used', { used: item.used, max: item.max });

    return (
        <>
            <Head title={t('backoffice.plan.title')} />

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('backoffice.plan.title')}
                    description={t('backoffice.plan.description')}
                />

                <div className="grid gap-4 md:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardDescription>
                                {t('backoffice.plan.title')}
                            </CardDescription>
                            <CardTitle className="text-2xl">
                                {plan.name}
                            </CardTitle>
                            <CardDescription>
                                {t('backoffice.plan.price', {
                                    price: plan.price,
                                })}
                            </CardDescription>
                        </CardHeader>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardDescription>
                                {t('backoffice.plan.status')}
                            </CardDescription>
                            <CardTitle className="flex items-center gap-2">
                                <LicenceStatusBadge
                                    status={licence.status}
                                    group="backoffice"
                                />
                            </CardTitle>
                            <CardDescription data-test="licence-days">
                                {licence.status === 'grace'
                                    ? t('backoffice.plan.grace_days_left', {
                                          count: licence.grace_days_left ?? 0,
                                      })
                                    : licence.days_left !== null &&
                                        licence.status !== 'suspended'
                                      ? t('backoffice.plan.days_left', {
                                            count: licence.days_left,
                                        })
                                      : null}
                            </CardDescription>
                        </CardHeader>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('backoffice.plan.licence')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
                            <dt className="text-muted-foreground">
                                {t('backoffice.plan.starts_on')}
                            </dt>
                            <dd>{formatDay(licence.starts_on)}</dd>
                            <dt className="text-muted-foreground">
                                {t('backoffice.plan.ends_on')}
                            </dt>
                            <dd>
                                {licence.ends_on
                                    ? formatDay(licence.ends_on)
                                    : t('backoffice.plan.no_end')}
                            </dd>
                            <dt className="text-muted-foreground">
                                {t('backoffice.plan.grace_label')}
                            </dt>
                            <dd>
                                {t('backoffice.plan.grace', {
                                    count: licence.grace_days,
                                })}
                            </dd>
                        </dl>
                    </CardContent>
                </Card>

                <div className="grid gap-4 md:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.plan.modules')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="space-y-3 text-sm">
                                {modules.map((module) => (
                                    <li
                                        key={module.key}
                                        className="flex items-start gap-3"
                                        data-test={`module-${module.key}`}
                                        data-included={module.included}
                                    >
                                        {module.included ? (
                                            <CheckCircle2 className="mt-0.5 size-5 shrink-0 text-green-600" />
                                        ) : (
                                            <Circle className="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                                        )}
                                        <span
                                            className={
                                                module.included
                                                    ? ''
                                                    : 'text-muted-foreground'
                                            }
                                        >
                                            {t(
                                                `backoffice.plan.module_names.${module.key}`,
                                            )}
                                            <span className="sr-only">
                                                {module.included
                                                    ? t(
                                                          'backoffice.plan.included',
                                                      )
                                                    : t(
                                                          'backoffice.plan.not_included',
                                                      )}
                                            </span>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>{t('backoffice.plan.limits')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
                                {(['shops', 'devices', 'staff'] as const).map(
                                    (key) => (
                                        <div key={key} className="contents">
                                            <dt className="text-muted-foreground">
                                                {t(`backoffice.plan.${key}`)}
                                            </dt>
                                            <dd className="tabular-nums">
                                                {used(usage[key])}
                                            </dd>
                                        </div>
                                    ),
                                )}
                            </dl>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

Plan.layout = {
    breadcrumbs: [{ title: 'backoffice.plan.title', href: planRoute() }],
};
