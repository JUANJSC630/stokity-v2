/**
 * Characterization tests for the POS: they pin what the page does TODAY with money (totals, discounts,
 * validations and the exact payloads sent to the server) so a visual redesign cannot change it silently.
 * They deliberately assert current behavior, not ideal behavior.
 */
import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import toast from 'react-hot-toast';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import PosIndex from '../index';

const page = vi.hoisted(() => ({
    flash: {} as Record<string, unknown>,
    moduleConfig: {} as Record<string, boolean>,
    includesVat: false,
    permissions: [
        'credits.create',
        'pos.apply_discount',
        'sales.manage_pending',
        'cash_sessions.open',
        'cash_sessions.movements',
        'cash_sessions.close',
    ] as string[],
    play: vi.fn(),
    printer: {} as Record<string, unknown>,
    userId: 7,
}));

vi.mock('@inertiajs/react', () => ({
    router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn(), visit: vi.fn() },
    Head: () => null,
    usePage: vi.fn(() => ({
        props: {
            auth: { user: { id: page.userId, branch_id: 1 }, permissions: page.permissions },
            flash: page.flash,
            business: { module_config: page.moduleConfig, brand_color: '#C4686F', prices_include_vat: page.includesVat },
        },
    })),
}));
vi.mock('@/layouts/app-layout', () => ({
    default: ({ children, headerActions }: { children: ReactNode; headerActions?: ReactNode }) => (
        <div>
            <div data-testid="header-actions">{headerActions}</div>
            {children}
        </div>
    ),
}));
vi.mock('react-hot-toast', () => ({ default: Object.assign(vi.fn(), { error: vi.fn(), success: vi.fn(), dismiss: vi.fn() }) }));
vi.mock('@/hooks/use-polling', () => ({ usePolling: vi.fn() }));
vi.mock('@/hooks/use-sound', () => ({ useSound: () => ({ play: page.play }) }));
vi.mock('@/hooks/use-printer', () => ({
    usePrinter: () => ({
        status: 'unavailable',
        printers: [],
        selectedPrinter: '',
        autoPrint: false,
        connect: vi.fn(),
        setSelectedPrinter: vi.fn(),
        printReceipt: vi.fn().mockResolvedValue(undefined),
        ...page.printer,
    }),
}));
vi.mock('@/components/pos/client-picker', () => ({
    ClientPicker: ({
        clients,
        value,
        onChange,
        disabled,
    }: {
        clients: { id: number; name: string }[];
        value: string;
        onChange: (id: string) => void;
        disabled?: boolean;
    }) => (
        <select aria-label="Cliente" value={value} disabled={disabled} onChange={(event) => onChange(event.target.value)}>
            {clients.map((client) => (
                <option key={client.id} value={client.id}>
                    {client.name}
                </option>
            ))}
        </select>
    ),
}));
vi.mock('@/components/PaymentMethodSelect', () => ({
    default: ({ onValueChange }: { onValueChange: (value: string) => void }) => (
        <div>
            <button type="button" onClick={() => onValueChange('cash')}>
                método-efectivo
            </button>
            <button type="button" onClick={() => onValueChange('transfer')}>
                método-transferencia
            </button>
        </div>
    ),
}));
vi.mock('@/components/ui/select', () => ({
    Select: ({
        value,
        onValueChange,
        disabled,
        children,
    }: {
        value?: string;
        onValueChange?: (v: string) => void;
        disabled?: boolean;
        children: ReactNode;
    }) => (
        <select value={value} disabled={disabled} onChange={(e) => onValueChange?.(e.target.value)}>
            {children}
        </select>
    ),
    SelectTrigger: () => null,
    SelectValue: () => null,
    SelectContent: ({ children }: { children: ReactNode }) => <>{children}</>,
    SelectItem: ({ value, children }: { value: string; children: ReactNode }) => <option value={value}>{children}</option>,
}));

const products = [
    {
        id: 11,
        name: 'Collar de perlas Luna',
        code: 'COL-001',
        sale_price: 45000,
        tax: 0,
        stock: 12,
        type: 'producto',
        variable_price: false,
        image_url: '',
    },
    { id: 12, name: 'Aretes dorados', code: 'ARE-014', sale_price: 38500, tax: 19, stock: 3, type: 'producto', variable_price: false, image_url: '' },
    { id: 13, name: 'Pulsera agotada', code: 'PUL-032', sale_price: 12000, tax: 0, stock: 0, type: 'producto', variable_price: false, image_url: '' },
    {
        id: 14,
        name: 'Arreglo de joyería',
        code: 'SRV-001',
        sale_price: 20000,
        tax: 0,
        stock: 0,
        type: 'servicio',
        variable_price: true,
        image_url: '',
    },
];

const clients = [
    { id: 1, name: 'Consumidor Final', document: '222222222', is_wholesale: false, wholesale_discount_pct: null },
    { id: 2, name: 'Mayorista Ltda', document: '900100200', is_wholesale: true, wholesale_discount_pct: '15.00' },
    { id: 3, name: 'Ana Pérez', document: '1000200300', is_wholesale: false, wholesale_discount_pct: null },
];

const openSession = {
    id: 5,
    branch_id: 1,
    opened_by_user_id: 7,
    closed_by_user_id: null,
    status: 'open',
    opening_amount: 100000,
    opening_notes: null,
    opened_at: new Date().toISOString(),
    closing_amount_declared: null,
    closing_notes: null,
    closed_at: null,
    total_sales_cash: 0,
};

const pendingSale = {
    id: 90,
    code: '202610090000123456',
    client_id: '3',
    client_name: 'Ana Pérez',
    discount_type: 'percentage' as const,
    discount_value: 10,
    product_count: 1,
    net: 45000,
    total: 40500,
    notes: null,
    created_at: '2026-10-09T10:00:00Z',
    products: [
        { product_id: 11, product_name: 'Collar de perlas Luna', quantity: 1, price: 45000, subtotal: 45000, tax: 0, stock: 12, image_url: null },
    ],
};

function renderPos(overrides: Partial<React.ComponentProps<typeof PosIndex>> = {}) {
    return render(
        <PosIndex
            branches={[{ id: 1, name: 'Centro' } as never]}
            clients={clients as never}
            categories={[{ id: 1, name: 'Collares' }]}
            pendingSalesCount={0}
            currentSession={openSession as never}
            requireCashSession={false}
            discountCap={100}
            {...overrides}
        />,
    );
}

const normalize = (text: string | null | undefined) => (text ?? '').replace(/\s/g, ' ');
const hasText = (text: string) => (_: string, node: Element | null) => normalize(node?.textContent) === text && node?.children.length === 0;

async function search(term: string) {
    fireEvent.change(screen.getByLabelText('Buscar producto'), { target: { value: term } });
}

async function addProduct(term: string, name: string) {
    await search(term);
    fireEvent.click(await screen.findByRole('button', { name: new RegExp(`Agregar ${name}`) }, { timeout: 2000 }));
}

