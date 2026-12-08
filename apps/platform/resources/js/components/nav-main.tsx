import { Link } from '@inertiajs/react';
import { NavActiveMarker } from '@/components/nav-active-marker';
import { SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useNavMatch } from '@/hooks/use-nav-match';
import type { NavItem } from '@/types';

/** Top-level sidebar links that sit outside any group (Dashboard, Settings). */
export function NavMain({ items }: { items: NavItem[] }) {
    const { matches } = useNavMatch();

    return items.map((item) => {
        const active = matches(item);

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
                    </Link>
                </SidebarMenuButton>
                {active && <NavActiveMarker />}
            </SidebarMenuItem>
        );
    });
}
