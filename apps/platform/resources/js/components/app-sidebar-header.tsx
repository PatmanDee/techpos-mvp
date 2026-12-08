import { usePage } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';
import { NavbarSearch } from '@/components/navbar-search';
import { NotificationsBell } from '@/components/notifications-bell';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { UserAvatar } from '@/components/user-avatar';
import { UserMenuContent } from '@/components/user-menu-content';
import { useAppearance } from '@/hooks/use-appearance';
import { useTrans } from '@/hooks/use-trans';

/**
 * The floating top bar over the page (Sneat layout), in the same centred
 * column as the page: the menu toggle and search (Ctrl+/) on the left; the
 * theme switch, the notifications bell and the user's menu on the right.
 * Page titles carry the breadcrumbs (ADR 0024).
 */
export function AppSidebarHeader() {
    const { auth } = usePage().props;
    const { t } = useTrans();
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const dark = resolvedAppearance === 'dark';
    const themeLabel = dark
        ? t('backoffice.navbar.light_mode')
        : t('backoffice.navbar.dark_mode');

    return (
        <div className="sticky top-0 z-20 bg-linear-to-b from-background via-background/80 to-transparent pt-4 pb-2">
            <div className="mx-auto w-full max-w-[1440px] px-4 md:px-6">
                <header className="flex h-16 shrink-0 items-center gap-2 rounded-md bg-card/95 px-3 shadow-navbar backdrop-blur-sm md:px-4">
                    <SidebarTrigger className="size-9 rounded-full" />
                    <NavbarSearch />
                    <div className="flex-1" />

                    <Button
                        variant="ghost"
                        size="icon"
                        onClick={() =>
                            updateAppearance(dark ? 'light' : 'dark')
                        }
                        aria-label={themeLabel}
                        title={themeLabel}
                    >
                        {dark ? (
                            <Sun className="size-5" />
                        ) : (
                            <Moon className="size-5" />
                        )}
                    </Button>

                    <NotificationsBell />

                    <DropdownMenu>
                        <DropdownMenuTrigger
                            className="rounded-full outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            aria-label={t('backoffice.navbar.account')}
                            data-test="sidebar-menu-button"
                        >
                            <span className="relative block">
                                <UserAvatar user={auth.user} />
                                <span className="absolute right-0 bottom-0 size-2.5 rounded-full bg-success ring-2 ring-card" />
                            </span>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent className="min-w-60" align="end">
                            <UserMenuContent user={auth.user} />
                        </DropdownMenuContent>
                    </DropdownMenu>
                </header>
            </div>
        </div>
    );
}
