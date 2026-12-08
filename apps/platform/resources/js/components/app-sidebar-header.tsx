import { usePage } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { UserMenuContent } from '@/components/user-menu-content';
import { useAppearance } from '@/hooks/use-appearance';
import { useInitials } from '@/hooks/use-initials';
import { useTrans } from '@/hooks/use-trans';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

/**
 * The floating top bar over the page (Sneat layout): menu toggle and
 * breadcrumbs on the left, theme switch and the user's menu on the right.
 */
export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    const { auth } = usePage().props;
    const { t } = useTrans();
    const getInitials = useInitials();
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const dark = resolvedAppearance === 'dark';
    const themeLabel = dark
        ? t('backoffice.navbar.light_mode')
        : t('backoffice.navbar.dark_mode');

    return (
        <div className="sticky top-0 z-20 bg-linear-to-b from-background via-background/80 to-transparent px-4 pt-4 pb-2 md:px-6">
            <header className="flex h-16 shrink-0 items-center gap-2 rounded-md bg-card/95 px-3 shadow-navbar backdrop-blur-sm md:px-4">
                <SidebarTrigger className="size-9 rounded-full" />
                <div className="min-w-0 flex-1 truncate">
                    <Breadcrumbs breadcrumbs={breadcrumbs} />
                </div>

                <Button
                    variant="ghost"
                    size="icon"
                    onClick={() => updateAppearance(dark ? 'light' : 'dark')}
                    aria-label={themeLabel}
                    title={themeLabel}
                >
                    {dark ? (
                        <Sun className="size-5" />
                    ) : (
                        <Moon className="size-5" />
                    )}
                </Button>

                <DropdownMenu>
                    <DropdownMenuTrigger
                        className="rounded-full outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        aria-label={t('backoffice.navbar.account')}
                        data-test="sidebar-menu-button"
                    >
                        <span className="relative block">
                            <Avatar className="size-[2.375rem]">
                                {auth.user.avatar ? (
                                    <AvatarImage
                                        src={auth.user.avatar}
                                        alt={auth.user.name}
                                    />
                                ) : null}
                                <AvatarFallback className="bg-primary/16 font-medium text-primary">
                                    {getInitials(auth.user.name)}
                                </AvatarFallback>
                            </Avatar>
                            <span className="absolute right-0 bottom-0 size-2.5 rounded-full bg-success ring-2 ring-card" />
                        </span>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent className="min-w-60" align="end">
                        <UserMenuContent user={auth.user} />
                    </DropdownMenuContent>
                </DropdownMenu>
            </header>
        </div>
    );
}