const receivedInput = () => screen.getByText('Recibido:').parentElement!.querySelector('input') as HTMLInputElement;
const priceModalInput = () => screen.getByRole('textbox', { name: 'Precio del servicio' }) as HTMLInputElement;
const submitButton = () => screen.getByRole('button', { name: /Cobrar|Procesando/ });
const discountSelect = () => screen.getAllByRole('combobox').find((s) => within(s).queryByText('Ninguno')) as HTMLSelectElement;
const clientSelect = () => screen.getAllByRole('combobox').find((s) => within(s).queryByText('Mayorista Ltda')) as HTMLSelectElement;

function lastPost() {
    const calls = vi.mocked(router.post).mock.calls;
    const [url, data, options] = calls[calls.length - 1] as unknown as [
        string,
        Record<string, unknown>,
        { onSuccess?: (page: unknown) => void; onError?: (e: Record<string, string>) => void; onFinish?: () => void },
    ];
    return { url, data, options };
}

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    vi.stubGlobal('IntersectionObserver', NoopObserver);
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
    Element.prototype.scrollIntoView = vi.fn();
    Element.prototype.hasPointerCapture = vi.fn(() => false);
});

const defaultMethods = [
    { id: 1, name: 'Efectivo', code: 'cash', description: null, is_active: true, sort_order: 1 },
    { id: 2, name: 'Nequi', code: 'nequi', description: null, is_active: true, sort_order: 2 },
    { id: 3, name: 'Transferencia', code: 'transfer', description: null, is_active: true, sort_order: 3 },
];

const activeMethods = [...defaultMethods];

beforeEach(() => {
    vi.clearAllMocks();
    sessionStorage.clear();
    localStorage.clear();
    activeMethods.splice(0, activeMethods.length, ...defaultMethods);
    page.flash = {};
    page.moduleConfig = {};
    page.includesVat = false;
    page.permissions = [
        'credits.create',
        'pos.apply_discount',
        'sales.manage_pending',
        'cash_sessions.open',
        'cash_sessions.movements',
        'cash_sessions.close',
    ];
    page.printer = {};
    page.userId = 7;
    window.history.replaceState({}, '', '/pos');
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            if (String(url).includes('sales.pending')) return { ok: true, json: async () => [pendingSale] };
            if (String(url).includes('payment-methods')) return { ok: true, json: async () => activeMethods };
            return { ok: true, json: async () => products };
        }),
    );
});

