import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { LicenceBanner } from '@/components/licence-banner';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar" className="min-w-0 overflow-x-clip">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                {/* Pages pad themselves by 1rem; this lines them up with the navbar. */}
                <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col md:px-2">
                    <LicenceBanner />
                    {children}
                </div>
            </AppContent>
        </AppShell>
    );
}
