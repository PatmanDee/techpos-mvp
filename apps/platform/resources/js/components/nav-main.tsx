import { Link } from '@inertiajs/react';
import { NavActiveMarker } from '@/components/nav-active-marker';
import { NavBadge } from '@/components/nav-badge';
import { SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useNavMatch } from '@/hooks/use-nav-match';
import type { NavItem } from '@/types';

/**
 * Top-level sidebar links outside any group (Dashboard, Settings, the
 * console). One list lights up one link: the longest match, since the
 * console's first page (/admin) is a prefix of the others.
 */
export function NavMain({ items }: { items: NavItem[] }) {
    const { current } = useNavMatch();
    const currentItem = current(items);

    return items.map((item) => {
        const active = item === currentItem;

        return (
            <SidebarMenuItem key={item.title}>
                <SidebarMenuButton
                    asChild
                    isActive={active}
                    tooltip={{ children: item.title }}
                >
                    <Link href={item.href} prefetch>
                        {item.icon && <item.icon />}
                        <span>{item.title}</span>
                        <NavBadge badge={item.badge} />
                    </Link>
                </SidebarMenuButton>
                {active && <NavActiveMarker />}
            </SidebarMenuItem>
        );
    });
}