describe('POS: cart and totals', () => {
    it('starts with an empty cart and the charge button disabled', () => {
        renderPos();

        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
        expect(submitButton()).toBeDisabled();
    });

    it('adds a product and charges its price with no tax', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');

        expect(screen.getByLabelText('Cantidad de Collar de perlas Luna')).toHaveValue('1');
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.000');
        expect(screen.queryByText('Impuesto')).not.toBeInTheDocument();
    });

    it('adds the tax of the product on top of the subtotal', async () => {
        renderPos();
        await addProduct('ar', 'Aretes dorados');

        expect(screen.getAllByText(hasText('$ 38.500'), { selector: 'span' }).length).toBeGreaterThan(0);
        expect(screen.getByText('Impuesto')).toBeInTheDocument();
        expect(screen.getAllByText(hasText('$ 7.315'), { selector: 'span' }).length).toBeGreaterThan(0);
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.815');
    });

    it('charges the price as it is when the business prices with the IVA included, and shows the base and the IVA inside it', async () => {
        page.includesVat = true;
        renderPos();
        await addProduct('ar', 'Aretes dorados');

        expect(screen.getByText('Base sin IVA')).toBeInTheDocument();
        expect(screen.getByText('IVA incluido')).toBeInTheDocument();
        expect(screen.queryByText('Impuesto')).not.toBeInTheDocument();
        expect(screen.getAllByText(hasText('$ 32.353'), { selector: 'span' }).length).toBeGreaterThan(0);
        expect(screen.getAllByText(hasText('$ 6.147'), { selector: 'span' }).length).toBeGreaterThan(0);
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 38.500');
    });

    it('takes the discount of a business that prices with the IVA included off the price, not off the price plus IVA', async () => {
        page.includesVat = true;
        renderPos();
        await addProduct('ar', 'Aretes dorados');
        fireEvent.change(discountSelect(), { target: { value: 'percentage' } });
        fireEvent.change(screen.getAllByPlaceholderText('0').find((i) => (i as HTMLInputElement).type === 'number') as HTMLInputElement, {
            target: { value: '10' },
        });

        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 34.650');
    });

    it('sums the quantity of the same product and stops at its stock', async () => {
        renderPos();
        await addProduct('ar', 'Aretes dorados');

        const more = screen.getByLabelText('Aumentar cantidad de Aretes dorados');
        fireEvent.click(more);
        fireEvent.click(more);

        expect(screen.getByLabelText('Cantidad de Aretes dorados')).toHaveValue('3');
        expect(more).toBeDisabled();
    });

    it('refuses a product with no stock', async () => {
        renderPos();
        await search('pu');
        const button = await screen.findByRole('button', { name: /Agregar Pulsera agotada/ }, { timeout: 2000 });

        expect(button).toBeDisabled();
    });

    it('adds the first result with Enter while the search box is focused (it is focused on load)', async () => {
        renderPos();
        await search('co');
        await screen.findByRole('button', { name: /Agregar Collar de perlas Luna/ }, { timeout: 2000 });

        expect(screen.getByLabelText('Buscar producto')).toHaveFocus();
        fireEvent.keyDown(window, { key: 'Enter' });

        expect(await screen.findByLabelText('Cantidad de Collar de perlas Luna', undefined, { timeout: 3000 })).toBeInTheDocument();
    });

    it('moves between the results with the arrows and adds the highlighted one with Enter', async () => {
        renderPos();
        await search('a');
        await screen.findByRole('button', { name: /Agregar Aretes dorados/ }, { timeout: 2000 });
        // The list starts on its first product from an effect that runs just after the results are drawn: let it run
        // before moving, or on a busy machine it can overwrite the first arrow.
        await act(async () => {
            await new Promise((resolve) => setTimeout(resolve, 0));
        });
        expect(screen.getAllByRole('button', { name: /^Agregar .* al carrito/ })[0]).toHaveAttribute('aria-current', 'true');

        fireEvent.keyDown(window, { key: 'ArrowDown' });
        fireEvent.keyDown(window, { key: 'ArrowDown' });
        fireEvent.keyDown(window, { key: 'ArrowUp' });
        expect(screen.getAllByRole('button', { name: /^Agregar .* al carrito/ })[1]).toHaveAttribute('aria-current', 'true');

        fireEvent.keyDown(window, { key: 'Enter' });

        expect(await screen.findByLabelText(`Cantidad de ${products[1].name}`, undefined, { timeout: 3000 })).toHaveValue('1');
        expect(screen.queryByLabelText(`Cantidad de ${products[0].name}`)).not.toBeInTheDocument();
    });

    it('adds the scanned product when Enter arrives before the search answers, as barcode scanners do', async () => {
        renderPos();
        await search('COL-001');
        fireEvent.keyDown(window, { key: 'Enter' });

        expect(await screen.findByLabelText('Cantidad de Collar de perlas Luna', undefined, { timeout: 3000 })).toHaveValue('1');
    });

    it('does not add the results of a previous search when Enter comes with a new code', async () => {
        renderPos();
        await search('co');
        await screen.findByRole('button', { name: /Agregar Collar de perlas Luna/ }, { timeout: 2000 });

        vi.mocked(fetch).mockImplementation(async () => ({ ok: true, json: async () => [products[1]] }) as unknown as Response);
        await search('ARE-014');
        fireEvent.keyDown(window, { key: 'Enter' });

        expect(await screen.findByLabelText('Cantidad de Aretes dorados', undefined, { timeout: 3000 })).toHaveValue('1');
        expect(screen.queryByLabelText('Cantidad de Collar de perlas Luna')).not.toBeInTheDocument();
    });

    it('warns when a scanned code finds nothing, instead of adding anything', async () => {
        vi.mocked(fetch).mockImplementation(async () => ({ ok: true, json: async () => [] }) as unknown as Response);
        renderPos();
        await search('NO-EXISTE');
        fireEvent.keyDown(window, { key: 'Enter' });

        await waitFor(() => expect(toast.error).toHaveBeenCalledWith('No se encontró «NO-EXISTE»', expect.anything()));
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('removes a line when its quantity goes down to zero or with the trash button', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');

        fireEvent.click(screen.getByLabelText('Disminuir cantidad de Collar de perlas Luna'));

        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();

        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByLabelText('Eliminar Collar de perlas Luna del carrito'));
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('refuses a typed quantity above the stock and keeps charging the last valid one', async () => {
        renderPos();
        await addProduct('ar', 'Aretes dorados');
        const box = screen.getByLabelText('Cantidad de Aretes dorados');

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '99' } });

        expect(box).toHaveValue('99');
        expect(screen.getByRole('alert')).toHaveTextContent('Solo hay 3 disponibles');
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.815');

        fireEvent.change(box, { target: { value: '' } });
        fireEvent.change(box, { target: { value: '2' } });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 91.630');
    });

    it('does not charge while a quantity is shown in red', async () => {
        renderPos();
        await addProduct('ar', 'Aretes dorados');
        fireEvent.click(screen.getByRole('button', { name: 'método-efectivo' }));
        fireEvent.change(receivedInput(), { target: { value: '100000' } });
        const box = screen.getByLabelText('Cantidad de Aretes dorados');

        fireEvent.focus(box);
        fireEvent.change(box, { target: { value: '' } });
        fireEvent.blur(box);
        fireEvent.click(submitButton());

        expect(toast.error).toHaveBeenCalledWith('Corrige la cantidad marcada en rojo antes de continuar');
        expect(router.post).not.toHaveBeenCalled();

        fireEvent.keyDown(box, { key: 'Escape' });
        fireEvent.click(submitButton());

        expect(router.post).toHaveBeenCalledTimes(1);
        expect((lastPost().data.products as Array<{ quantity: number }>)[0].quantity).toBe(1);
    });

    it('asks for the price of a variable-price service, prefilled with the catalog price, and rejects zero', async () => {
        renderPos();
        await addProduct('ar', 'Arreglo de joyería');

        expect(screen.getByText('Precio del servicio')).toBeInTheDocument();
        expect(priceModalInput().value.replace(/\D/g, '')).toBe('20000');

        fireEvent.change(priceModalInput(), { target: { value: '' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar' }));

        expect(toast.error).toHaveBeenCalledWith('Ingresa un precio válido');
        expect(screen.queryByLabelText('Cantidad de Arreglo de joyería')).not.toBeInTheDocument();
    });

    it('adds a variable-price service at the price the cashier types', async () => {
        renderPos();
        await addProduct('ar', 'Arreglo de joyería');

        fireEvent.change(priceModalInput(), { target: { value: '35000' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar' }));

        expect(await screen.findByLabelText('Cantidad de Arreglo de joyería')).toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 35.000');
    });
});

describe('POS: discounts', () => {
    async function withCollar() {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
    }

    it('applies a percentage discount to the gross amount', async () => {
        await withCollar();

        fireEvent.change(discountSelect(), { target: { value: 'percentage' } });
        fireEvent.change(screen.getAllByPlaceholderText('0').find((i) => (i as HTMLInputElement).type === 'number') as HTMLInputElement, {
            target: { value: '10' },
        });

        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 40.500');
        expect(screen.getByText(/− \$\s4\.500/)).toBeInTheDocument();
    });

    it('does not accept a fixed discount above the sale: it explains why and does not let it be charged', async () => {
        await withCollar();

        fireEvent.change(discountSelect(), { target: { value: 'fixed' } });
        const amount = screen
            .getAllByPlaceholderText('0')
            .find((i) => (i as HTMLInputElement).type === 'text' && !(i as HTMLInputElement).value) as HTMLInputElement;
        fireEvent.change(amount, { target: { value: '999999' } });

        expect(screen.getByRole('alert')).toHaveTextContent('no puede ser mayor al total de la venta');
        expect(submitButton()).toBeDisabled();
        expect(screen.queryByText(/− \$/)).not.toBeInTheDocument();
    });

    it('applies the wholesale percentage of the selected client and clears it for the others', async () => {
        await withCollar();

        fireEvent.change(clientSelect(), { target: { value: '2' } });
        expect(screen.getByText('Cliente mayorista · 15% aplicado')).toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 38.250');

        fireEvent.change(clientSelect(), { target: { value: '3' } });
        expect(screen.queryByText(/Cliente mayorista/)).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.000');
    });
});

describe('POS: charging', () => {
    async function withCollar() {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
    }

    it('requires a payment method when none is active', async () => {
        activeMethods.length = 0;
        await withCollar();

        fireEvent.click(submitButton());

        expect(toast.error).toHaveBeenCalledWith('Selecciona un método de pago');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('refuses cash that does not cover the total', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-efectivo' }));
        fireEvent.change(receivedInput(), { target: { value: '40000' } });

        fireEvent.click(submitButton());

        expect(toast.error).toHaveBeenCalledWith('El monto recibido es menor al total');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('shows the change once the cash covers the total', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-efectivo' }));

        fireEvent.change(receivedInput(), { target: { value: '50000' } });

        const change = screen.getByText('Cambio:').parentElement as HTMLElement;
        expect(normalize(change.textContent)).toContain('$ 5.000');
    });

    it('fills the exact amount and the suggested bills', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-efectivo' }));

        fireEvent.click(screen.getByRole('button', { name: /Pago exacto/ }));
        expect(receivedInput()).toHaveValue('45.000');

        fireEvent.click(screen.getByRole('button', { name: '50.000' }));
        expect(receivedInput()).toHaveValue('50.000');
    });

    it('sends a cash sale with every field the server expects', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-efectivo' }));
        fireEvent.change(receivedInput(), { target: { value: '50000' } });

        fireEvent.click(submitButton());

        const { url, data } = lastPost();
        expect(url).toBe('/sales.store');
        expect(data).toMatchObject({
            source: 'pos',
            branch_id: '1',
            client_id: '1',
            seller_id: '7',
            net: '45000.00',
            total: '45000.00',
            amount_paid: '50000.00',
            change_amount: '5000.00',
            payment_method: 'cash',
            status: 'completed',
            discount_type: 'none',
            discount_value: '0',
            notes: '',
            products: [{ id: 11, quantity: 1, price: 45000, subtotal: 45000 }],
        });
        expect(String(data.date)).toMatch(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/);
    });

    it('sends a non-cash sale as paid in full with no change', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));

        fireEvent.click(submitButton());

        expect(lastPost().data).toMatchObject({ payment_method: 'transfer', amount_paid: '45000.00', change_amount: '0', total: '45000.00' });
    });

    it('sends the discount and the wholesale client as they are on screen', async () => {
        await withCollar();
        fireEvent.change(clientSelect(), { target: { value: '2' } });
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));

        fireEvent.click(submitButton());

        expect(lastPost().data).toMatchObject({
            client_id: '2',
            discount_type: 'percentage',
            discount_value: '15',
            total: '38250.00',
            net: '45000.00',
        });
    });

    it('charges only once when F9 is pressed twice in a row', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));

        fireEvent.keyDown(window, { key: 'F9' });
        fireEvent.keyDown(window, { key: 'F9' });

        expect(router.post).toHaveBeenCalledTimes(1);
    });

    it('blocks the sale and opens the cash session form when the business requires an open cash register', async () => {
        renderPos({ currentSession: null, requireCashSession: true });

        expect(screen.getAllByText('Abrir caja').length).toBeGreaterThan(0);
        expect(screen.getByText('Debes abrir la caja antes de realizar ventas.')).toBeInTheDocument();
    });

    it('clears the cart, the payment and the client after a successful sale', async () => {
        await withCollar();
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        await act(async () => {
            lastPost().options.onSuccess?.({ props: { flash: { last_sale_id: 77, last_sale_code: 'V-77' } } });
            lastPost().options.onFinish?.();
        });

        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
        expect(clientSelect().value).toBe('1');
        expect(toast.success).toHaveBeenCalled();
    });

    it('keeps the cart when the server rejects the sale and reports every error', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        await act(async () => {
            lastPost().options.onError?.({ stock: 'Sin stock suficiente.' });
            lastPost().options.onFinish?.();
        });

        expect(toast.error).toHaveBeenCalledWith('Sin stock suficiente.', { id: 'pos-error-0' });
        expect(screen.getByLabelText('Cantidad de Collar de perlas Luna')).toBeInTheDocument();
        expect(submitButton()).toBeEnabled();
    });
});

