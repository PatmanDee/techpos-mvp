import { Link, usePage } from '@inertiajs/react';
import { ArrowLeftRight, ChevronsUpDown, Plus, Store } from 'lucide-react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useIsMobile } from '@/hooks/use-mobile';
import { useTrans } from '@/hooks/use-trans';
import { index as businesses } from '@/routes/businesses';
import { create as onboarding } from '@/routes/onboarding';

/**
 * The current business and its role at the top of the sidebar, with a way
 * to switch to another business or add one (ADR 0011).
 */
export function BusinessSwitcher() {
    const { auth } = usePage().props;
    const { state } = useSidebar();
    const isMobile = useIsMobile();
    const { t } = useTrans();
    const business = auth.business;

    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton
                            size="lg"
                            className="border border-sidebar-border px-2.5 group-data-[collapsible=icon]:border-0 data-[state=open]:bg-sidebar-accent"
                            data-test="business-switcher"
                        >
                            <div className="flex aspect-square size-8 items-center justify-center rounded-md bg-primary/16 text-primary">
                                <Store className="size-4" />
                            </div>
                            <div className="grid flex-1 text-left text-sm leading-tight">
                                <span className="truncate font-semibold">
                                    {business?.name ??
                                        t('backoffice.switcher.no_business')}
                                </span>
                                {business && (
                                    <span className="truncate text-xs text-muted-foreground">
                                        {business.role}
                                    </span>
                                )}
                            </div>
                            <ChevronsUpDown className="ml-auto size-4" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        className="w-(--radix-dropdown-menu-trigger-width) min-w-56 rounded-lg"
                        align="start"
                        side={
                            isMobile || state !== 'collapsed'
                                ? 'bottom'
                                : 'right'
                        }
                    >
                        <DropdownMenuLabel className="text-xs text-muted-foreground">
                            {t('backoffice.switcher.label')}
                        </DropdownMenuLabel>
                        <DropdownMenuItem asChild>
                            <Link
                                href={businesses()}
                                className="cursor-pointer"
                                data-test="switch-business"
                            >
                                <ArrowLeftRight className="mr-2" />
                                {t('backoffice.switcher.switch')}
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem asChild>
                            <Link
                                href={onboarding()}
                                className="cursor-pointer"
                            >
                                <Plus className="mr-2" />
                                {t('backoffice.switcher.add')}
                            </Link>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>
        </SidebarMenu>
    );
}
