import { usePage } from '@inertiajs/react';
import {
    Building,
    Landmark,
    Package,
    Percent,
    ScanBarcode,
} from 'lucide-react';
import { BusinessSwitcher } from '@/components/business-switcher';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
} from '@/components/ui/sidebar';
import { useBusinessNavigation } from '@/hooks/use-business-navigation';
import { useTrans } from '@/hooks/use-trans';
import { index as sharedCatalogue } from '@/routes/admin/catalogue';
import { index as clients } from '@/routes/admin/clients';
import { index as imttRates } from '@/routes/admin/imtt-rates';
import { index as plans } from '@/routes/admin/plans';
import { index as taxRates } from '@/routes/admin/tax-rates';

export function AppSidebar() {
    const { auth } = usePage().props;
    const { t } = useTrans();
    const { main, catalogue, settings } = useBusinessNavigation();

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <BusinessSwitcher />
            </SidebarHeader>

            <SidebarContent>
                {auth.user.is_platform_operator && (
                    <NavMain
                        label={t('admin.nav.console')}
                        items={[
                            {
                                title: t('admin.nav.clients'),
                                href: clients(),
                                icon: Building,
                            },
                            {
                                title: t('admin.nav.plans'),
                                href: plans(),
                                icon: Package,
                            },
                            {
                                title: t('admin.nav.tax_rates'),
                                href: taxRates(),
                                icon: Percent,
                            },
                            {
                                title: t('admin.nav.imtt_rates'),
                                href: imttRates(),
                                icon: Landmark,
                            },
                            {
                                title: t('admin.nav.catalogue'),
                                href: sharedCatalogue(),
                                icon: ScanBarcode,
                            },
                        ]}
                    />
                )}
                {/* Before a business is chosen (onboarding, the chooser) there is nothing to navigate to. */}
                {auth.business && (
                    <>
                        <NavMain
                            label={t('backoffice.nav.overview')}
                            items={main}
                        />
                        {catalogue.length > 0 && (
                            <NavMain
                                label={t('backoffice.nav.catalogue')}
                                items={catalogue}
                            />
                        )}
                        {settings.length > 0 && (
                            <NavMain
                                label={t('backoffice.nav.settings')}
                                items={settings}
                            />
                        )}
                    </>
                )}
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