describe('POS: faster checkout', () => {
    async function withCollar() {
        const view = renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        return view;
    }

    it('charges the exact amount with F9 when nothing was typed as received', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-efectivo' }));

        fireEvent.keyDown(window, { key: 'F9' });

        expect(lastPost().data).toMatchObject({ payment_method: 'cash', amount_paid: '45000.00', change_amount: '0.00', total: '45000.00' });
    });

    it('shows a single message per sale, which the next sale replaces', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        await act(async () => {
            lastPost().options.onSuccess?.({
                props: { flash: { last_sale_id: 77, last_sale_code: 'V-77', success: 'Venta registrada exitosamente.' } },
            });
        });

        expect(toast.success).toHaveBeenCalledTimes(1);
        expect(toast.success).toHaveBeenCalledWith(expect.any(Function), expect.objectContaining({ id: 'pos-sale' }));
    });

    it('leaves the message of a saved quote to the server', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: /Guardar cotización/ }));

        await act(async () => lastPost().options.onSuccess?.({ props: { flash: { success: 'Cotización guardada exitosamente.' } } }));

        expect(toast.success).not.toHaveBeenCalled();
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('sends the notes with the sale and clears them after it', async () => {
        await withCollar();
        fireEvent.click(screen.getByRole('button', { name: 'Agregar nota' }));
        fireEvent.change(screen.getByLabelText('Nota de la venta'), { target: { value: 'Entregar a domicilio' } });
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());
        expect(lastPost().data).toMatchObject({ notes: 'Entregar a domicilio' });

        await act(async () => lastPost().options.onSuccess?.({ props: { flash: { last_sale_id: 77 } } }));
        await addProduct('co', 'Collar de perlas Luna');
        expect(screen.getByRole('button', { name: 'Agregar nota' })).toBeInTheDocument();
    });

    it('refreshes the stock after a rejected sale, marks the line and does not charge until it is fixed', async () => {
        await withCollar();
        fireEvent.click(screen.getByLabelText('Aumentar cantidad de Collar de perlas Luna'));
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());
        vi.mocked(fetch).mockResolvedValue({ ok: true, json: async () => [{ ...products[0], stock: 1 }] } as unknown as Response);

        await act(async () => {
            lastPost().options.onError?.({ stock: 'sin stock' });
            lastPost().options.onFinish?.();
        });

        expect(await screen.findByText(/Solo hay 1 disponible\. Corrígela o quita el producto/)).toBeInTheDocument();
        fireEvent.click(submitButton());
        expect(router.post).toHaveBeenCalledTimes(1);

        fireEvent.click(screen.getByLabelText('Disminuir cantidad de Collar de perlas Luna'));
        fireEvent.click(submitButton());
        expect(router.post).toHaveBeenCalledTimes(2);
    });
});

