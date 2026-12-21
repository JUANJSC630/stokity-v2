import { scan } from '@/tests/scan-button-mock';
import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Expiring, { type ExpiryRow } from '../expiring';

const shared = vi.hoisted(() => ({ props: { auth: { permissions: [] as string[] }, features: [] as string[] } }));

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));
vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn() },
    usePage: () => shared,
    useForm: () => ({
        data: {},
        errors: {},
        processing: false,
        setData: vi.fn(),
        post: vi.fn(),
        reset: vi.fn(),
        clearErrors: vi.fn(),
        transform: vi.fn(),
    }),
    Head: () => null,
    Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));

const band = (lots: number, returns_due = 0, will_not_sell = 0) => ({ lots, units: lots, value: lots * 1000, returns_due, will_not_sell });

const row = (overrides: Partial<ExpiryRow> = {}): ExpiryRow => ({
    id: 1,
    product_id: 9,
    product: 'Loratadina 10 mg',
    batch_number: 'LR2203',
    supplier: 'Distribuidora Salud',
    expires_at: '2027-01-21',
    band: 'red',
    days: 41,
    remaining: 30,
    value: 66000,
    weekly_pace: 2,
    unsold: 18,
    return_deadline: '2026-12-22',
    action: { type: 'return', deadline: '2026-12-22' },
    ...overrides,
});

const props = {
    rows: [row()],
    truncated: false,
    summary: { expired: band(0), red: band(1, 1, 1), yellow: band(0), green: band(0), returns_due: 1, will_not_sell: 1 },
    months: Array.from({ length: 12 }, (_, i) => ({
        month: `2027-${String(i + 1).padStart(2, '0')}`,
        value: i === 0 ? 66000 : 0,
        band: 'red' as const,
    })),
    thresholds: { red: 60, yellow: 120 },
    suppliers: [{ id: 3, name: 'Distribuidora Salud' }],
    filters: { band: null, supplier: null, search: null },
    today: '2026-12-11',
};

beforeEach(() => {
    vi.clearAllMocks();
    shared.props = { auth: { permissions: [] }, features: [] };
});

describe('Vencimientos page', () => {
    it('shows each lot with its colour, pace and concrete action', () => {
        render(<Expiring {...props} />);

        expect(screen.getByText('Loratadina 10 mg')).toBeInTheDocument();
        expect(screen.getByText('Vence en 41 d')).toBeInTheDocument();
        expect(screen.getByText('~18 no alcanzarán a venderse')).toBeInTheDocument();
        expect(screen.getByText(/^Devolver antes del 22 (de )?dic (de )?2026$/)).toBeInTheDocument();
        expect(screen.getByText('1 con devolución por gestionar')).toBeInTheDocument();
    });

    it('filters by band from the summary cards', () => {
        render(<Expiring {...props} />);

        fireEvent.click(screen.getAllByRole('button', { pressed: false })[1]);

        expect(router.get).toHaveBeenCalledWith('/batches/expiring', { band: 'red' }, expect.objectContaining({ preserveState: true }));
    });

    it('carries the active filters into the CSV link', () => {
        render(<Expiring {...props} filters={{ band: 'red', supplier: 3, search: null }} />);

        expect(screen.getByRole('link', { name: /Exportar CSV/ })).toHaveAttribute('href', '/batches/expiring/export?band=red&supplier=3');
    });

    it('explains how to start when there are no lots', () => {
        render(<Expiring {...props} rows={[]} />);

        expect(screen.getByText(/No hay lotes con estos filtros/)).toBeInTheDocument();
    });

    it('does not promise sell-through for a lot without an expiry date', () => {
        render(
            <Expiring {...props} rows={[row({ band: 'none', days: null, expires_at: null, unsold: 0, action: { type: 'none', deadline: null } })]} />,
        );

        expect(screen.getByText('Sin fecha: no se puede estimar')).toBeInTheDocument();
    });

    it('keeps the supplier filter in the shelf list link and counts every lot in Todos', () => {
        render(<Expiring {...props} summary={{ ...props.summary, total: 5 }} filters={{ band: null, supplier: 3, search: null }} />);

        expect(screen.getByRole('link', { name: /Lista para revisar estantería/ })).toHaveAttribute('href', '/batches/expiring/shelf?supplier=3');
        expect(screen.getByRole('button', { name: 'Todos 5' })).toBeInTheDocument();
    });

    it('offers no write-off nor trace link without the options and permissions', () => {
        render(<Expiring {...props} rows={[row({ band: 'expired', days: -3, action: { type: 'withdraw', deadline: null } })]} />);

        expect(screen.queryByRole('button', { name: 'Dar de baja' })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Rastrear lote/ })).not.toBeInTheDocument();
    });

    it('offers the write-off on lots to withdraw or return, and the trace link, when allowed', () => {
        shared.props = { auth: { permissions: ['batches.write_off', 'sales.view'] }, features: ['batches', 'batches.traceability'] };
        render(
            <Expiring
                {...props}
                rows={[
                    row({ id: 1, band: 'expired', days: -3, action: { type: 'withdraw', deadline: null } }),
                    row({ id: 2, batch_number: 'OK1', band: 'green', days: 400, action: { type: 'none', deadline: null } }),
                ]}
            />,
        );

        expect(screen.getAllByRole('button', { name: 'Dar de baja' })).toHaveLength(1);
        expect(screen.getByRole('link', { name: /Rastrear lote/ })).toHaveAttribute('href', '/batches/trace');
    });
});

describe('Vencimientos: camera', () => {
    it('searches the lots for the code read', () => {
        render(<Expiring {...props} />);

        const answer = scan('Buscar un producto o lote con la cámara', 'L-2026-07');

        expect(answer).toEqual({ kind: 'ok', text: 'L-2026-07' });
        expect(router.get).toHaveBeenCalledWith(
            '/batches/expiring',
            expect.objectContaining({ search: 'L-2026-07' }),
            expect.objectContaining({ preserveState: true }),
        );
    });
});
