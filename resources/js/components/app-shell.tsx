import { SidebarProvider } from '@/components/ui/sidebar';
import { useMediaQuery } from '@/hooks/use-media-query';
import { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

interface AppShellProps {
    children: React.ReactNode;
    variant?: 'header' | 'sidebar';
    collapseOnTablet?: boolean;
}

export function AppShell({ children, variant = 'header', collapseOnTablet = false }: AppShellProps) {
    const { sidebarOpen: isOpen, sidebarSaved = false } = usePage<SharedData>().props;
    const isTablet = useMediaQuery('(max-width: 1023px)');
    const collapse = collapseOnTablet && isTablet && !sidebarSaved;
    const [open, setOpen] = useState(isOpen && !collapse);

    // A tablet starts collapsed only while the user has never chosen: once the menu button wrote the cookie, that choice
    // wins on every page. A tablet that turns is followed without touching the cookie.
    useEffect(() => {
        setOpen(isOpen && !collapse);
    }, [isOpen, collapse]);

    if (variant === 'header') {
        return <div className="flex min-h-screen w-full flex-col">{children}</div>;
    }

    return (
        <SidebarProvider open={open} onOpenChange={setOpen}>
            {children}
        </SidebarProvider>
    );
}
