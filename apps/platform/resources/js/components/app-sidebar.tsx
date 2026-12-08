import { Link, usePage } from '@inertiajs/react';
import {
    Boxes,
    Building,
    Landmark,
    Package,
    Percent,
    ScanBarcode,
    Store,
    Users,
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
import { useTrans } from '@/hooks/use-trans';
import { home } from '@/routes';
import { index as sharedCatalogue } from '@/routes/admin/catalogue';
import { index as clients } from '@/routes/admin/clients';
import { index as imttRates } from '@/routes/admin/imtt-rates';
import { index as plans } from '@/routes/admin/plans';
import { index as taxRates } from '@/routes/admin/tax-rates';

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
    const { main, products, staff, shops } = useBusinessNavigation();
    const [dashboardLink, ...settingsLink] = main;

    const console = [
        { title: t('admin.nav.clients'), href: clients(), icon: Building },
        { title: t('admin.nav.plans'), href: plans(), icon: Package },
        { title: t('admin.nav.tax_rates'), href: taxRates(), icon: Percent },
        { title: t('admin.nav.imtt_rates'), href: imttRates(), icon: Landmark },
        {
            title: t('admin.nav.catalogue'),
            href: sharedCatalogue(),
            icon: ScanBarcode,
        },
    ];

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
                            {products.length > 0 && (
                                <NavGroup
                                    title={t('backoffice.nav.products')}
                                    icon={Boxes}
                                    test="nav-group-products"
                                    items={products}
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
                            <NavMain items={settingsLink} />
                        </SidebarMenu>
                    </SidebarGroup>
                )}

                {auth.user.is_platform_operator && (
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
