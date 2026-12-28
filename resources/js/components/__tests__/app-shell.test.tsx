import { useSidebar } from '@/components/ui/sidebar';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { AppShell } from '../app-shell';

const shared = vi.hoisted(() => ({ sidebarOpen: true, sidebarSaved: false }));

vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: { sidebarOpen: shared.sidebarOpen, sidebarSaved: shared.sidebarSaved } }) }));

const screenOf = { width: 1440, listeners: new Set<() => void>() };

function Probe() {
    const { state, toggleSidebar } = useSidebar();
    return (
        <button type="button" onClick={toggleSidebar}>
            {state}
        </button>
    );
}

const shell = (collapseOnTablet: boolean) =>
    render(
        <AppShell variant="sidebar" collapseOnTablet={collapseOnTablet}>
            <Probe />
        </AppShell>,
    );

beforeEach(() => {
    screenOf.width = 1440;
    shared.sidebarOpen = true;
    shared.sidebarSaved = false;
    screenOf.listeners.clear();
    document.cookie = 'sidebar_state=; max-age=0; path=/';
    vi.stubGlobal('matchMedia', (query: string) => ({
        get matches() {
            return screenOf.width <= Number(/max-width: (\d+)/.exec(query)?.[1]);
        },
        media: query,
        addEventListener: (_: string, listener: () => void) => screenOf.listeners.add(listener),
        removeEventListener: (_: string, listener: () => void) => screenOf.listeners.delete(listener),
    }));
});

describe('AppShell', () => {
    it.each([
        [true, 768, 'collapsed'],
        [true, 1023, 'collapsed'],
        [true, 1024, 'expanded'],
        [false, 768, 'expanded'],
    ])('with collapseOnTablet=%s at %i px the menu starts %s', (collapseOnTablet, width, state) => {
        screenOf.width = width;

        shell(collapseOnTablet);

        expect(screen.getByRole('button')).toHaveTextContent(state);
    });

    it('follows a tablet that turns, and never saves that as the preference of the user', () => {
        shell(true);

        act(() => {
            screenOf.width = 800;
            screenOf.listeners.forEach((listener) => listener());
        });

        expect(screen.getByRole('button')).toHaveTextContent('collapsed');
        expect(document.cookie).not.toContain('sidebar_state');
    });

    it('still opens with its button', () => {
        screenOf.width = 768;
        shell(true);

        fireEvent.click(screen.getByRole('button'));

        expect(screen.getByRole('button')).toHaveTextContent('expanded');
    });

    it('keeps the menu open on a tablet when the user opened it, also after navigating to another page', () => {
        screenOf.width = 800;
        const first = shell(true);
        expect(screen.getByRole('button')).toHaveTextContent('collapsed');

        fireEvent.click(screen.getByRole('button'));
        expect(screen.getByRole('button')).toHaveTextContent('expanded');
        expect(document.cookie).toContain('sidebar_state=true');
        first.unmount();

        shared.sidebarOpen = true;
        shared.sidebarSaved = true;
        shell(true);

        expect(screen.getByRole('button')).toHaveTextContent('expanded');
    });

    it('keeps the menu closed after the user closed it, on a tablet and on a desktop', () => {
        shared.sidebarOpen = false;
        shared.sidebarSaved = true;

        screenOf.width = 800;
        const tablet = shell(true);
        expect(screen.getByRole('button')).toHaveTextContent('collapsed');
        tablet.unmount();

        screenOf.width = 1440;
        shell(true);
        expect(screen.getByRole('button')).toHaveTextContent('collapsed');
    });

    it('collapses a tablet only while there is no saved choice', () => {
        screenOf.width = 800;
        shared.sidebarSaved = false;

        shell(true);

        expect(screen.getByRole('button')).toHaveTextContent('collapsed');
    });
});
