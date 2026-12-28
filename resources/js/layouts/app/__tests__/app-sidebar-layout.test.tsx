import { useSidebar } from '@/components/ui/sidebar';
import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import AppSidebarLayout from '../app-sidebar-layout';

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { sidebarOpen: true } }) }));
vi.mock('@/components/app-sidebar', () => ({ AppSidebar: () => null }));
vi.mock('@/components/app-sidebar-header', () => ({ AppSidebarHeader: () => null }));
vi.mock('@/components/brand-colors', () => ({ default: () => null }));
vi.mock('@/components/impersonation-banner', () => ({ default: () => null }));
vi.mock('@/components/mobile-bottom-nav', () => ({ MobileBottomNav: () => null }));

function Probe() {
    const { state } = useSidebar();
    return <output>{state}</output>;
}

function setScreenWidth(width: number) {
    vi.stubGlobal('matchMedia', (query: string) => ({
        matches: width <= Number(/max-width: (\d+)/.exec(query)?.[1]),
        media: query,
        addEventListener: () => undefined,
        removeEventListener: () => undefined,
    }));
}

beforeEach(() => {
    document.cookie = 'sidebar_state=; max-age=0; path=/';
});

describe('AppSidebarLayout', () => {
    it.each([
        [390, 'collapsed'],
        [768, 'collapsed'],
        [1023, 'collapsed'],
        [1024, 'expanded'],
        [1600, 'expanded'],
    ])('at %i px the menu starts %s by default', (width, state) => {
        setScreenWidth(width);

        render(
            <AppSidebarLayout>
                <Probe />
            </AppSidebarLayout>,
        );

        expect(screen.getByRole('status')).toHaveTextContent(state);
    });

    it('lets a page opt out of collapsing on a tablet', () => {
        setScreenWidth(768);

        render(
            <AppSidebarLayout collapseSidebarOnTablet={false}>
                <Probe />
            </AppSidebarLayout>,
        );

        expect(screen.getByRole('status')).toHaveTextContent('expanded');
    });
});
