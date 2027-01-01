/** The detail page of one stock movement, and the links from the lists that lead to it. */
import { render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import ProductMovements from '../product-movements';
import ShowStockMovement from '../show';

const env = vi.hoisted(() => ({ granted: [] as string[], wide: true }));

vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn(), visit: vi.fn() },
    Head: ({ title }: { title: string }) => {
        document.title = title;
        return null;
    },
    Link: 'a',
    usePage: () => ({ props: { business: { brand_color: '#C4686F' }, auth: { permissions: env.granted } } }),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));

const lot = { id: 1, batch_number: 'L01AB', expires_at: '2027-03-31', quantity: 12 };

const movement = (overrides: Record<string, unknown> = {}) => ({
    id: 31,
    type: 'ingreso',
    quantity: 12,
    previous_stock: 3,
    new_stock: 15,
    cost: { unit_cost: '8000.00', total: '96000.00' },
    reference: 'Factura #001',
    notes: 'Llegó el pedido\ncompleto',
    movement_date: '2026-12-24T20:30:00Z',
    created_at: '2026-12-24T20:30:00Z',
    product: { id: 4, name: 'Collar Luna', code: 'COL-001', deleted_at: null },
    user: { id: 1, name: 'Carlos' },
    branch: { id: 1, name: 'Centro' },
    supplier: { id: 9, name: 'Joyas SAS' },
    lots: null,
    ...overrides,
});

