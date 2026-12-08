import { Link, usePage } from '@inertiajs/react';
import { Bell, CircleAlert, FileUp, Info, TriangleAlert } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { formatMoment } from '@/lib/format';
import { cn } from '@/lib/utils';
import { notifications as notificationsRoute } from '@/routes/business';

type Notice = {
    key: string;
    tone: 'danger' | 'warning' | 'info';
    title: string;
    body: string;
    href: string | null;
    at: string | null;
};

const TONES: Record<Notice['tone'], string> = {
    danger: 'bg-destructive/16 text-destructive',
    warning: 'bg-warning/16 text-warning',
    info: 'bg-info/16 text-info',
};

/**
 * ADR 0024: the navbar bell. Notices are what needs attention now (licence,
 * tills not synced, imports waiting), worked out by the server when asked:
 * on the first page and each time the bell opens. There is nothing to mark
 * read; a notice goes when its cause does.
 */
export function NotificationsBell() {
    const { t } = useTrans();
    const { auth } = usePage().props;
    const [notices, setNotices] = useState<Notice[] | null>(null);

    const load = useCallback((): void => {
        fetch(notificationsRoute.url(), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then((response) =>
                response.ok ? response.json() : { notices: [] },
            )
            .then((body: { notices?: Notice[] }) =>
                setNotices(body.notices ?? []),
            )
            .catch(() => setNotices([]));
    }, []);

    const businessId = auth.business?.id ?? null;

    useEffect(() => {
        if (businessId !== null) {
            load();
        }
    }, [businessId, load]);

    if (businessId === null) {
        return null;
    }

    const count = notices?.length ?? 0;
    const urgent = notices?.some((notice) => notice.tone !== 'info') ?? false;

    return (
        <DropdownMenu
            onOpenChange={(open) => {
                if (open) {
                    load();
                }
            }}
        >
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    className="relative"
                    aria-label={
                        count > 0
                            ? t('backoffice.navbar.notifications_count', {
                                  count,
                              })
                            : t('backoffice.navbar.notifications')
                    }
                    data-test="notifications"
                >
                    <Bell className="size-5" />
                    {count > 0 && (
                        <span
                            aria-hidden="true"
                            className={cn(
                                'absolute top-0.5 right-0.5 flex h-4 min-w-4 items-center justify-center rounded-full px-1 text-[0.625rem] font-semibold text-white ring-2 ring-card',
                                urgent ? 'bg-destructive' : 'bg-primary',
                            )}
                        >
                            {count}
                        </span>
                    )}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-[22rem] p-0">
                <div className="flex items-center justify-between border-b px-4 py-3">
                    <span className="font-medium">
                        {t('backoffice.navbar.notifications')}
                    </span>
                    {count > 0 && (
                        <Badge>
                            {t('backoffice.navbar.notifications_new', {
                                count,
                            })}
                        </Badge>
                    )}
                </div>
                {notices === null ? (
                    <div className="flex justify-center py-8">
                        <Spinner className="text-muted-foreground" />
                    </div>
                ) : notices.length === 0 ? (
                    <p className="px-4 py-8 text-center text-[0.9375rem] text-muted-foreground">
                        {t('backoffice.navbar.no_notifications')}
                    </p>
                ) : (
                    <div className="max-h-96 overflow-y-auto p-1.5">
                        {notices.map((notice) => (
                            <NoticeItem key={notice.key} notice={notice} />
                        ))}
                    </div>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function NoticeItem({ notice }: { notice: Notice }) {
    const Icon = notice.key.startsWith('import-')
        ? FileUp
        : notice.tone === 'danger'
          ? CircleAlert
          : notice.tone === 'warning'
            ? TriangleAlert
            : Info;

    const content = (
        <>
            <span
                aria-hidden="true"
                className={cn(
                    'flex size-[2.375rem] shrink-0 items-center justify-center rounded-full',
                    TONES[notice.tone],
                )}
            >
                <Icon className="size-5" />
            </span>
            <span className="min-w-0 flex-1 space-y-0.5">
                <span className="block font-medium text-foreground">
                    {notice.title}
                </span>
                <span className="block text-[0.8125rem] whitespace-normal text-muted-foreground">
                    {notice.body}
                </span>
                {notice.at && (
                    <span className="block text-[0.75rem] text-muted-foreground">
                        {formatMoment(notice.at)}
                    </span>
                )}
            </span>
        </>
    );

    const className = 'items-start gap-3 px-2.5 py-2.5';

    return notice.href ? (
        <DropdownMenuItem asChild className={className}>
            <Link href={notice.href} data-test={`notice-${notice.key}`}>
                {content}
            </Link>
        </DropdownMenuItem>
    ) : (
        <DropdownMenuItem
            className={className}
            data-test={`notice-${notice.key}`}
        >
            {content}
        </DropdownMenuItem>
    );
}
