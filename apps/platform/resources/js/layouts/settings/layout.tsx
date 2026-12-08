import { Link } from '@inertiajs/react';
import { LockKeyhole, Palette, UserRound } from 'lucide-react';
import type { PropsWithChildren } from 'react';
import Heading from '@/components/heading';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTrans } from '@/hooks/use-trans';
import { cn, toUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';

/**
 * Account settings (Sneat account page): pill tabs across the top, each
 * section of the page in its own card below.
 */
export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const { t } = useTrans();

    const tabs = [
        { key: 'profile', href: edit(), icon: UserRound },
        { key: 'security', href: editSecurity(), icon: LockKeyhole },
        { key: 'appearance', href: editAppearance(), icon: Palette },
    ];

    return (
        <div className="w-full max-w-4xl px-4 py-6">
            <Heading
                title={t('backoffice.account.title')}
                description={t('backoffice.account.description')}
            />

            <nav
                className="mb-6 flex flex-wrap gap-2"
                aria-label={t('backoffice.account.title')}
            >
                {tabs.map(({ key, href, icon: Icon }) => {
                    const current = isCurrentOrParentUrl(href);

                    return (
                        <Link
                            key={toUrl(href)}
                            href={href}
                            aria-current={current ? 'page' : undefined}
                            className={cn(
                                'inline-flex h-[2.375rem] items-center gap-2 rounded-md px-5 text-[0.9375rem] font-medium transition-colors',
                                current
                                    ? 'bg-primary text-primary-foreground shadow-[var(--primary-shadow)]'
                                    : 'text-foreground hover:bg-primary/8 hover:text-primary',
                            )}
                        >
                            <Icon className="size-[1.125rem]" />
                            {t(`backoffice.account.tabs.${key}`)}
                        </Link>
                    );
                })}
            </nav>

            <section className="space-y-6">{children}</section>
        </div>
    );
}
