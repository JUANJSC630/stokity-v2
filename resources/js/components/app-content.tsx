import { MAIN_CONTENT_ID } from '@/components/skip-link';
import { SidebarInset } from '@/components/ui/sidebar';
import * as React from 'react';

interface AppContentProps extends React.ComponentProps<'main'> {
    variant?: 'header' | 'sidebar';
}

export function AppContent({ variant = 'header', children, ...props }: AppContentProps) {
    if (variant === 'sidebar') {
        return (
            <SidebarInset id={MAIN_CONTENT_ID} tabIndex={-1} {...props}>
                {children}
            </SidebarInset>
        );
    }

    return (
        <main
            id={MAIN_CONTENT_ID}
            tabIndex={-1}
            className="mx-auto flex h-full w-full max-w-7xl flex-1 flex-col gap-4 rounded-xl focus:outline-none"
            {...props}
        >
            {children}
        </main>
    );
}
