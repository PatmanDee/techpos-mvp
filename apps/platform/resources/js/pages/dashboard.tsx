import { Head, Link, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    ArrowLeftRight,
    Building2,
    CheckCircle2,
    ChevronRight,
    CreditCard,
    KeyRound,
    ShieldCheck,
    Smartphone,
    Store,
} from 'lucide-react';
import illustrationDark from '@/../images/sneat/cards/illustration-john-dark.png';
import illustrationLight from '@/../images/sneat/cards/illustration-john-light.png';
import chartTile from '@/../images/sneat/cards/chart-success.png';
import cardTile from '@/../images/sneat/cards/credit-card-primary.png';
import walletInfoTile from '@/../images/sneat/cards/wallet-info.png';
import walletTile from '@/../images/sneat/cards/wallet-primary.png';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useAppearance } from '@/hooks/use-appearance';
import { usePermissions } from '@/hooks/use-permissions';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import { index as currencies } from '@/routes/business/currencies';
import { edit as businessDetails } from '@/routes/business/details';
import { index as devices } from '@/routes/business/devices';
import { index as employees } from '@/routes/business/employees';
import { index as exchangeRates } from '@/routes/business/exchange-rates';
import { index as paymentMethods } from '@/routes/business/payment-methods';
import { index as shops } from '@/routes/business/shops';
import { edit as security } from '@/routes/security';
import type { RouteDefinition } from '@/wayfinder';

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

type Href = RouteDefinition<'get'>;

type Step = {
    key: string;
    done: boolean;
    href: Href | null;
    icon: LucideIcon;
    tone: string;
};

/**
 * The owner's overview, laid out like the Sneat analytics dashboard: a
 * welcome card with the next thing to do, statistic tiles, the setup
 * checklist and the business summary. Sales charts come with sales.
 */