describe('POS: unfinished sale kept in the tab', () => {
    const savedKeys = () => Object.keys(sessionStorage).filter((key) => key.startsWith('stokity_pos_cart:'));
    const saved = () => JSON.parse(sessionStorage.getItem(savedKeys()[0]) ?? 'null');

    async function leaveUnfinished() {
        const view = renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByLabelText('Aumentar cantidad de Collar de perlas Luna'));
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        view.unmount();
    }

    it('comes back after a reload with the client, and with the price and the stock of now', async () => {
        await leaveUnfinished();
        vi.mocked(fetch).mockResolvedValue({ ok: true, json: async () => [{ ...products[0], sale_price: 50000, stock: 2 }] } as unknown as Response);

        renderPos();

        expect(await screen.findByLabelText('Cantidad de Collar de perlas Luna')).toHaveValue('2');
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 100.000');
        expect(screen.getByLabelText('Aumentar cantidad de Collar de perlas Luna')).toBeDisabled();
        expect(clientSelect().value).toBe('3');
    });

    it('writes only ids, never the name, the document or the notes', async () => {
        const view = renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar nota' }));
        fireEvent.change(screen.getByLabelText('Nota de la venta'), { target: { value: 'Llamar a Ana' } });
        view.unmount();

        expect(saved()).toEqual({
            lines: [{ id: 11, quantity: 1 }],
            clientId: '3',
            discountType: 'none',
            discountValue: '0',
            pendingId: null,
            sending: false,
            lastSaleId: null,
        });
    });

    it('is not shown to another user, who erases it by opening the POS', async () => {
        await leaveUnfinished();
        page.userId = 8;

        renderPos();

        await waitFor(() => expect(savedKeys()).toEqual([]));
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('is forgotten once the sale is charged', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        await waitFor(() => expect(savedKeys()).toHaveLength(1));
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        await act(async () => lastPost().options.onSuccess?.({ props: { flash: { last_sale_id: 77 } } }));

        expect(savedKeys()).toEqual([]);
    });

    it('is forgotten when sold on credit, even though that opens another page', async () => {
        const view = renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));
        fireEvent.click(screen.getByRole('button', { name: /Confirmar crédito/ }));
        view.unmount();

        act(() => lastPost().options.onSuccess?.({ props: {} }));

        expect(savedKeys()).toEqual([]);
    });

    it('does not bring back a sale that went through while the page reloaded', async () => {
        const view = renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());
        expect(saved().sending).toBe(true);
        view.unmount();
        page.flash = { last_sale_id: 77 };

        renderPos();

        await waitFor(() => expect(savedKeys()).toEqual([]));
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('warns to check the sales first when it cannot tell whether it was charged', async () => {
        const view = renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());
        view.unmount();

        renderPos();

        await screen.findByLabelText('Cantidad de Collar de perlas Luna');
        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('Revisa en Ventas'), expect.any(Object));
    });

    it('keeps the prices of the quote that was open, and drops it when somebody already charged it', async () => {
        const first = renderPos({ pendingSalesCount: 1 });
        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));
        first.unmount();
        const answer = (quotes: unknown[]) =>
            vi.mocked(fetch).mockImplementation(
                async (url) =>
                    ({
                        ok: true,
                        json: async () => (String(url).includes('sales.pending') ? quotes : [{ ...products[0], sale_price: 60000 }]),
                    }) as unknown as Response,
            );

        answer([pendingSale]);
        const second = renderPos();
        expect(await screen.findByText('Completando cotización')).toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 40.500');
        second.unmount();

        answer([]);
        renderPos();
        await waitFor(() => expect(toast.error).toHaveBeenCalledWith('La cotización que tenías abierta ya no está pendiente.'));
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('stays saved when the server cannot be reached, for the next reload', async () => {
        await leaveUnfinished();
        vi.mocked(fetch).mockRejectedValue(new Error('offline'));

        const view = renderPos();
        await act(async () => {});
        view.unmount();

        expect(saved().lines).toEqual([{ id: 11, quantity: 2 }]);
    });
});

describe('POS: quotes (pending sales)', () => {
    it('saves the cart as a pending sale without payment', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');

        fireEvent.click(screen.getByRole('button', { name: /Guardar cotización/ }));

        expect(lastPost().url).toBe('/sales.store');
        expect(lastPost().data).toMatchObject({
            source: 'pos',
            status: 'pending',
            payment_method: '',
            amount_paid: '0',
            change_amount: '0',
            total: '45000.00',
        });
    });

    it('loads a pending sale into the cart and completes it through the complete route', async () => {
        renderPos({ pendingSalesCount: 1 });

        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));

        expect(screen.getByText('Completando cotización')).toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 40.500');
        expect(clientSelect()).toBeDisabled();

        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        const { url, data } = lastPost();
        expect(url).toBe('/sales.complete/90');
        expect(data).toMatchObject({
            payment_method: 'transfer',
            total: '40500.00',
            net: '45000.00',
            discount_type: 'percentage',
            discount_value: '10',
        });
        expect(data).not.toHaveProperty('source');
    });

    it('charges a quote the way it was saved, whatever the business prices with now', async () => {
        page.includesVat = true;
        const quote = {
            ...pendingSale,
            prices_include_vat: false,
            discount_type: 'none' as const,
            discount_value: 0,
            net: 38500,
            total: 45815,
            products: [
                { product_id: 12, product_name: 'Aretes dorados', quantity: 1, price: 38500, subtotal: 38500, tax: 19, stock: 3, image_url: null },
            ],
        };
        vi.stubGlobal(
            'fetch',
            vi.fn(async (url: string) =>
                String(url).includes('sales.pending') ? { ok: true, json: async () => [quote] } : { ok: true, json: async () => products },
            ),
        );
        renderPos({ pendingSalesCount: 1 });

        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));

        expect(screen.getByText('Subtotal')).toBeInTheDocument();
        expect(screen.getByText('Impuesto')).toBeInTheDocument();
        expect(screen.queryByText('IVA incluido')).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.815');
    });

    it('shows the base that goes with the IVA inside a discounted total', async () => {
        page.includesVat = true;
        renderPos();
        await addProduct('ar', 'Aretes dorados');
        fireEvent.change(discountSelect(), { target: { value: 'percentage' } });
        fireEvent.change(screen.getAllByPlaceholderText('0').find((i) => (i as HTMLInputElement).type === 'number') as HTMLInputElement, {
            target: { value: '10' },
        });

        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 34.650');
        expect(screen.getAllByText(hasText('$ 29.118'), { selector: 'span' }).length).toBeGreaterThan(0);
        expect(screen.getAllByText(hasText('$ 5.532'), { selector: 'span' }).length).toBeGreaterThan(0);
    });

    it('updates the loaded quote instead of creating another one', async () => {
        renderPos({ pendingSalesCount: 1 });
        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));

        fireEvent.click(screen.getByRole('button', { name: /Actualizar cotización/ }));

        expect(router.patch).toHaveBeenCalledWith('/sales.pending.update/90', expect.objectContaining({ total: '40500.00' }), expect.any(Object));
        expect(router.post).not.toHaveBeenCalled();
    });
});

describe('POS: quotes panel and credit conditions', () => {
    it('deletes a quote only after confirming, and updates the list', async () => {
        renderPos({ pendingSalesCount: 1 });
        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: /Eliminar cotización/ }));

        expect(router.delete).not.toHaveBeenCalled();
        fireEvent.click(await screen.findByRole('button', { name: 'Eliminar' }));

        await waitFor(() => expect(router.delete).toHaveBeenCalledWith('/sales.pending.destroy/90', expect.any(Object)));
    });

    it('sets the last installment date when the credit type or the number of installments changes', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));

        fireEvent.click(screen.getByRole('button', { name: /Cuotas/ }));
        const due = screen.getByLabelText('Fecha última cuota') as HTMLInputElement;
        expect(due.value).toMatch(/^\d{4}-\d{2}-\d{2}$/);

        const before = due.value;
        fireEvent.change(screen.getByLabelText('Número de cuotas'), { target: { value: '12' } });
        expect((screen.getByLabelText('Fecha última cuota') as HTMLInputElement).value).not.toBe(before);
    });

    it('sends the installment plan with the credit', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));
        fireEvent.click(screen.getByRole('button', { name: /Cuotas/ }));
        fireEvent.change(screen.getByLabelText('Número de cuotas'), { target: { value: '6' } });

        fireEvent.click(screen.getByRole('button', { name: 'Confirmar crédito' }));

        expect(lastPost().data).toMatchObject({ type: 'installments', installments_count: 6, client_id: 3 });
    });
});

