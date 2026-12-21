import { router } from '@inertiajs/react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import Commissions from '../index';

const env = vi.hoisted(() => ({ granted: [] as string[] }));

vi.mock('@inertiajs/react', () => ({ router: { get: vi.fn() }, Head: () => null, usePage: () => ({ props: {} }) }));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-permissions', () => ({ usePermissions: () => ({ can: (permission: string) => env.granted.includes(permission) }) }));

const product = (overrides: Record<string, unknown> = {}) => ({
    product_id: 1,
    product: 'Aspirina',
    units: 3,
    percent: 10,
    base: 300,
    gross: 30,
    returned: 0,
    net: 30,
    ...overrides,
});

const seller = (overrides: Record<string, unknown> = {}) => ({
    seller_id: 7,
    seller: 'Ana',
    sales: 2,
    base: 500,
    gross: 40,
    returned: 10,
    net: 30,
    products: [product(), product({ product_id: 2, product: 'Ibuprofeno', units: 1, percent: null, base: 200, gross: 10, returned: 10, net: 0 })],
    ...overrides,
});

const presets = [
    { key: 'fortnight', label: 'Esta quincena', from: '2026-12-16', to: '2026-12-31' },
    { key: 'previous_fortnight', label: 'Quincena anterior', from: '2026-12-01', to: '2026-12-15' },
    { key: 'month', label: 'Este mes', from: '2026-12-01', to: '2026-12-31' },
    { key: 'previous_month', label: 'Mes anterior', from: '2026-11-01', to: '2026-11-30' },
];

function renderPage(overrides: Record<string, unknown> = {}) {
    const sellers = (overrides.sellers as unknown[]) ?? [
        seller(),
        seller({ seller_id: 8, seller: 'Luisa', sales: 1, base: 100, gross: 10, returned: 0, net: 10, products: [product()] }),
    ];
    const props = {
        period: { from: '2026-12-16', to: '2026-12-31' },
        presets,
        report: { sellers, totals: { sales: 3, base: 600, gross: 50, returned: 10, net: 40 } },
        canViewAll: true,
        earners: [
            { id: 7, name: 'Ana' },
            { id: 8, name: 'Luisa' },
        ],
        filters: { seller_id: null },
        ...overrides,
    };
    return render(<Commissions {...(props as unknown as React.ComponentProps<typeof Commissions>)} />);
}

const text = (node: HTMLElement) => (node.textContent ?? '').replace(/\s/g, ' ');

beforeEach(() => {
    vi.clearAllMocks();
    env.granted = ['products.update'];
});

