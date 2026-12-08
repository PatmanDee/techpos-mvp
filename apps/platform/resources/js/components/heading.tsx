import { Link } from '@inertiajs/react';
import { Fragment } from 'react';
import { useBreadcrumbs } from '@/hooks/use-breadcrumbs';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTrans } from '@/hooks/use-trans';

/**
 * A page or section title. A page title (the default variant) is also the
 * breadcrumb line, as in Sneat: the page's breadcrumbs that lead to another
 * page come first, muted, as links ("Products / New product"). Pass
 * `trail={false}` where the page shows its place another way (Settings tabs).
 */
export default function Heading({
    title,
    description,
    variant = 'default',
    trail = true,
}: {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
    trail?: boolean;
}) {
    const { t } = useTrans();
    const { isCurrentUrl } = useCurrentUrl();
    const crumbs = useBreadcrumbs().filter(
        (crumb) => !isCurrentUrl(crumb.href) && t(crumb.title) !== title,
    );
    const parents = variant === 'default' && trail ? crumbs : [];

    return (
        <header className={variant === 'small' ? '' : 'mb-6 space-y-1'}>
            <h2
                className={
                    variant === 'small'
                        ? 'mb-0.5 text-lg font-medium'
                        : 'text-2xl font-medium'
                }
            >
                {parents.map((crumb, index) => (
                    <Fragment key={index}>
                        <Link
                            href={crumb.href}
                            className="font-normal text-muted-foreground transition-colors hover:text-primary"
                        >
                            {t(crumb.title)}
                        </Link>
                        <span
                            aria-hidden="true"
                            className="mx-2 font-normal text-muted-foreground/60"
                        >
                            /
                        </span>
                    </Fragment>
                ))}
                {title}
            </h2>
            {description && (
                <p className="text-[0.9375rem] text-muted-foreground">
                    {description}
                </p>
            )}
        </header>
    );
}
