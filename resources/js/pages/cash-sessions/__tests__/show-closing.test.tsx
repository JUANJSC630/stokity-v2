/** Closing note and closer on the shift detail page. */
import { render, screen } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import Show from '../show';

vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn(), visit: vi.fn(), post: vi.fn() },
    Head: () => null,
    Link: 'a',
    usePage: () => ({ props: { business: { brand_color: '#C4686F' } } }),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-printer', () => ({ usePrinter: () => ({ status: 'idle', selectedPrinter: '', printCashSession: vi.fn() }) }));

beforeAll(() => {
    vi.stubGlobal('route', (name: string, id?: number) => `/${name}${id ? `/${id}` : ''}`);
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

const closed = (overrides: Record<string, unknown> = {}) => ({
    id: 30,
    status: 'closed',
    opened_at: '2026-12-24T13:00:00Z',
    closed_at: '2026-12-24T21:30:00Z',
    opening_amount: 70000,
    total_sales_cash: 10000,
    total_sales_card: 0,
    total_sales_transfer: 0,
    total_sales_other: 0,
    totals_are_net: true,
    total_refunds_cash: 0,
    expected_cash: 80000,
    closing_amount_declared: 79850,
    discrepancy: -150,
    closing_notes: 'Faltan 150 de menudo',
    branch: { id: 1, name: 'Centro' },
    opened_by: { id: 2, name: 'Laura' },
    closed_by: { id: 3, name: 'Administrador Uno' },
    ...overrides,
});

const props = (session: unknown, refundsByGroup = { cash: 0, card: 0, transfer: 0, other: 0 }) =>
    ({
        session,
        movements: [],
        salesDetail: [],
        refundsByGroup,
        creditPaymentRows: [],
        isBlind: false,
        canClose: false,
    }) as unknown as ComponentProps<typeof Show>;

describe('closing note and closer', () => {
    it('shows the closing note', () => {
        render(<Show {...props(closed())} />);

        expect(screen.getByText(/Faltan 150 de menudo/)).toBeInTheDocument();
    });

    it('shows who closed the shift', () => {
        render(<Show {...props(closed())} />);

        expect(screen.getByText('Administrador Uno')).toBeInTheDocument();
    });
});

describe('other methods in the cash count', () => {
    it('shows the net collected by card and the refund apart', () => {
        render(<Show {...props(closed({ total_sales_card: 20000 }), { cash: 0, card: 1800, transfer: 0, other: 0 })} />);

        expect(screen.getByText('Otros métodos (neto)')).toBeInTheDocument();
        expect(screen.getByText('Devuelto por estos métodos')).toBeInTheDocument();
        expect(screen.getByText(/20\.000/, { selector: 'span.font-semibold' })).toBeInTheDocument();
    });

    it('hides the block when nothing was collected or returned by other methods', () => {
        render(<Show {...props(closed())} />);

        expect(screen.queryByText('Otros métodos (neto)')).not.toBeInTheDocument();
    });

    it('does not call net a shift closed before the totals were saved net', () => {
        render(<Show {...props(closed({ total_sales_card: 21800, totals_are_net: false }), { cash: 0, card: 1800, transfer: 0, other: 0 })} />);

        expect(screen.getByText('Otros métodos')).toBeInTheDocument();
        expect(screen.queryByText('Otros métodos (neto)')).not.toBeInTheDocument();
        expect(screen.queryByText('Devuelto por estos métodos')).not.toBeInTheDocument();
    });

    it('shows the single net sales figure the server worked out', () => {
        render(<Show {...props(closed({ net_sales: 50900 }))} />);

        expect(screen.getByText('Ventas netas de devoluciones')).toBeInTheDocument();
        expect(screen.getByText('$ 50.900')).toBeInTheDocument();
    });

    it('shows an open shift with live net totals without calling them gross', () => {
        render(
            <Show
                {...props(
                    closed({ status: 'open', closed_at: null, closed_by: null, total_sales_card: 18200, totals_are_net: true, net_sales: 18200 }),
                    { cash: 0, card: 1800, transfer: 0, other: 0 },
                )}
            />,
        );

        expect(screen.getByText('$ 18.200', { selector: 'dd' })).toBeInTheDocument();
    });
});
