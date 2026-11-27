import { usePage } from '@inertiajs/react';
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

export function AppSidebar() {
    const { auth } = usePage().props;
    const { t } = useTrans();
    const { main, settings } = useBusinessNavigation();

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <BusinessSwitcher />
            </SidebarHeader>

            <SidebarContent>
                {/* Before a business is chosen (onboarding, the chooser) there is nothing to navigate to. */}
                {auth.business && (
                    <>
                        <NavMain
                            label={t('backoffice.nav.overview')}
                            items={main}
                        />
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