export default function Dashboard({ business, counts, checklist }: Props) {
    const { t } = useTrans();
    const { can } = usePermissions();
    const { auth } = usePage().props;
    const { resolvedAppearance } = useAppearance();

    const steps: Step[] = [
        {
            key: 'details',
            done: checklist.details,
            href: can('settings.manage') ? businessDetails() : null,
            icon: Building2,
            tone: 'bg-primary/16 text-primary',
        },
        {
            key: 'shop',
            done: checklist.shop,
            href: can('settings.manage') ? shops() : null,
            icon: Store,
            tone: 'bg-success/16 text-success',
        },
        {
            key: 'pins',
            done: checklist.pins,
            href: can('employees.manage') ? employees() : null,
            icon: KeyRound,
            tone: 'bg-warning/16 text-warning',
        },
        {
            key: 'device',
            done: checklist.device,
            href: can('devices.manage') ? devices() : null,
            icon: Smartphone,
            tone: 'bg-info/16 text-info',
        },
        {
            key: 'two_factor',
            done: checklist.two_factor,
            href: security(),
            icon: ShieldCheck,
            tone: 'bg-destructive/16 text-destructive-foreground',
        },
        ...(checklist.rates === null
            ? []
            : [
                  {
                      key: 'rates',
                      done: checklist.rates,
                      href: can('rates.manage') ? exchangeRates() : null,
                      icon: ArrowLeftRight,
                      tone: 'bg-info/16 text-info',
                  },
              ]),
        ...(checklist.payments === null
            ? []
            : [
                  {
                      key: 'payments',
                      done: checklist.payments,
                      href: can('payments.manage') ? paymentMethods() : null,
                      icon: CreditCard,
                      tone: 'bg-primary/16 text-primary',
                  },
              ]),
    ];
    const remaining = steps.filter((step) => !step.done).length;
    const finished = steps.length - remaining;
    const next = steps.find((step) => !step.done && step.href !== null);
    const businessName = business.trading_name ?? business.name;
    const firstName = auth.user.name.split(' ')[0];

    return (
        <>
            <Head title={t('backoffice.nav.dashboard')} />

            <div className="grid flex-1 auto-rows-min gap-6 p-4 lg:grid-cols-12">
                {/* Welcome */}
                <Card className="relative overflow-hidden py-0 lg:col-span-8">
                    <div className="flex flex-col-reverse sm:flex-row">
                        <div className="flex-1 p-6 text-center sm:text-left">
                            <h1 className="text-lg font-medium text-primary">
                                {t('backoffice.dashboard.welcome.title', {
                                    name: firstName,
                                })}
                            </h1>
                            <p className="mt-3 max-w-md text-[0.9375rem] text-muted-foreground">
                                {remaining === 0
                                    ? t('backoffice.dashboard.welcome.ready', {
                                          business: businessName,
                                      })
                                    : t(
                                          'backoffice.dashboard.welcome.setting_up',
                                          {
                                              business: businessName,
                                              count: remaining,
                                          },
                                      )}
                            </p>
                            {next ? (
                                <WelcomeAction href={next.href!}>
                                    {t('backoffice.dashboard.welcome.continue')}
                                </WelcomeAction>
                            ) : (
                                can('settings.manage') && (
                                    <WelcomeAction href={shops()}>
                                        {t(
                                            'backoffice.dashboard.welcome.view_shops',
                                        )}
                                    </WelcomeAction>
                                )
                            )}
                        </div>
                        <div className="flex justify-center sm:w-64 sm:shrink-0">
                            <img
                                src={
                                    resolvedAppearance === 'dark'
                                        ? illustrationDark
                                        : illustrationLight
                                }
                                alt=""
                                className="mt-6 h-[9.375rem] sm:absolute sm:right-14 sm:-bottom-0.5 sm:mt-0 sm:h-[11.375rem]"
                            />
                        </div>
                    </div>
                </Card>

                {/* Shops and people */}
                <div className="grid grid-cols-2 gap-6 lg:col-span-4">
                    <StatTile
                        image={chartTile}
                        label={t('backoffice.dashboard.counts.shops')}
                        value={counts.shops}
                        href={can('settings.manage') ? shops() : null}
                    />
                    <StatTile
                        image={walletInfoTile}
                        label={t('backoffice.dashboard.counts.employees')}
                        value={counts.employees}
                        href={can('employees.manage') ? employees() : null}
                    />
                </div>

                {/* Setup checklist */}
                <Card className="lg:col-span-8">
                    <CardHeader>
                        <CardTitle>
                            {t('backoffice.dashboard.setup.title')}
                        </CardTitle>
                        <CardDescription>
                            {remaining === 0
                                ? t('backoffice.dashboard.setup.all_done')
                                : t('backoffice.dashboard.setup.remaining', {
                                      count: remaining,
                                  })}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <div className="space-y-2">
                            <div className="flex justify-between text-[0.8125rem] text-muted-foreground">
                                <span>
                                    {t('backoffice.dashboard.setup.progress', {
                                        done: finished,
                                        total: steps.length,
                                    })}
                                </span>
                                <span className="tabular-nums">
                                    {Math.round(
                                        (finished / steps.length) * 100,
                                    )}
                                    %
                                </span>
                            </div>
                            <div
                                className="h-2 overflow-hidden rounded-full bg-primary/16"
                                role="progressbar"
                                aria-valuemin={0}
                                aria-valuemax={steps.length}
                                aria-valuenow={finished}
                            >
                                <div
                                    className="h-full rounded-full bg-primary transition-[width]"
                                    style={{
                                        width: `${(finished / steps.length) * 100}%`,
                                    }}
                                />
                            </div>
                        </div>

                        <ul className="space-y-5">
                            {steps.map((step) => (
                                <SetupStep key={step.key} step={step} />
                            ))}
                        </ul>
                    </CardContent>
                </Card>

                <div className="space-y-6 lg:col-span-4">
                    {/* Devices and currencies */}
                    <div className="grid grid-cols-2 gap-6">
                        <StatTile
                            image={cardTile}
                            label={t('backoffice.dashboard.counts.devices')}
                            value={counts.devices}
                            href={can('devices.manage') ? devices() : null}
                        />
                        <StatTile
                            image={walletTile}
                            label={t('backoffice.dashboard.counts.currencies')}
                            value={business.currencies.length}
                            href={can('settings.manage') ? currencies() : null}
                        />
                    </div>

                    {/* Business summary */}
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('backoffice.dashboard.summary.title')}
                            </CardTitle>
                            <CardDescription>{businessName}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <dl className="space-y-4 text-[0.9375rem]">
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        {t('backoffice.dashboard.summary.vat')}
                                    </dt>
                                    <dd className="text-right font-medium">
                                        {business.vat_registered
                                            ? t(
                                                  'backoffice.dashboard.summary.vat_registered',
                                                  {
                                                      tin: business.tin ?? '',
                                                      vat:
                                                          business.vat_number ??
                                                          '',
                                                  },
                                              )
                                            : t(
                                                  'backoffice.dashboard.summary.not_vat_registered',
                                              )}
                                    </dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        {t(
                                            'backoffice.dashboard.summary.main_currency',
                                        )}
                                    </dt>
                                    <dd className="font-medium">
                                        {business.base_currency}
                                    </dd>
                                </div>
                                <div className="flex justify-between gap-4">
                                    <dt className="text-muted-foreground">
                                        {t(
                                            'backoffice.dashboard.summary.currencies',
                                        )}
                                    </dt>
                                    <dd className="flex flex-wrap justify-end gap-1">
                                        {business.currencies.map((code) => (
                                            <Badge key={code}>{code}</Badge>
                                        ))}
                                    </dd>
                                </div>
                            </dl>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

function WelcomeAction({
    href,
    children,
}: {
    href: Href;
    children: React.ReactNode;
}) {
    return (
        <Button
            asChild
            size="sm"
            variant="ghost"
            className="mt-6 bg-primary/16 text-primary hover:bg-primary hover:text-primary-foreground"
        >
            <Link href={href}>{children}</Link>
        </Button>
    );
}

/** Sneat statistic card: tinted image tile, label, figure. */
function StatTile({
    image,
    label,
    value,
    href,
}: {
    image: string;
    label: string;
    value: number;
    href: Href | null;
}) {
    const { t } = useTrans();

    return (
        <Card className="gap-4">
            <CardContent className="space-y-4">
                <img src={image} alt="" className="size-[2.625rem]" />
                <div>
                    <p className="text-[0.9375rem] text-muted-foreground">
                        {label}
                    </p>
                    <p className="text-2xl font-medium tabular-nums">{value}</p>
                </div>
                {href && (
                    <Link
                        href={href}
                        className="inline-flex items-center gap-0.5 text-[0.8125rem] font-medium text-primary hover:underline"
                    >
                        {t('backoffice.dashboard.manage')}
                        <ChevronRight className="size-3.5" />
                    </Link>
                )}
            </CardContent>
        </Card>
    );
}

/** One checklist row, like the lists on Sneat's dashboard cards. */
function SetupStep({ step }: { step: Step }) {
    const { t } = useTrans();
    const Icon = step.icon;

    return (
        <li
            className="flex items-center gap-4"
            data-test={`setup-${step.key}`}
            data-done={step.done}
        >
            <span
                className={cn(
                    'flex size-10 shrink-0 items-center justify-center rounded-md',
                    step.tone,
                )}
            >
                <Icon className="size-5" />
            </span>
            <div className="min-w-0 flex-1">
                <p className="font-medium">
                    {t(`backoffice.dashboard.setup.steps.${step.key}`)}
                </p>
                {!step.done && (
                    <p className="text-[0.8125rem] text-muted-foreground">
                        {t(`backoffice.dashboard.setup.hints.${step.key}`)}
                    </p>
                )}
            </div>
            {step.done ? (
                <Badge variant="success">
                    <CheckCircle2 />
                    {t('backoffice.dashboard.setup.done')}
                </Badge>
            ) : (
                step.href && (
                    <Button asChild size="sm" variant="outline">
                        <Link href={step.href}>
                            {t('backoffice.dashboard.setup.go')}
                        </Link>
                    </Button>
                )
            )}
        </li>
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
