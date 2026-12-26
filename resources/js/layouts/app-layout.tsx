import FlashToaster from '@/components/flash-toaster';
import AppLayoutTemplate from '@/layouts/app/app-sidebar-layout';
import { type BreadcrumbItem } from '@/types';
import { type ReactNode } from 'react';
import { Toaster } from 'react-hot-toast';

interface AppLayoutProps {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
    headerActions?: ReactNode;
    /** For pages that need the whole width of a tablet: the menu starts as icons below 1024 px. */
    collapseSidebarOnTablet?: boolean;
}

export default ({ children, breadcrumbs, headerActions, ...props }: AppLayoutProps) => (
    <AppLayoutTemplate breadcrumbs={breadcrumbs} headerActions={headerActions} {...props}>
        {children}
        <Toaster position="top-right" />
        <FlashToaster />
    </AppLayoutTemplate>
);