const text = (node: HTMLElement) => (node.textContent ?? '').replace(/\s/g, ' ');
const renderShow = (overrides: Record<string, unknown> = {}) => render(<ShowStockMovement movement={movement(overrides) as never} />);

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((query: string) => ({
            matches: env.wide,
            media: query,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
});

beforeEach(() => {
    env.granted = ['products.view', 'suppliers.view'];
    env.wide = true;
});

describe('Stock movement detail', () => {
    it('has one h1 and the title of the tab', () => {
        renderShow();

        expect(screen.getAllByRole('heading', { level: 1 })).toHaveLength(1);
        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Movimiento de stock #31');
        expect(document.title).toBe('Movimiento de stock #31');
    });

    it('shows the signed quantity and the stock before and after', () => {
        renderShow();

        const summary = screen.getByRole('region', { name: 'Resumen' });
        expect(text(summary)).toContain('+12');
        expect(text(summary)).toContain('3');
        expect(text(summary)).toContain('15');
    });

    it('shows a withdrawal as negative and an adjustment by the change it made', () => {
        const { unmount } = renderShow({ type: 'out', quantity: 5, previous_stock: 10, new_stock: 5 });
        expect(text(screen.getByRole('region', { name: 'Resumen' }))).toContain('−5');
        unmount();

        renderShow({ type: 'adjustment', quantity: 4, previous_stock: 10, new_stock: 4 });
        expect(text(screen.getByRole('region', { name: 'Resumen' }))).toContain('−6');
    });

    it('shows who, where, when (Bogotá time), reference, supplier and cost', () => {
        renderShow();

        const info = text(screen.getByRole('heading', { name: 'Información' }).closest('section')!);
        expect(info).toContain('COL-001 - Collar Luna');
        expect(info).toContain('Carlos');
        expect(info).toContain('Centro');
        expect(info).toContain('Joyas SAS');
        expect(info).toContain('Factura #001');
        expect(info).toContain('24 de dic de 2026, 03:30 p. m.');
        expect(info).toContain('$ 8.000');
        expect(info).toContain('total $ 96.000');
    });

    it('links the product, the supplier and the product history when the user may see them', () => {
        renderShow();

        expect(screen.getByRole('link', { name: 'COL-001 - Collar Luna' })).toHaveAttribute('href', '/products/4');
        expect(screen.getByRole('link', { name: 'Joyas SAS' })).toHaveAttribute('href', '/suppliers/9');
        expect(screen.getByRole('link', { name: /Ver historial del producto/ })).toHaveAttribute('href', '/products/4/movements');
        expect(screen.getByRole('link', { name: 'Volver' })).toHaveAttribute('href', '/stock-movements');
    });

    it('does not link what the user has no permission to open', () => {
        env.granted = [];
        renderShow();

        expect(screen.queryByRole('link', { name: 'COL-001 - Collar Luna' })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Joyas SAS' })).not.toBeInTheDocument();
        expect(screen.getByText('COL-001 - Collar Luna')).toBeInTheDocument();
        expect(screen.getByText('Joyas SAS')).toBeInTheDocument();
    });

    it('shows no cost row at all to someone without the purchase price permission', () => {
        renderShow({ cost: null });

        const info = text(screen.getByRole('heading', { name: 'Información' }).closest('section')!);
        expect(info).not.toContain('Costo unitario');
        expect(info).not.toContain('$');
    });

    it('shows a zero cost as zero and no total for an adjustment', () => {
        renderShow({ cost: { unit_cost: '0.00', total: '0.00' } });
        expect(text(screen.getByRole('heading', { name: 'Información' }).closest('section')!)).toContain('$ 0 · total $ 0');
    });

    it('shows the cost without a total when the server sent none', () => {
        renderShow({ type: 'adjustment', cost: { unit_cost: '8000.00', total: null } });
        const info = text(screen.getByRole('heading', { name: 'Información' }).closest('section')!);
        expect(info).toContain('$ 8.000');
        expect(info).not.toContain('total');
    });

    it('shows a dash for what the movement does not have', () => {
        renderShow({ reference: null, supplier: null, cost: { unit_cost: null, total: null }, notes: null, branch: null, user: null });

        const info = screen.getByRole('heading', { name: 'Información' }).closest('section')!;
        expect(within(info).getAllByText('—').length).toBeGreaterThanOrEqual(5);
        expect(screen.getByText('Este movimiento no tiene notas.')).toBeInTheDocument();
        expect(text(info)).not.toContain('$ 0');
    });

    it('keeps the line breaks of the notes', () => {
        renderShow();

        const notes = screen.getByText(/Llegó el pedido/);
        expect(notes).toHaveClass('whitespace-pre-wrap');
        expect(notes.textContent).toBe('Llegó el pedido\ncompleto');
    });

    it('names a deleted product without a link or a history shortcut', () => {
        renderShow({ product: { id: 4, name: 'Collar Luna', code: 'COL-001', deleted_at: '2026-12-25T00:00:00Z' } });

        expect(screen.getByText('COL-001 - Collar Luna (eliminado)')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Collar Luna/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Ver historial/ })).not.toBeInTheDocument();
    });

    it('shows the lots only when the movement touched some', () => {
        const { unmount } = renderShow();
        expect(screen.queryByRole('table', { name: 'Lotes del movimiento' })).not.toBeInTheDocument();
        unmount();

        renderShow({ lots: [lot, { id: 2, batch_number: 'L02', expires_at: null, quantity: -3 }] });
        const table = screen.getByRole('table', { name: 'Lotes del movimiento' });
        expect(text(table)).toContain('L01AB');
        expect(text(table)).toContain('31 de mar de 2027');
        expect(text(table)).toContain('+12');
        expect(text(table)).toContain('Sin vencimiento');
        expect(text(table)).toContain('−3');
    });
});

describe('Links from the history of a product', () => {
    it('gives each phone card a 44 px "Ver detalle" link', () => {
        env.wide = false;
        render(
            <ProductMovements
                product={{ id: 4, name: 'Collar Luna', code: 'COL-001', stock: 15, category: null, branch: { id: 1, name: 'Centro' } }}
                movements={{ data: [movement()], links: [], current_page: 1, from: 1, to: 1, total: 1, last_page: 1 } as never}
            />,
        );

        const link = screen.getByRole('link', { name: 'Ver detalle' });
        expect(link).toHaveAttribute('href', '/stock-movements/31');
        expect(link).toHaveClass('h-11');
    });

    it('makes the date of every movement a link to its detail', () => {
        render(
            <ProductMovements
                product={{ id: 4, name: 'Collar Luna', code: 'COL-001', stock: 15, category: null, branch: { id: 1, name: 'Centro' } }}
                movements={{ data: [movement()], links: [], current_page: 1, from: 1, to: 1, total: 1, last_page: 1 } as never}
            />,
        );

        expect(document.querySelector('a[href="/stock-movements/31"]')).not.toBeNull();
    });
});
