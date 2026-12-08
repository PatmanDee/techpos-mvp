import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';

export type SimplePagination = {
    page: number;
    last_page: number;
    total: number;
};

/**
 * Previous and next links for a list in pages, keeping the other query
 * values. Hidden when everything fits on one page.
 */
export function SimplePager({
    pagination,
    href,
}: {
    pagination: SimplePagination;
    href: (page: number) => string;
}) {
    const { t } = useTrans();

    if (pagination.last_page <= 1) {
        return null;
    }

    return (
        <nav
            className="flex items-center justify-between gap-4 text-sm"
            data-test="pager"
        >
            <span className="text-muted-foreground">
                {t('admin.pager.page', {
                    page: pagination.page,
                    last: pagination.last_page,
                })}
            </span>
            <div className="flex gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={pagination.page <= 1}
                    asChild={pagination.page > 1}
                >
                    {pagination.page > 1 ? (
                        <Link href={href(pagination.page - 1)} preserveScroll>
                            {t('admin.pager.previous')}
                        </Link>
                    ) : (
                        <span>{t('admin.pager.previous')}</span>
                    )}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={pagination.page >= pagination.last_page}
                    asChild={pagination.page < pagination.last_page}
                >
                    {pagination.page < pagination.last_page ? (
                        <Link href={href(pagination.page + 1)} preserveScroll>
                            {t('admin.pager.next')}
                        </Link>
                    ) : (
                        <span>{t('admin.pager.next')}</span>
                    )}
                </Button>
            </div>
        </nav>
    );
}