describe('POS: credit sales', () => {
    it('does not offer to sell on credit without that permission', () => {
        page.permissions = [];
        renderPos();

        expect(screen.queryByRole('button', { name: /Vender a crédito/ })).not.toBeInTheDocument();
    });

    it('asks for a client other than the default one before selling on credit', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');

        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));

        expect(toast.error).toHaveBeenCalledWith('Selecciona un cliente para registrar un crédito');
        expect(screen.queryByText('Registrar como crédito')).not.toBeInTheDocument();
    });

    it('registers a credit with the items, the client and the conditions chosen', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '3' } });

        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));
        expect(screen.getByText('Registrar como crédito')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: /Confirmar crédito/ }));

        const { url, data } = lastPost();
        expect(url).toBe('/credits');
        expect(data).toMatchObject({
            type: 'layaway',
            client_id: 3,
            branch_id: 1,
            initial_payment: null,
            items: [{ product_id: 11, quantity: 1, unit_price: 45000, subtotal: 45000 }],
        });
    });

    it('does not allow an initial payment above the total', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));

        fireEvent.change(screen.getByText('Abono inicial (opcional)').parentElement!.querySelector('input') as HTMLInputElement, {
            target: { value: '99999999' },
        });

        expect(screen.getByRole('button', { name: /Confirmar crédito/ })).toBeDisabled();
    });

    it('hides the credit button when the credits module is off', async () => {
        page.moduleConfig = { credits: false };
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');

        expect(screen.queryByRole('button', { name: /Vender a crédito/ })).not.toBeInTheDocument();
    });
});

describe('POS: phone views', () => {
    it('starts on the search view and shows the running total on the cart tab as products are added', async () => {
        renderPos();

        expect(screen.getByRole('tab', { name: 'Buscar' })).toHaveAttribute('aria-selected', 'true');
        await addProduct('co', 'Collar de perlas Luna');

        const cart = screen.getByRole('tab', { name: /Ver carrito/ });
        expect(normalize(cart.textContent)).toContain('$ 45.000');
    });

    it('switches to the cart view and back', async () => {
        renderPos();

        fireEvent.click(screen.getByRole('tab', { name: 'Carrito' }));
        expect(screen.getByRole('tab', { name: 'Carrito' })).toHaveAttribute('aria-selected', 'true');

        fireEvent.click(screen.getByRole('tab', { name: 'Buscar' }));
        expect(screen.getByRole('tab', { name: 'Buscar' })).toHaveAttribute('aria-selected', 'true');
    });

    it('returns to the search view after a successful sale', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('tab', { name: /Ver carrito/ }));
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        await act(async () => {
            lastPost().options.onSuccess?.({ props: { flash: { last_sale_id: 77, last_sale_code: 'V-77' } } });
            lastPost().options.onFinish?.();
        });

        expect(screen.getByRole('tab', { name: 'Buscar' })).toHaveAttribute('aria-selected', 'true');
    });
});

describe('POS: cash register', () => {
    it('does not charge with F9 while the cash movement dialog is open', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(within(screen.getByTestId('header-actions')).getByRole('button', { name: /^Caja ·/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Ingreso de efectivo' }));

        fireEvent.keyDown(window, { key: 'F9' });

        expect(router.post).not.toHaveBeenCalled();
    });

    const withdraw = (amount: string) => {
        fireEvent.click(within(screen.getByTestId('header-actions')).getByRole('button', { name: /^Caja ·/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Egreso de efectivo' }));
        fireEvent.change(screen.getByLabelText('Monto *'), { target: { value: amount } });
        fireEvent.change(screen.getByLabelText('Concepto *'), { target: { value: 'Pago proveedor' } });
        fireEvent.submit(screen.getByRole('button', { name: 'Registrar' }).closest('form') as HTMLFormElement);
    };
    const lastPost = () => vi.mocked(router.post).mock.calls.at(-1) as unknown as [string, Record<string, unknown>, Record<string, CallableFunction>];

    it('asks to confirm a withdrawal above the cash in the drawer and sends it again confirmed', async () => {
        renderPos();
        withdraw('80000');
        expect(lastPost()[1]).toMatchObject({ type: 'cash_out', confirm_over_expected: false });

        act(() => void lastPost()[2].onError({ over_expected: 'En esta caja debería haber $70.000 y vas a retirar $80.000.' }));
        expect(await screen.findByText(/debería haber \$70\.000/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Registrar egreso' }));

        await waitFor(() => expect(router.post).toHaveBeenCalledTimes(2));
        expect(lastPost()[1]).toMatchObject({ amount: '80000', confirm_over_expected: true });
    });

    it('does not send the withdrawal again when it is not confirmed', async () => {
        renderPos();
        withdraw('80000');
        act(() => void lastPost()[2].onError({ over_expected: 'Hay menos.' }));

        fireEvent.click(await screen.findByRole('button', { name: 'Cancelar' }));

        await waitFor(() => expect(screen.queryByText('Hay menos.')).not.toBeInTheDocument());
        expect(router.post).toHaveBeenCalledTimes(1);
    });

    it('keeps saying that cash is in no closing while the drawer is closed, only where it is optional', () => {
        const notice = /el efectivo que cobres no entrará en ningún cierre/;
        const { unmount } = renderPos({ currentSession: null });
        expect(screen.getByText(notice)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Abrir mi caja' }));
        expect(screen.getByRole('dialog', { name: 'Abrir caja' })).toBeInTheDocument();
        unmount();

        const { unmount: strict } = renderPos({ currentSession: null, requireCashSession: true });
        expect(screen.queryByText(notice)).not.toBeInTheDocument();
        strict();

        renderPos();
        expect(screen.queryByText(notice)).not.toBeInTheDocument();
    });

    it('shows when the open cash register started and offers to close it', () => {
        renderPos();

        const widget = within(screen.getByTestId('header-actions')).getByRole('button', { name: /^Caja ·/ });
        fireEvent.click(widget);
        fireEvent.click(screen.getByRole('button', { name: 'Cerrar caja' }));

        expect(router.visit).toHaveBeenCalledWith('/cash-sessions.close.form/5');
    });

    it('warns when the cash register has been open for more than ten hours and lets the user dismiss it', () => {
        renderPos({ currentSession: { ...openSession, opened_at: new Date(Date.now() - 11 * 3600 * 1000).toISOString() } as never });

        expect(screen.getByText(/lleva más de 10 horas abierta/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Descartar aviso' }));
        expect(screen.queryByText(/lleva más de 10 horas abierta/)).not.toBeInTheDocument();
    });

    it('does not warn for a recent cash register', () => {
        renderPos();

        expect(screen.queryByText(/lleva más de 10 horas abierta/)).not.toBeInTheDocument();
    });
});

describe('POS: automatic printing', () => {
    async function sell() {
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByText('método-transferencia'));
        fireEvent.click(submitButton());
        act(() => lastPost().options.onSuccess?.({ props: { flash: { last_sale_id: 71, last_sale_code: 'V-71' } } }));
    }

    it.each([
        ['with no chosen printer', { selectedPrinter: '' }, []],
        ['with a chosen printer', { selectedPrinter: 'POS-58' }, [70, 71]],
        ['with the option off', { selectedPrinter: 'POS-58', autoPrint: false }, []],
    ])('%s, only the expected tickets come out', async (_, state, tickets) => {
        const printReceipt = vi.fn().mockResolvedValue(undefined);
        page.printer = { status: 'connected', autoPrint: true, printers: ['POS-58'], printReceipt, ...state };
        // The flash of a reloaded page (sale 70) is the other place that prints.
        page.flash = { last_sale_id: 70 };
        renderPos();
        await sell();

        expect(printReceipt.mock.calls.map(([sale]) => sale)).toEqual(tickets);
    });

    it('does not print the last sale again when going back to the POS', async () => {
        const printReceipt = vi.fn().mockResolvedValue(undefined);
        page.printer = { status: 'connected', autoPrint: true, selectedPrinter: 'POS-58', printers: ['POS-58'], printReceipt };
        page.flash = { last_sale_id: 70 };

        renderPos().unmount();
        renderPos();

        expect(printReceipt).toHaveBeenCalledTimes(1);
    });
});

describe('POS: controlled products', () => {
    const control = { requires_prescription: true, is_controlled: true };

    /** The search answers the collar as a controlled product. */
    function withControlled() {
        vi.mocked(fetch).mockImplementation((async () => ({ ok: true, json: async () => [{ ...products[0], control }] })) as never);
    }

    it('charges only with the client and the prescription, and sends it', async () => {
        withControlled();
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));

        fireEvent.click(submitButton());
        expect(toast.error).toHaveBeenLastCalledWith(expect.stringContaining('elige al cliente'));
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.click(submitButton());
        expect(toast.error).toHaveBeenLastCalledWith(expect.stringContaining('número de la fórmula'));
        expect(router.post).not.toHaveBeenCalled();

        fireEvent.change(screen.getByLabelText('N.º de fórmula'), { target: { value: 'RX-1' } });
        fireEvent.click(submitButton());

        expect(lastPost().data).toMatchObject({ client_id: '3', dispensing: { prescription_number: 'RX-1' } });
        act(() => {
            lastPost().options.onSuccess?.({ props: { flash: {} } });
            lastPost().options.onFinish?.();
        });
        expect(screen.queryByLabelText('N.º de fórmula')).not.toBeInTheDocument();
    });

    it('lets the client of a quote be chosen when it has a controlled product', async () => {
        const quote = { ...pendingSale, client_id: '1', products: [{ ...pendingSale.products[0], control }] };
        vi.mocked(fetch).mockImplementation((async () => ({ ok: true, json: async () => [quote] })) as never);
        renderPos({ pendingSalesCount: 1 });
        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));

        expect(clientSelect()).toBeEnabled();
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        fireEvent.change(screen.getByLabelText('N.º de fórmula'), { target: { value: 'RX-2' } });
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        expect(lastPost().url).toBe('/sales.complete/90');
        expect(lastPost().data).toMatchObject({ client_id: '3', dispensing: { prescription_number: 'RX-2' } });
    });

    it('asks for the prescription before opening the credit, and sends it with it', async () => {
        withControlled();
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '3' } });

        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));
        expect(screen.queryByText('Registrar como crédito')).not.toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('N.º de fórmula'), { target: { value: 'RX-3' } });
        fireEvent.click(screen.getByRole('button', { name: /Vender a crédito/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Confirmar crédito' }));

        expect(lastPost().data).toMatchObject({ dispensing: { prescription_number: 'RX-3' } });
    });

    it('says nothing about it to a cart with nothing controlled', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());

        expect(screen.queryByLabelText('N.º de fórmula')).not.toBeInTheDocument();
        expect(lastPost().data).not.toHaveProperty('dispensing');
    });
});

