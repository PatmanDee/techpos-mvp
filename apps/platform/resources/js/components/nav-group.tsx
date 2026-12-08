import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState } from 'react';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { NavActiveMarker } from '@/components/nav-active-marker';
import { NavBadge } from '@/components/nav-badge';
import { useNavMatch } from '@/hooks/use-nav-match';
import { cn } from '@/lib/utils';
import type { NavItem } from '@/types';

/**
 * A sidebar section that folds into one row (Sneat nav group), so the
 * sidebar stays short. It opens by itself when one of its pages is current.
 */
export function NavGroup({
    title,
    icon: Icon,
    items,
    test,
}: {
    title: string;
    icon: LucideIcon;
    items: NavItem[];
    test?: string;
}) {
    const { current } = useNavMatch();
    const { state, isMobile, peek, setOpen: setSidebarOpen } = useSidebar();
    const currentItem = current(items);
    const hasCurrent = currentItem !== null;
    const [open, setOpen] = useState(hasCurrent);
    const [hadCurrent, setHadCurrent] = useState(hasCurrent);

    // The layout persists between visits: open the group when navigation
    // lands on one of its pages, without closing groups the person opened.
    if (hasCurrent !== hadCurrent) {
        setHadCurrent(hasCurrent);

        if (hasCurrent) {
            setOpen(true);
        }
    }

    // On the icon rail (not while it peeks), clicking widens the sidebar.
    const iconsOnly = state === 'collapsed' && !isMobile && !peek;

    // The group row shows its items' counts added up, so a folded group
    // still says something needs a look.
    const badges = items.flatMap((item) => (item.badge ? [item.badge] : []));
    const total = badges.reduce((sum, badge) => sum + badge.count, 0);
    const groupBadge =
        total > 0
            ? { count: total, label: badges.map((b) => b.label).join('; ') }
            : null;

    return (
        <Collapsible
            asChild
            open={open}
            onOpenChange={setOpen}
            className="group/collapsible"
        >
            <SidebarMenuItem>
                <CollapsibleTrigger asChild>
                    <SidebarMenuButton
                        tooltip={{ children: title }}
                        isActive={hasCurrent && iconsOnly}
                        className={cn(hasCurrent && 'font-medium')}
                        data-test={test}
                        onClick={(event) => {
                            // With only icons showing, widen the sidebar
                            // and show the group instead of toggling it.
                            if (iconsOnly) {
                                event.preventDefault();
                                setSidebarOpen(true);
                                setOpen(true);
                            }
                        }}
                    >
                        <Icon />
                        <span>{title}</span>
                        {!open && <NavBadge badge={groupBadge} />}
                        <ChevronRight
                            className={cn(
                                'size-4! transition-transform duration-200 group-data-[collapsible=icon]:hidden group-data-[state=open]/collapsible:rotate-90',
                                // A badge already pushes the chevron right.
                                !(groupBadge && !open) && 'ml-auto',
                            )}
                        />
                    </SidebarMenuButton>
                </CollapsibleTrigger>
                <CollapsibleContent className="overflow-hidden data-[state=closed]:animate-collapsible-up data-[state=open]:animate-collapsible-down">
                    <SidebarMenuSub className="mx-0 translate-x-0 gap-1 border-0 px-0 pt-1">
                        {items.map((item) => {
                            const current = item === currentItem;

                            return (
                                <SidebarMenuSubItem key={item.title}>
                                    <SidebarMenuSubButton
                                        asChild
                                        isActive={current}
                                        className="h-[2.375rem] translate-x-0 gap-4 pl-[1.375rem] text-[0.9375rem] data-[active=true]:bg-primary/16 data-[active=true]:font-medium data-[active=true]:text-primary"
                                    >
                                        <Link href={item.href} prefetch>
                                            <span
                                                aria-hidden="true"
                                                className={cn(
                                                    'size-1.5 shrink-0 rounded-full border-[1.5px] border-current',
                                                    current
                                                        ? 'bg-current ring-3 ring-primary/20'
                                                        : 'opacity-60',
                                                )}
                                            />
                                            <span>{item.title}</span>
                                            <NavBadge badge={item.badge} />
                                        </Link>
                                    </SidebarMenuSubButton>
                                </SidebarMenuSubItem>
                            );
                        })}
                    </SidebarMenuSub>
                </CollapsibleContent>
                {hasCurrent && <NavActiveMarker />}
            </SidebarMenuItem>
        </Collapsible>
    );
}
