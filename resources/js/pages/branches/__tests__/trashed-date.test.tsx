import { formatDateTime } from '@/lib/format';
import { render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import TrashedBranches from '../trashed';

vi.mock('@inertiajs/react', () => ({
    router: { visit: vi.fn(), get: vi.fn(), delete: vi.fn(), put: vi.fn() },
    Head: () => null,
    Link: 'a',
    usePage: () => ({ props: { auth: { permissions: ['branches.restore'] }, business: { brand_color: '#C4686F' } } }),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-polling', () => ({ usePolling: vi.fn() }));

beforeAll(() => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((query: string) => ({
            matches: true,
            media: query,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
});

describe('deleted branches date', () => {
    it('shows the deletion date with the same es-CO format as the rest of the app', () => {
        const deletedAt = '2026-09-01T15:30:00Z';
        const branches = {
            data: [
                {
                    id: 7,
                    name: 'Vieja',
                    address: 'x',
                    phone: '1',
                    email: null,
                    business_name: 'N',
                    status: false,
                    manager_id: null,
                    employees: [],
                    deleted_at: deletedAt,
                },
            ],
            links: [],
            current_page: 1,
            from: 1,
            to: 1,
            total: 1,
            last_page: 1,
        };
        render(<TrashedBranches branches={branches as never} />);

        const row = within(screen.getByRole('table', { name: 'Sucursales eliminadas' })).getAllByRole('row')[1];
        expect((row.textContent ?? '').replace(/\s/g, ' ')).toContain(formatDateTime(deletedAt).replace(/\s/g, ' '));
    });

    it('reads the hour in Bogota, not in the zone of the browser', () => {
        const deletedAt = '2026-09-01T02:30:00Z';
        const branches = {
            data: [
                {
                    id: 7,
                    name: 'Vieja',
                    address: 'x',
                    phone: '1',
                    email: null,
                    business_name: 'N',
                    status: false,
                    manager_id: null,
                    employees: [],
                    deleted_at: deletedAt,
                },
            ],
            links: [],
            current_page: 1,
            from: 1,
            to: 1,
            total: 1,
            last_page: 1,
        };
        render(<TrashedBranches branches={branches as never} />);

        const row = within(screen.getByRole('table', { name: 'Sucursales eliminadas' })).getAllByRole('row')[1];
        expect(row.textContent ?? '').toContain('31 de ago de 2026, 09:30');
    });
});