describe('POS: discount caps by role', () => {
    const percentInput = () => screen.getAllByPlaceholderText('0').find((i) => (i as HTMLInputElement).type === 'number') as HTMLInputElement;
    const fixedInput = () =>
        screen
            .getAllByPlaceholderText('0')
            .find((i) => (i as HTMLInputElement).type === 'text' && !(i as HTMLInputElement).value) as HTMLInputElement;

    async function withCollar(cap: number) {
        renderPos({ discountCap: cap });
        await addProduct('co', 'Collar de perlas Luna');
    }

    function typePercent(value: string) {
        fireEvent.change(discountSelect(), { target: { value: 'percentage' } });
        fireEvent.change(percentInput(), { target: { value } });
    }

    it('limits the box to the cap that came from the server and says it', async () => {
        await withCollar(10);
        fireEvent.change(discountSelect(), { target: { value: 'percentage' } });

        expect(percentInput()).toHaveAttribute('max', '10');
        expect(screen.getByText('Máximo 10%')).toBeInTheDocument();
    });

    it('does not repeat the numbers: a cap of 30 is read from the prop', async () => {
        await withCollar(30);
        fireEvent.change(discountSelect(), { target: { value: 'percentage' } });

        expect(percentInput()).toHaveAttribute('max', '30');
        expect(screen.getByText('Máximo 30%')).toBeInTheDocument();
    });

    it('lets a seller charge the cap and nothing shows in red', async () => {
        await withCollar(10);
        typePercent('10');

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(submitButton()).toBeEnabled();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 40.500');
    });

    it('warns in line above the cap, hides the saving and blocks the charge and the quote', async () => {
        await withCollar(10);
        typePercent('11');

        expect(screen.getByRole('alert')).toHaveTextContent('Tu rol permite descuentos de hasta 10%');
        expect(screen.getByRole('alert')).toHaveTextContent('pide que haga la venta alguien con un tope más alto');
        expect(screen.queryByText(/− \$/)).not.toBeInTheDocument();
        expect(submitButton()).toBeDisabled();
        expect(screen.getByRole('button', { name: /Guardar cotización/ })).toBeDisabled();

        fireEvent.keyDown(window, { key: 'F9' });
        expect(router.post).not.toHaveBeenCalled();
    });

    it('measures a fixed discount by the share of the sale and says how much that is', async () => {
        await withCollar(10);
        fireEvent.change(discountSelect(), { target: { value: 'fixed' } });
        fireEvent.change(fixedInput(), { target: { value: '5000' } });

        expect(screen.getByRole('alert')).toHaveTextContent('hasta 10% ($4.500 en esta venta)');
        expect(screen.getByText('Máximo 10% de la venta')).toBeInTheDocument();
    });

    it('clears the warning as soon as the discount is lowered', async () => {
        await withCollar(10);
        typePercent('50');
        expect(screen.getByRole('alert')).toBeInTheDocument();

        fireEvent.change(percentInput(), { target: { value: '5' } });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(submitButton()).toBeEnabled();
    });

    it('never offers more than 100% and refuses a sale left at $0 even without a cap', async () => {
        await withCollar(100);
        typePercent('150');
        expect(screen.getByRole('alert')).toHaveTextContent('El descuento no puede ser mayor al 100%.');
        expect(screen.queryByText(/− \$/)).not.toBeInTheDocument();

        fireEvent.change(percentInput(), { target: { value: '100' } });
        expect(screen.getByRole('alert')).toHaveTextContent('deja la venta en $0');
        expect(submitButton()).toBeDisabled();

        fireEvent.change(percentInput(), { target: { value: '60' } });
        expect(submitButton()).toBeEnabled();
    });

    it('does not cap the wholesale rate of the client, only what the cashier types over it', async () => {
        await withCollar(10);
        fireEvent.change(clientSelect(), { target: { value: '2' } });

        expect(screen.getByText('Cliente mayorista · 15% aplicado')).toBeInTheDocument();
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(submitButton()).toBeEnabled();

        fireEvent.change(percentInput(), { target: { value: '16' } });
        expect(screen.getByRole('alert')).toHaveTextContent('hasta 10%');
    });

    it('hides every manual discount control from a role without the permission, but still gives the wholesale client its rate', async () => {
        page.permissions = ['sales.manage_pending'];
        await withCollar(0);

        expect(screen.queryByText('Descuento:')).not.toBeInTheDocument();
        expect(screen.queryByRole('combobox', { name: 'Tipo de descuento' })).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.000');

        fireEvent.change(clientSelect(), { target: { value: '2' } });
        expect(screen.getByText('Descuento mayorista:')).toBeInTheDocument();
        expect(screen.getByText('15%')).toBeInTheDocument();
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 38.250');

        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));
        fireEvent.click(submitButton());
        expect(lastPost().data).toMatchObject({ client_id: '2', discount_type: 'percentage', discount_value: '15', total: '38250.00' });
    });

    it('takes the rate off again when the client changes to one that is not wholesale', async () => {
        page.permissions = ['sales.manage_pending'];
        await withCollar(0);

        fireEvent.change(clientSelect(), { target: { value: '2' } });
        fireEvent.change(clientSelect(), { target: { value: '3' } });

        expect(screen.queryByText('Descuento mayorista:')).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.000');
    });

    it('keeps the discount of a loaded quote for a role that cannot discount, and clears it only when the quote is cancelled', async () => {
        page.permissions = ['sales.manage_pending'];
        renderPos({ pendingSalesCount: 1, discountCap: 0 });
        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));

        expect(screen.getByText('Descuento de la cotización:')).toBeInTheDocument();
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 40.500');

        fireEvent.click(screen.getByRole('button', { name: /Cancelar/ }));
        expect(screen.queryByText('Descuento de la cotización:')).not.toBeInTheDocument();
    });

    it('does not exempt a fixed discount of a quote once lines are removed from it', async () => {
        page.permissions = ['sales.manage_pending', 'pos.apply_discount'];
        const fixedQuote = {
            ...pendingSale,
            discount_type: 'fixed' as const,
            discount_value: 20000,
            total: 25000,
            products: [{ ...pendingSale.products[0], quantity: 2, subtotal: 90000, price: 45000 }],
        };
        vi.stubGlobal(
            'fetch',
            vi.fn(async (url: string) => ({ ok: true, json: async () => (String(url).includes('sales.pending') ? [fixedQuote] : products) })),
        );
        renderPos({ pendingSalesCount: 1, discountCap: 10 });
        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Disminuir cantidad de Collar/ }));
        expect(await screen.findByRole('alert')).toHaveTextContent('hasta 10%');
    });

    it('lets a seller charge the discount a quote already carried but not raise it', async () => {
        page.permissions = ['sales.manage_pending', 'pos.apply_discount'];
        renderPos({ discountCap: 10 });
        fireEvent.click(await screen.findByRole('button', { name: /Cotizaciones/ }));
        fireEvent.click(await screen.findByRole('button', { name: /Cargar|Ana Pérez/ }));

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(submitButton()).toBeEnabled();

        fireEvent.change(percentInput(), { target: { value: '12' } });
        expect(screen.getByRole('alert')).toHaveTextContent('hasta 10%');
    });
});

