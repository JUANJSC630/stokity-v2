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
    const isOpen = usePage<SharedData>().props.sidebarOpen;
    const isTablet = useMediaQuery('(max-width: 1023px)');
    const collapse = collapseOnTablet && isTablet;
    const [open, setOpen] = useState(isOpen && !collapse);

    // Follows a tablet that turns, without touching the preference saved in the cookie: only the menu button writes it.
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
