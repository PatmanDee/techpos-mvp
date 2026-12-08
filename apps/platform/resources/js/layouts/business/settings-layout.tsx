import { Link } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import Heading from '@/components/heading';
import { useBusinessNavigation } from '@/hooks/use-business-navigation';
import { useNavMatch } from '@/hooks/use-nav-match';
import { useTrans } from '@/hooks/use-trans';
import { cn, toUrl } from '@/lib/utils';

/** The pages that make up Settings, by Inertia component (ADR 0024). */
export const SETTINGS_PAGES = [
    'business/details',
    'business/currencies',
    'business/exchange-rates',
    'business/payment-methods/index',
    'business/payment-methods/show',
    'business/plan',
];

/**
 * Settings as one page (ADR 0024): one title, a tab for each area the
 * person may open, and the area below. The sidebar has a single Settings
 * link instead of a group.
 */
export default function SettingsLayout({ children }: PropsWithChildren) {
    const { t } = useTrans();
    const { settings } = useBusinessNavigation();
    const { current } = useNavMatch();
    const active = current(settings);

    return (
        <div className="w-full max-w-5xl px-4 py-6">
            <Heading
                trail={false}
                title={t('backoffice.nav.settings')}
                description={t('backoffice.nav.settings_description')}
            />

            <nav
                className="mb-6 flex flex-wrap gap-2"
                aria-label={t('backoffice.nav.settings')}
                data-test="settings-tabs"
            >
                {settings.map((tab) => {
                    const Icon = tab.icon;
                    const isActive = tab === active;

                    return (
                        <Link
                            key={toUrl(tab.href)}
                            href={tab.href}
                            prefetch
                            aria-current={isActive ? 'page' : undefined}
                            className={cn(
                                'inline-flex h-[2.375rem] items-center gap-2 rounded-md px-5 text-[0.9375rem] font-medium transition-colors',
                                isActive
                                    ? 'bg-primary text-primary-foreground shadow-[var(--primary-shadow)]'
                                    : 'text-foreground hover:bg-primary/8 hover:text-primary',
                            )}
                        >
                            {Icon && <Icon className="size-[1.125rem]" />}
                            {tab.title}
                        </Link>
                    );
                })}
            </nav>

            <section className="space-y-6">{children}</section>
        </div>
    );
}
