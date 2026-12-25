import { scan } from '@/tests/scan-button-mock';
import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Trace from '../trace';

const permissions = vi.hoisted(() => ({ granted: [] as string[] }));

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));
vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn() },
    Head: () => null,
    Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-permissions', () => ({ usePermissions: () => ({ can: (permission: string) => permissions.granted.includes(permission) }) }));

const sale = (overrides = {}) => ({
    id: 40,
    code: 'V-0040',
    date: '2026-12-05',
    status: 'completed',
    deleted: false,
    client_id: 3,
    client: 'María Gómez',
    phone: '3001234567',
    sold: 3,
    returned: 1,
    ...overrides,
});

const lot = (overrides = {}) => ({
    id: 1,
    batch_number: 'L-2026-07',
    product_id: 9,
    product: 'Ibuprofeno 400',
    supplier: 'Distribuidora Salud',
    expires_at: '2027-06-01',
    received: 10,
    remaining: 6,
    sales: [sale(), sale({ id: 41, code: 'V-0041', client_id: null, client: null, phone: null, sold: 2, returned: 0 })],
    other_exits: [] as { id: number; date: string; label: string; detail: string | null; quantity: number }[],
    ...overrides,
});

beforeEach(() => {
    vi.clearAllMocks();
    permissions.granted = [];
});

describe('Rastrear lote', () => {
    it('lists every sale of the lot with its client and what came back', () => {
        render(<Trace search="L-2026" truncated={false} lots={[lot()]} />);

        expect(screen.getByText('Ibuprofeno 400')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'V-0040' })).toHaveAttribute('href', '/sales/40');
        expect(screen.getByText('3001234567')).toBeInTheDocument();
        expect(screen.getByText('Consumidor final')).toBeInTheDocument();
        expect(screen.getByText('2 ventas · 1 cliente identificado · 1 devuelta')).toBeInTheDocument();
        // Sold net of returns: 3 + 2 − 1.
        expect(screen.getByText('Vendidas', { selector: 'dt' }).nextSibling).toHaveTextContent('4');
    });

    it('lists the units that left without a sale, so the lot adds up', () => {
        render(
            <Trace
                search="L"
                truncated={false}
                lots={[
                    lot({
                        other_exits: [
                            { id: 1, date: '2026-12-24', label: 'Ajuste', detail: null, quantity: 1 },
                            { id: 2, date: '2026-12-23', label: 'Baja', detail: 'Dañado · Desecho', quantity: 3 },
                        ],
                    }),
                ]}
            />,
        );

        expect(screen.getByText('Bajas y ajustes').parentElement).toHaveTextContent('4');
        expect(screen.getByText('Dañado · Desecho')).toBeInTheDocument();
        expect(screen.getAllByRole('listitem')).toHaveLength(2);
    });

    it('says nothing about other exits when there are none', () => {
        render(<Trace search="L" truncated={false} lots={[lot({})]} />);

        expect(screen.queryByText('Bajas y ajustes')).not.toBeInTheDocument();
    });

    it('counts two clients with the same name as two', () => {
        render(<Trace search="L" truncated={false} lots={[lot({ sales: [sale(), sale({ id: 42, code: 'V-0042', client_id: 8, returned: 0 })] })]} />);

        expect(screen.getByText(/2 clientes identificados/)).toBeInTheDocument();
    });

    it('labels a deleted sale as cancelled even when its status stayed completed', () => {
        render(<Trace search="L" truncated={false} lots={[lot({ sales: [sale({ deleted: true, status: 'completed' })] })]} />);

        expect(screen.getByText('Anulada')).toBeInTheDocument();
    });

    it('links a cancelled sale only for who may see deleted sales', () => {
        render(<Trace search="L" truncated={false} lots={[lot({ sales: [sale({ deleted: true, status: 'cancelled' })] })]} />);
        expect(screen.queryByRole('link', { name: 'V-0040' })).not.toBeInTheDocument();
        expect(screen.getByText('Anulada')).toBeInTheDocument();
    });

    it('says when nothing matches and searches on submit', () => {
        render(<Trace search="ZZ" truncated={false} lots={[]} />);

        expect(screen.getByText('No hay lotes que empiecen por «ZZ».')).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Número de lote'), { target: { value: ' A45 ' } });
        fireEvent.submit(screen.getByRole('search'));

        expect(router.get).toHaveBeenCalledWith('/batches/trace', { search: 'A45' }, expect.objectContaining({ replace: true }));
    });
});

describe('Rastrear lote: camera', () => {
    it('traces the lot whose code was read', () => {
        render(<Trace search="" truncated={false} lots={[]} />);

        scan('Buscar un lote con la cámara', ' L-2026-07 ');

        expect(screen.getByLabelText('Número de lote')).toHaveValue(' L-2026-07 ');
        expect(router.get).toHaveBeenCalledWith('/batches/trace', { search: 'L-2026-07' }, expect.objectContaining({ replace: true }));
    });
});