describe('Commissions report', () => {
    it('says the period and sums everything up in four cards', () => {
        renderPage();

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Comisiones');
        const summary = text(screen.getByRole('region', { name: 'Resumen' }));
        expect(summary).toContain('Comisión neta$ 40');
        expect(summary).toContain('Ventas con comisión3');
        expect(summary).toContain('Base (precio de lista)$ 600');
        expect(summary).toContain('Descontado por devoluciones$ 10');
    });

    it('lists each seller with sales, base, commission, returns and net', () => {
        renderPage();

        const rows = within(screen.getByRole('table', { name: 'Comisiones por vendedor' })).getAllByRole('row');
        expect(text(rows[1])).toContain('Ana');
        expect(text(rows[1])).toContain('2');
        expect(text(rows[1])).toContain('$ 500');
        expect(text(rows[1])).toContain('$ 40');
        expect(text(rows[1])).toContain('− $ 10');
        expect(text(rows[1])).toContain('$ 30');
        expect(text(rows[2])).toContain('Luisa');
        expect(text(rows[2])).toContain('—');
        expect(text(rows[rows.length - 1])).toContain('Total');
    });

    it('opens the detail by product of a seller, with its percentage or "varios %"', () => {
        renderPage();
        expect(screen.queryByText('Ibuprofeno')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Ver el detalle de Ana' }));

        expect(screen.getByText('Ibuprofeno')).toBeInTheDocument();
        expect(screen.getByText(/3 unidades · 10 %/)).toBeInTheDocument();
        expect(screen.getByText(/1 unidad · varios %/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Ocultar el detalle de Ana' }));
        expect(screen.queryByText('Ibuprofeno')).not.toBeInTheDocument();
    });

    it('marks the period being shown and changes to another with one click', () => {
        renderPage();

        expect(screen.getByRole('button', { name: 'Esta quincena' })).toHaveAttribute('aria-pressed', 'true');
        fireEvent.click(screen.getByRole('button', { name: 'Quincena anterior' }));

        expect(router.get).toHaveBeenCalledWith(
            '/commissions',
            { from: '2026-12-01', to: '2026-12-15' },
            expect.objectContaining({ replace: true, preserveState: true }),
        );
    });

    it('asks for another range with the dates, and refuses one that ends before it starts', () => {
        renderPage();

        fireEvent.change(screen.getByLabelText('Desde'), { target: { value: '2026-12-05' } });
        fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '2026-12-10' } });
        fireEvent.click(screen.getByRole('button', { name: 'Ver' }));
        expect(router.get).toHaveBeenCalledWith('/commissions', { from: '2026-12-05', to: '2026-12-10' }, expect.anything());

        vi.mocked(router.get).mockClear();
        fireEvent.change(screen.getByLabelText('Hasta'), { target: { value: '2026-12-01' } });

        expect(screen.getByRole('alert')).toHaveTextContent('La fecha final no puede ser anterior a la inicial.');
        expect(screen.getByRole('button', { name: 'Ver' })).toBeDisabled();
        fireEvent.submit(screen.getByRole('button', { name: 'Ver' }).closest('form') as HTMLFormElement);
        expect(router.get).not.toHaveBeenCalled();
    });

    it('lets whoever sees everyone narrow it to one seller, and back to all', () => {
        renderPage();

        fireEvent.change(screen.getByLabelText('Vendedor'), { target: { value: '8' } });
        expect(router.get).toHaveBeenLastCalledWith('/commissions', { from: '2026-12-16', to: '2026-12-31', seller_id: 8 }, expect.anything());

        fireEvent.change(screen.getByLabelText('Vendedor'), { target: { value: '' } });
        expect(router.get).toHaveBeenLastCalledWith('/commissions', { from: '2026-12-16', to: '2026-12-31' }, expect.anything());
    });

    it('keeps the chosen seller when the period changes', () => {
        renderPage({ filters: { seller_id: 8 } });

        fireEvent.click(screen.getByRole('button', { name: 'Este mes' }));

        expect(router.get).toHaveBeenCalledWith('/commissions', { from: '2026-12-01', to: '2026-12-31', seller_id: 8 }, expect.anything());
    });

    it('shows a seller only their own: no seller filter and wording in the first person', () => {
        renderPage({ canViewAll: false, earners: [], sellers: [seller()] });

        expect(screen.queryByLabelText('Vendedor')).not.toBeInTheDocument();
        expect(screen.getByText(/Lo que has ganado en el período/)).toBeInTheDocument();
        expect(screen.queryByRole('row', { name: /Total/ })).not.toBeInTheDocument();
    });

    it('explains how a sale earns commission when there is none, to whoever can set it up', () => {
        renderPage({ sellers: [], report: { sellers: [], totals: { sales: 0, base: 0, gross: 0, returned: 0, net: 0 } } });

        expect(screen.getByText('No hay ventas con comisión en este período')).toBeInTheDocument();
        expect(screen.getByText(/«Gana comisión» activado/)).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it('prints', () => {
        const print = vi.fn();
        vi.stubGlobal('print', print);
        renderPage();

        fireEvent.click(screen.getByRole('button', { name: 'Imprimir' }));

        expect(print).toHaveBeenCalledTimes(1);
        vi.unstubAllGlobals();
    });
});
