import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import toast from 'react-hot-toast';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import Show from '../show';

vi.mock('@inertiajs/react', () => ({
    router: { reload: vi.fn(), visit: vi.fn() },
    Head: () => null,
    Link: 'a',
    usePage: vi.fn(() => ({ props: { business: { brand_color: '#C4686F' }, errors: page.errors } })),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/components/SaleTicket', () => ({ default: () => <div>ticket</div> }));
vi.mock('@/components/SaleReturnTicket', () => ({ default: () => <div>return-ticket</div> }));
vi.mock('@/components/sales/SaleReturnForm', () => ({ default: () => null }));
vi.mock('react-qr-code', () => ({ default: () => <svg data-testid="qr" /> }));
vi.mock('react-hot-toast', () => ({ default: { error: vi.fn(), success: vi.fn() } }));
const env = vi.hoisted(() => ({
    printer: { status: 'disconnected', selectedPrinter: null as string | null, paperWidth: 58, printReceipt: vi.fn(), printReturn: vi.fn() },
    printTicketHtml: vi.fn(),
}));
vi.mock('@/hooks/use-printer', () => ({ usePrinter: () => env.printer }));
vi.mock('@/lib/browser-print', () => ({ printTicketHtml: env.printTicketHtml }));

const permissions = vi.hoisted(() => ({ granted: [] as string[] }));
const page = vi.hoisted(() => ({ errors: {} as Record<string, string> }));
vi.mock('@/hooks/use-permissions', () => ({ usePermissions: () => ({ can: (permission: string) => permissions.granted.includes(permission) }) }));

const products = [
    { id: 1, product_id: 11, quantity: 2, price: 45000, product: { name: 'Collar de perlas Luna', tax: 0 } },
    { id: 2, product_id: 12, quantity: 1, price: 38500, product: { name: 'Aretes dorados', tax: 19 } },
];

const baseSale = {
    id: 5,
    code: 'V-1005',
    net: 128500,
    tax: 7315,
    total: 136300,
    discount_type: 'percentage',
    discount_value: 5,
    discount_amount: 6800,
    amount_paid: 150000,
    change_amount: 13700,
    payment_method: 'cash',
    date: '2026-10-08T10:00:00Z',
    status: 'completed',
    notes: 'Empaque de regalo',
    branch: { name: 'Centro' },
    client_id: 3,
    client: { name: 'María Gómez' },
    seller: { name: 'Carlos' },
    saleProducts: products,
    saleReturns: [],
};

function renderShow(sale: Record<string, unknown> = {}, props: Record<string, unknown> = {}) {
    return render(<Show sale={{ ...baseSale, ...sale } as never} canRefund {...(props as object)} />);
}

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    vi.stubGlobal('route', (name: string, id?: number) => `/${name}${id ? `/${id}` : ''}`);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((query: string) => ({
            matches: false,
            media: query,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
});

beforeEach(() => {
    vi.clearAllMocks();
    env.printer.status = 'disconnected';
    env.printer.selectedPrinter = null;
    env.printer.paperWidth = 58;
    permissions.granted = ['sales.update', 'sales.refund'];
    page.errors = {};
});

describe('Sales show', () => {
    it('leads with the total, the status and the payment method', () => {
        renderShow();

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('V-1005');
        expect(screen.getByText('Completada')).toBeInTheDocument();
        expect(screen.getAllByText('$ 136.300', { selector: '.sr-only' }).length).toBeGreaterThan(0);
        expect(screen.getByText('Efectivo · 2 productos')).toBeInTheDocument();
    });

    it('lists the products with quantity and subtotal', () => {
        renderShow();

        expect(screen.getAllByText('Collar de perlas Luna').length).toBeGreaterThan(0);
        expect(screen.getAllByText('$ 90.000').length).toBeGreaterThan(0);
        expect(screen.getAllByText('2 × $ 45.000').length).toBeGreaterThan(0);
    });

    it('shows the list price struck out and the percentage of a product sold with its promotion', () => {
        renderShow({ saleProducts: [{ ...products[0], price: 40500, list_price: 45000 }, products[1]] });

        expect(screen.getAllByText(/45\.000/, { selector: 's' }).length).toBeGreaterThan(0);
        expect(screen.getAllByText(/−\s*10\s*%/).length).toBeGreaterThan(0);
        expect(screen.queryAllByText(/38\.500/, { selector: 's' })).toHaveLength(0);
    });

    it('shows no promotion marks for a sale without list prices', () => {
        renderShow();

        expect(document.querySelectorAll('s')).toHaveLength(0);
    });

    it('breaks the amount down with discount, cash paid and change', () => {
        renderShow();

        const summary = screen.getByRole('heading', { name: 'Resumen' }).closest('section') as HTMLElement;
        expect(within(summary).getByText('Descuento (5%)')).toBeInTheDocument();
        expect(within(summary).getByText('−$ 6.800')).toBeInTheDocument();
        expect(within(summary).getByText('Pagó con')).toBeInTheDocument();
        expect(within(summary).getByText('$ 13.700')).toBeInTheDocument();
    });

    it('links the client to its page and shows notes', () => {
        renderShow();

        expect(screen.getByRole('link', { name: 'María Gómez' })).toHaveAttribute('href', '/clients.show/3?fromSale=5');
        expect(screen.getByText('Empaque de regalo')).toBeInTheDocument();
    });

    it('lets users with permission edit and disables it otherwise', () => {
        renderShow();
        expect(screen.getByRole('link', { name: 'Editar' })).toHaveAttribute('href', '/sales.edit/5');

        permissions.granted = [];
        renderShow();
        expect(screen.getByRole('button', { name: 'Editar' })).toBeDisabled();
    });

    it('offers a return only to who may register it', () => {
        const { unmount } = renderShow();
        expect(screen.getByRole('button', { name: 'Devolución' })).toBeEnabled();
        unmount();

        renderShow({}, { canRefund: false });
        expect(screen.queryByRole('button', { name: 'Devolución' })).not.toBeInTheDocument();
    });

    it('hides the return on the sale of another seller even for who holds the permission', () => {
        renderShow({}, { canRefund: false });

        expect(screen.queryByRole('button', { name: 'Devolución' })).not.toBeInTheDocument();
    });

    it('falls back to the permission when the page sends no canRefund', () => {
        renderShow({}, { canRefund: undefined });
        expect(screen.getByRole('button', { name: 'Devolución' })).toBeInTheDocument();
    });

    it('prints through the browser, with the paper width of this computer, when QZ Tray is not connected', async () => {
        env.printer.paperWidth = 80;
        renderShow();

        const button = screen.getByRole('button', { name: 'Imprimir' });
        expect(button).toBeEnabled();
        fireEvent.click(button);

        await waitFor(() => expect(env.printTicketHtml).toHaveBeenCalledTimes(1));
        expect(env.printTicketHtml).toHaveBeenCalledWith('<div>ticket</div>', 80);
        expect(env.printer.printReceipt).not.toHaveBeenCalled();
    });

    it('prints through QZ Tray, not the browser, when it is connected with a printer', async () => {
        env.printer.status = 'connected';
        env.printer.selectedPrinter = 'POS-58';
        env.printer.printReceipt.mockResolvedValue(undefined);
        renderShow();

        fireEvent.click(screen.getByRole('button', { name: 'Imprimir' }));

        await waitFor(() => expect(env.printer.printReceipt).toHaveBeenCalledWith(5));
        expect(env.printTicketHtml).not.toHaveBeenCalled();
    });

    it('prints through the browser when QZ Tray is connected but no printer was chosen', async () => {
        env.printer.status = 'connected';
        renderShow();

        fireEvent.click(screen.getByRole('button', { name: 'Imprimir' }));

        await waitFor(() => expect(env.printTicketHtml).toHaveBeenCalledTimes(1));
        expect(env.printer.printReceipt).not.toHaveBeenCalled();
    });

    it('says what went wrong when the browser could not print', async () => {
        env.printTicketHtml.mockRejectedValueOnce(new Error('No se pudo preparar la impresión.'));
        renderShow();

        fireEvent.click(screen.getByRole('button', { name: 'Imprimir' }));

        await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Error al imprimir: No se pudo preparar la impresión.'));
    });

    it('opens the return receipt to print it from the browser when QZ Tray is not connected', async () => {
        renderShow({
            saleReturns: [
                {
                    id: 1,
                    reason: 'Talla',
                    created_at: '2026-10-08T12:00:00Z',
                    products: [{ id: 11, name: 'Collar', pivot: { quantity: 1, refund_amount: '42750.00' } }],
                },
            ],
        });

        const returns = screen.getByRole('heading', { name: 'Devoluciones' }).closest('section') as HTMLElement;
        fireEvent.click(within(returns).getByRole('button', { name: 'Imprimir' }));

        expect(await screen.findByText('Recibo de devolución')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Imprimir desde el navegador' }));

        await waitFor(() => expect(env.printTicketHtml).toHaveBeenCalledWith('<div>return-ticket</div>', 58));
        expect(env.printer.printReturn).not.toHaveBeenCalled();
    });

    it('opens the invoice preview', () => {
        renderShow();

        fireEvent.click(screen.getByRole('button', { name: 'Ver factura' }));

        expect(screen.getByRole('dialog', { name: 'Vista previa de la factura' })).toBeInTheDocument();
    });

    it('summarises returns with the net value and marks returned items', () => {
        renderShow({
            saleReturns: [
                {
                    id: 1,
                    reason: 'Talla incorrecta',
                    created_at: '2026-10-08T12:00:00Z',
                    products: [{ id: 11, name: 'Collar de perlas Luna', pivot: { quantity: 1, effective_price: 45000, refund_amount: '42750.00' } }],
                },
            ],
        });

        const returns = screen.getByRole('heading', { name: 'Devoluciones' }).closest('section') as HTMLElement;
        expect(within(returns).getByText('−$ 42.750')).toBeInTheDocument();
        expect(within(returns).getByText('Se devolvieron $ 42.750')).toBeInTheDocument();
        expect(within(returns).getByText('Talla incorrecta')).toBeInTheDocument();
        expect(screen.getAllByText('Devuelto: 1 uds').length).toBeGreaterThan(0);

        // The hero and the summary show what the sale is worth now, keeping what was charged.
        expect(screen.getAllByText('Total neto').length).toBeGreaterThan(0);
        expect(screen.getAllByText('$ 93.550', { selector: '.sr-only' }).length).toBeGreaterThan(0);
        expect(screen.getByText('Total cobrado')).toBeInTheDocument();
        expect(screen.getByText('Devolución parcial')).toBeInTheDocument();
    });

    it('disables the return button when everything was already returned', () => {
        renderShow({
            saleReturns: [
                {
                    id: 1,
                    reason: null,
                    created_at: '2026-10-08T12:00:00Z',
                    products: [
                        { id: 11, name: 'Collar', pivot: { quantity: 2 } },
                        { id: 12, name: 'Aretes', pivot: { quantity: 1 } },
                    ],
                },
            ],
        });

        expect(screen.getByRole('button', { name: 'Devolución' })).toBeDisabled();
        expect(screen.getByText('Sin motivo')).toBeInTheDocument();
    });

    it('shows no actions and flags a deleted sale', () => {
        renderShow({ status: 'cancelled' }, { deleted: true });

        expect(screen.getByText('Eliminada')).toBeInTheDocument();
        expect(screen.getByText('Cancelada')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Devolución' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Ver factura' })).not.toBeInTheDocument();
    });

    it('shows the audit trail only with permission', () => {
        const logs = [
            {
                id: 1,
                action: 'updated',
                field_changed: 'status',
                old_value: 'pending',
                new_value: 'completed',
                created_at: '2026-10-08T12:00:00Z',
                user: { name: 'Ana' },
            },
        ];

        renderShow({}, { auditLogs: logs });
        expect(screen.queryByRole('heading', { name: 'Auditoría' })).not.toBeInTheDocument();

        permissions.granted = ['sales.view_audit'];
        renderShow({}, { auditLogs: logs });
        expect(screen.getByRole('heading', { name: 'Auditoría' })).toBeInTheDocument();
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('names who wrote the quote when somebody else charged it', () => {
        renderShow({ quoted_by: 'Juan' });

        expect(screen.getByText('Cotizada por').parentElement).toHaveTextContent('Juan');
    });

    it('survives a sale without products or client', () => {
        renderShow({ saleProducts: [], client: null, client_id: 0, seller: null, notes: null });

        expect(screen.getAllByText('Sin productos registrados').length).toBeGreaterThan(0);
        expect(screen.getByText('Cliente')).toBeInTheDocument();
    });

    it('shows the abonos, what was paid and the balance of a sale made on credit', () => {
        permissions.granted = ['credits.view'];
        renderShow({
            credit_sale_id: 9,
            credit: {
                code: 'CR-01-00009',
                status: 'active',
                total: 136300,
                paid: 9000,
                balance: 127300,
                due_date: '2027-01-15',
                payments: [
                    { id: 1, amount: 5000, method: 'cash', date: '2026-12-28' },
                    { id: 2, amount: 4000, method: 'nequi', date: '2026-12-29' },
                ],
            },
        });

        const panel = screen.getByRole('heading', { name: 'Crédito' }).closest('section') as HTMLElement;
        expect(within(panel).getByRole('link', { name: 'CR-01-00009' })).toHaveAttribute('href', '/credits.show/9');
        expect(within(panel).getByText('$ 5.000')).toBeInTheDocument();
        expect(within(panel).getByText('$ 4.000')).toBeInTheDocument();
        expect(within(panel).getByText('Abonado').nextSibling).toHaveTextContent('$ 9.000');
        expect(within(panel).getByText('Saldo').nextSibling).toHaveTextContent('$ 127.300');
        expect(within(panel).getByText('Fecha límite')).toBeInTheDocument();
        expect(within(panel).queryByText('Total del crédito')).toBeNull();
    });

    it('drops the agreed date once the credit is paid and names the credit total when it differs from the sale', () => {
        renderShow({
            credit_sale_id: 9,
            credit: { code: 'CR-01-00009', status: 'completed', total: 120000, paid: 120000, balance: 0, due_date: '2027-01-15', payments: [] },
        });

        const panel = screen.getByRole('heading', { name: 'Crédito' }).closest('section') as HTMLElement;
        expect(within(panel).queryByText('Fecha límite')).toBeNull();
        expect(within(panel).getByText('Total del crédito')).toBeInTheDocument();
        expect(within(panel).getByText('CR-01-00009').tagName).not.toBe('A');
    });

    it('has no credit panel on an ordinary sale', () => {
        renderShow({ credit: null });

        expect(screen.queryByRole('heading', { name: 'Crédito' })).toBeNull();
    });

    it('disables editing for a sale linked to a credit and says why', () => {
        permissions.granted = ['sales.update', 'credits.view'];
        renderShow({ credit_sale_id: 9 });

        expect(screen.getByRole('button', { name: 'Editar' })).toBeDisabled();
        expect(screen.queryByRole('link', { name: 'Editar' })).not.toBeInTheDocument();
        expect(screen.getByText(/vinculada a un crédito/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir a créditos' })).toHaveAttribute('href', '/credits.index');
    });

    it('does not offer the credits link without permission', () => {
        renderShow({ credit_sale_id: 9 });

        expect(screen.queryByRole('link', { name: 'Ir a créditos' })).not.toBeInTheDocument();
    });

    it('shows the server message when editing was refused', () => {
        page.errors = { credit: 'Esta venta está vinculada a un crédito. Adminístrala desde el módulo de créditos.' };
        renderShow();

        expect(toast.error).toHaveBeenCalledWith('Esta venta está vinculada a un crédito. Adminístrala desde el módulo de créditos.');
    });

    it('shows the lots each product left from only when they are sent', () => {
        renderShow(
            {},
            {
                lots: {
                    11: [
                        { batch_number: 'A12', expires_at: '2027-03-01', quantity: 1 },
                        { batch_number: 'B07', expires_at: null, quantity: 1 },
                    ],
                },
            },
        );

        expect(screen.getAllByText('Lote A12 × 1 · B07 × 1').length).toBeGreaterThan(0);
        cleanup();

        renderShow();
        expect(screen.queryByText(/^Lote /)).not.toBeInTheDocument();
    });
});
