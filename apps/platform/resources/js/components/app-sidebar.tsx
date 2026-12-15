import { Link, usePage } from '@inertiajs/react';
import {
    Boxes,
    ChartColumn,
    Receipt,
    Store,
    UserRound,
    Users,
    Warehouse,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import AppLogoIcon from '@/components/app-logo-icon';
import { BusinessSwitcher } from '@/components/business-switcher';
import { NavGroup } from '@/components/nav-group';
import { NavMain } from '@/components/nav-main';
import {
    Sidebar,
    SidebarContent,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
} from '@/components/ui/sidebar';
import { useBusinessNavigation } from '@/hooks/use-business-navigation';
import { useConsoleNavigation } from '@/hooks/use-console-navigation';
import { useTrans } from '@/hooks/use-trans';
import { home } from '@/routes';

/** A sidebar section heading with Sneat's short leading line. */
function Section({ children }: { children: React.ReactNode }) {
    return (
        <SidebarGroupLabel className="relative mt-4 before:absolute before:top-1/2 before:-left-3 before:h-px before:w-3.5 before:bg-current">
            {children}
        </SidebarGroupLabel>
    );
}

/**
 * The back-office sidebar (ADR 0014, ADR 0024): the dashboard, then the
 * business's areas as folding groups and Settings as one page, then the
 * operator console. Collapsed, it is an icon rail that opens on hover.
 */
export function AppSidebar() {
    const { auth } = usePage().props;
    const { t } = useTrans();
    const {
        main,
        sales,
        products,
        stock,
        customers,
        insights,
        staff,
        shops,
        activity,
    } = useBusinessNavigation();
    const [dashboardLink, ...settingsLink] = main;

    const console = useConsoleNavigation();

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader className="gap-3 px-3 pt-4">
                <Link
                    href={home()}
                    className="flex h-12 items-center gap-2.5 px-3 group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0"
                >
                    <AppLogo className="h-12 w-auto group-data-[collapsible=icon]:hidden" />
                    <AppLogoIcon className="hidden size-8 group-data-[collapsible=icon]:block" />
                </Link>
                <BusinessSwitcher />
            </SidebarHeader>

            <SidebarContent>
                {/* Before a business is chosen (onboarding, the chooser) there is nothing to navigate to. */}
                {auth.business && (
                    <SidebarGroup className="px-3 pt-3">
                        <SidebarMenu>
                            <NavMain items={[dashboardLink]} />
                        </SidebarMenu>
                        <Section>{t('backoffice.nav.manage')}</Section>
                        <SidebarMenu>
                            {sales.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.sales')}
                                    icon={Receipt}
                                    test="nav-group-sales"
                                    items={sales}
                                />
                            )}
                            {products.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.products')}
                                    icon={Boxes}
                                    test="nav-group-products"
                                    items={products}
                                />
                            )}
                            {stock.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.stock')}
                                    icon={Warehouse}
                                    test="nav-group-stock"
                                    items={stock}
                                />
                            )}
                            {customers.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.customers')}
                                    icon={UserRound}
                                    test="nav-group-customers"
                                    items={customers}
                                />
                            )}
                            {insights.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.insights')}
                                    icon={ChartColumn}
                                    test="nav-group-insights"
                                    items={insights}
                                />
                            )}
                            {staff.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.staff')}
                                    icon={Users}
                                    test="nav-group-staff"
                                    items={staff}
                                />
                            )}
                            {shops.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.shops_and_tills')}
                                    icon={Store}
                                    test="nav-group-shops"
                                    items={shops}
                                />
                            )}
                            <NavMain items={activity} />
                            <NavMain items={settingsLink} />
                        </SidebarMenu>
                    </SidebarGroup>
                )}

                {console.length > 0 && (
                    <SidebarGroup className="px-3 pb-3">
                        <Section>{t('admin.nav.console')}</Section>
                        <SidebarMenu>
                            <NavMain items={console} />
                        </SidebarMenu>
                    </SidebarGroup>
                )}
            </SidebarContent>
        </Sidebar>
    );
}
