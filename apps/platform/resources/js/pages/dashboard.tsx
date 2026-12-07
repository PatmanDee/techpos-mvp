import { Head, Link } from '@inertiajs/react';
import { CheckCircle2, Circle } from 'lucide-react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { dashboard } from '@/routes';
import { edit as businessDetails } from '@/routes/business/details';
import { index as devices } from '@/routes/business/devices';
import { index as employees } from '@/routes/business/employees';
import { index as exchangeRates } from '@/routes/business/exchange-rates';
import { index as paymentMethods } from '@/routes/business/payment-methods';
import { index as shops } from '@/routes/business/shops';
import { edit as security } from '@/routes/security';

type Props = {
    business: {
        name: string;
        trading_name: string | null;
        vat_registered: boolean;
        tin: string | null;
        vat_number: string | null;
        base_currency: string;
        currencies: string[];
    };
    counts: { shops: number; employees: number; devices: number };
    checklist: {
        details: boolean;
        shop: boolean;
        pins: boolean;
        device: boolean;
        two_factor: boolean;
        /** Null when the business sells in one currency only (CUR-02). */
        rates: boolean | null;
        /** Null when the business does not sell (ONB-09). */
        payments: boolean | null;
    };
};

export default function Dashboard({ business, counts, checklist }: Props) {
    const { t } = useTrans();
    const { can } = usePermissions();

    const steps = [
        {
            key: 'details',
            done: checklist.details,
            href: can('settings.manage') ? businessDetails() : null,
        },
        {
            key: 'shop',
            done: checklist.shop,
            href: can('settings.manage') ? shops() : null,
        },
        {
            key: 'pins',
            done: checklist.pins,
            href: can('employees.manage') ? employees() : null,
        },
        {
            key: 'device',
            done: checklist.device,
            href: can('devices.manage') ? devices() : null,
        },
        { key: 'two_factor', done: checklist.two_factor, href: security() },
        ...(checklist.rates === null
            ? []
            : [
                  {
                      key: 'rates',
                      done: checklist.rates,
                      href: can('rates.manage') ? exchangeRates() : null,
                  },
              ]),
        ...(checklist.payments === null
            ? []
            : [
                  {
                      key: 'payments',
                      done: checklist.payments,
                      href: can('payments.manage') ? paymentMethods() : null,
                  },
              ]),
    ];
    const remaining = steps.filter((step) => !step.done).length;

    return (
        <>
            <Head title={t('backoffice.nav.dashboard')} />

            <div className="flex flex-1 flex-col gap-6 p-4">
                <Heading
                    title={business.trading_name ?? business.name}
                    description={
                        business.trading_name ? business.name : undefined
                    }
                />

                <div className="grid gap-4 md:grid-cols-3">
                    {(['shops', 'employees', 'devices'] as const).map((key) => (
                        <Card key={key}>
                            <CardHeader>
                                <CardDescription>
                                    {t(`backoffice.dashboard.counts.${key}`)}
                                </CardDescription>
                                <CardTitle className="text-3xl tabular-nums">
                                    {counts[key]}
                                </CardTitle>
                            </CardHeader>
                        </Card>
                    ))}
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.dashboard.setup.title')}
                            </CardTitle>
                            <CardDescription>
                                {remaining === 0
                                    ? t('backoffice.dashboard.setup.all_done')
                                    : t(
                                          'backoffice.dashboard.setup.remaining',
                                          {
                                              count: remaining,
                                          },
                                      )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <ul className="space-y-3">
                                {steps.map((step) => {
                                    const label = t(
                                        `backoffice.dashboard.setup.steps.${step.key}`,
                                    );

                                    return (
                                        <li
                                            key={step.key}
                                            className="flex items-start gap-3"
                                            data-test={`setup-${step.key}`}
                                            data-done={step.done}
                                        >
                                            {step.done ? (
                                                <CheckCircle2 className="mt-0.5 size-5 shrink-0 text-green-600" />
                                            ) : (
                                                <Circle className="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                                            )}
                                            <div className="text-sm">
                                                {step.href && !step.done ? (
                                                    <Link
                                                        href={step.href}
                                                        className="font-medium underline underline-offset-4"
                                                    >
                                                        {label}
                                                    </Link>
                                                ) : (
                                                    <span
                                                        className={
                                                            step.done
                                                                ? 'text-muted-foreground'
                                                                : 'font-medium'
                                                        }
                                                    >
                                                        {label}
                                                    </span>
                                                )}
                                                {!step.done && (
                                                    <p className="text-muted-foreground">
                                                        {t(
                                                            `backoffice.dashboard.setup.hints.${step.key}`,
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.dashboard.summary.title')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
                                <dt className="text-muted-foreground">
                                    {t('backoffice.dashboard.summary.vat')}
                                </dt>
                                <dd>
                                    {business.vat_registered
                                        ? t(
                                              'backoffice.dashboard.summary.vat_registered',
                                              {
                                                  tin: business.tin ?? '',
                                                  vat:
                                                      business.vat_number ?? '',
                                              },
                                          )
                                        : t(
                                              'backoffice.dashboard.summary.not_vat_registered',
                                          )}
                                </dd>
                                <dt className="text-muted-foreground">
                                    {t(
                                        'backoffice.dashboard.summary.main_currency',
                                    )}
                                </dt>
                                <dd>{business.base_currency}</dd>
                                <dt className="text-muted-foreground">
                                    {t(
                                        'backoffice.dashboard.summary.currencies',
                                    )}
                                </dt>
                                <dd className="flex flex-wrap gap-1">
                                    {business.currencies.map((code) => (
                                        <Badge key={code} variant="secondary">
                                            {code}
                                        </Badge>
                                    ))}
                                </dd>
                            </dl>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [
        {
            title: 'backoffice.nav.dashboard',
            href: dashboard(),
        },
    ],
};