describe('POS: a warning of an earlier attempt does not stay on screen', () => {
    it('dismisses the warnings of the earlier attempt, and only those, before charging again and when the sale is registered', async () => {
        renderPos();
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'método-transferencia' }));

        fireEvent.click(submitButton());
        act(() => {
            lastPost().options.onError?.({ discount_value: 'El descuento no puede ser mayor al 100%.' });
            lastPost().options.onFinish?.();
        });
        expect(toast.error).toHaveBeenCalledWith('El descuento no puede ser mayor al 100%.', { id: 'pos-error-0' });
        vi.mocked(toast.dismiss).mockClear();
        vi.mocked(toast.success).mockClear();

        fireEvent.click(submitButton());
        expect(toast.dismiss).toHaveBeenCalledWith('pos-error-0');
        expect(toast.dismiss).not.toHaveBeenCalledWith();

        await act(async () => lastPost().options.onSuccess?.({ props: { flash: { last_sale_id: 80, last_sale_code: 'V-80' } } }));
        const dismissed = vi.mocked(toast.dismiss).mock.invocationCallOrder;
        const registered = vi.mocked(toast.success).mock.invocationCallOrder[0];
        expect(dismissed[dismissed.length - 1]).toBeLessThan(registered);
        expect(toast.dismiss).not.toHaveBeenCalledWith();
    });
});

describe('POS: exempt discounts do not show the cap', () => {
    const percentInput = () => screen.getAllByPlaceholderText('0').find((i) => (i as HTMLInputElement).type === 'number') as HTMLInputElement;

    it('shows no maximum and sets no max on the box while the wholesale rate is the discount', async () => {
        renderPos({ discountCap: 10 });
        await addProduct('co', 'Collar de perlas Luna');
        fireEvent.change(clientSelect(), { target: { value: '2' } });

        expect(percentInput()).not.toHaveAttribute('max');
        expect(screen.queryByText(/^Máximo/)).not.toBeInTheDocument();

        fireEvent.change(percentInput(), { target: { value: '16' } });
        expect(percentInput()).toHaveAttribute('max', '10');
        expect(screen.getByText('Máximo 10%')).toBeInTheDocument();
    });

    it('shows no maximum for the discount of a quote while it is not worth more, and the cap once lines grow', async () => {
        renderPos({ pendingSalesCount: 1, discountCap: 5 });
        fireEvent.click(screen.getByTitle('Cotizaciones pendientes'));
        fireEvent.click(await screen.findByRole('button', { name: 'Cargar' }));

        expect(percentInput()).not.toHaveAttribute('max');
        expect(screen.queryByText(/^Máximo/)).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Aumentar cantidad de Collar/ }));
        expect(await screen.findByRole('alert')).toHaveTextContent('hasta 5%');
        expect(percentInput()).toHaveAttribute('max', '5');
    });

    it('keeps a discount typed by hand when the client changes, and clears the one that came from the wholesale rate', async () => {
        renderPos({ discountCap: 100 });
        await addProduct('co', 'Collar de perlas Luna');

        fireEvent.change(discountSelect(), { target: { value: 'percentage' } });
        fireEvent.change(percentInput(), { target: { value: '7' } });
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        expect(percentInput()).toHaveValue(7);

        fireEvent.change(clientSelect(), { target: { value: '2' } });
        expect(percentInput()).toHaveValue(15);
        fireEvent.change(clientSelect(), { target: { value: '3' } });
        expect(screen.queryByPlaceholderText('0')).not.toBeInTheDocument();
        expect(normalize(submitButton().textContent)).toContain('Cobrar $ 45.000');
    });
});
