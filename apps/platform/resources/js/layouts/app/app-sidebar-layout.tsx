import { usePage } from '@inertiajs/react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { LicenceBanner } from '@/components/licence-banner';
import { BreadcrumbsContext } from '@/hooks/use-breadcrumbs';
import type { AppLayoutProps } from '@/types';

/**
 * The back-office frame (ADR 0024): the sidebar, then one centred column
 * (1440px at most) holding the navbar, the page and the footer, so their
 * edges line up. Pages pad themselves by 1rem; the column adds the rest.
 */
export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const { name } = usePage().props;

    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar" className="min-w-0 overflow-x-clip">
                <AppSidebarHeader />
                <BreadcrumbsContext.Provider value={breadcrumbs}>
                    <div className="mx-auto flex w-full max-w-[1440px] flex-1 flex-col md:px-2">
                        <LicenceBanner />
                        {children}
                    </div>
                </BreadcrumbsContext.Provider>
                <footer className="mx-auto flex w-full max-w-[1440px] flex-wrap items-center justify-between gap-2 px-4 py-5 text-[0.8125rem] text-muted-foreground md:px-6">
                    <span>
                        © {new Date().getFullYear()} {name}
                    </span>
                </footer>
            </AppContent>
        </AppShell>
    );
}
