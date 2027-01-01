/** The notices of the POS: one voice per event (C-24, C-26). */
import { router } from '@inertiajs/react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import toast from 'react-hot-toast';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import PosIndex from '../index';

const page = vi.hoisted(() => ({
    flash: {} as Record<string, unknown>,
    moduleConfig: {} as Record<string, boolean>,
    permissions: ['credits.create', 'sales.manage_pending', 'cash_sessions.open', 'cash_sessions.movements', 'cash_sessions.close'] as string[],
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
            business: { module_config: page.moduleConfig, brand_color: '#C4686F' },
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

const stockNow = { value: null as number | null };
const refreshFails = { value: false };
const refreshGate = { value: null as Promise<void> | null };
const methods = [
    { id: 1, name: 'Efectivo', code: 'cash', description: null, is_active: true, sort_order: 1 },
    { id: 2, name: 'Nequi', code: 'nequi', description: null, is_active: true, sort_order: 2 },
];
const fresh = {
    id: 300,
    name: 'Producto fresco',
    code: 'FRE-1',
    sale_price: 1000,
    tax: 0,
    stock: 10,
    type: 'producto',
    variable_price: false,
    image_url: '',
};
const expired = {
    ...fresh,
    id: 301,
    name: 'Metronidazol vencido',
    code: 'VEN-1',
    stock: 10,
    expiry: { sellable_stock: 0, next_batch: 'L1', next_band: 'expired', next_days: -5 },
};
const clients = [{ id: 1, name: 'Consumidor Final', document: '222222222', is_wholesale: false, wholesale_discount_pct: null }];
const session = {
    id: 5,
    branch_id: 1,
    opened_by_user_id: 7,
    closed_by_user_id: null,
    status: 'open',
    opening_amount: 1,
    opening_notes: null,
    opened_at: new Date().toISOString(),
    closing_amount_declared: null,
    closing_notes: null,
    closed_at: null,
    total_sales_cash: 0,
};

function renderPos() {
    return render(
        <PosIndex
            branches={[{ id: 1, name: 'Centro' } as never]}
            clients={clients as never}
            categories={[]}
            pendingSalesCount={0}
            currentSession={session as never}
            requireCashSession={false}
            discountCap={100}
        />,
    );
}

beforeAll(() => {
    class Noop {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', Noop);
    vi.stubGlobal('IntersectionObserver', Noop);
    vi.stubGlobal('route', (name: string) => `/${name}`);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((q: string) => ({
            matches: false,
            media: q,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
    Element.prototype.scrollIntoView = vi.fn();
    Element.prototype.hasPointerCapture = vi.fn(() => false);
});

beforeEach(() => {
    vi.clearAllMocks();
    sessionStorage.clear();
    page.flash = {};
    page.moduleConfig = {};
    page.permissions = ['cash_sessions.open', 'cash_sessions.movements'];
    page.printer = {};
    stockNow.value = null;
    refreshFails.value = false;
    refreshGate.value = null;
    window.history.replaceState({}, '', '/pos');
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            const u = String(url);
            if (refreshFails.value && u.includes('ids')) throw new Error('offline');
            if (refreshGate.value && u.includes('ids')) await refreshGate.value;
            if (u.includes('payment-methods')) return { ok: true, json: async () => methods } as unknown as Response;
            const params = new URL(u, 'http://localhost').searchParams;
            const q = params.get('q') ?? '';
            const ids = params.getAll('ids[]').map(Number);
            const all = [stockNow.value === null ? fresh : { ...fresh, stock: stockNow.value }, expired].filter(
                (p) => p.code === q || ids.includes(p.id),
            );
            return { ok: true, json: async () => all } as unknown as Response;
        }),
    );
});

const search = (value: string) => fireEvent.change(screen.getByLabelText('Buscar producto'), { target: { value } });
const methodSelect = () => screen.getAllByRole('combobox').find((s) => within(s).queryByText('Nequi')) as HTMLSelectElement;

async function addFresh() {
    search('FRE-1');
    fireEvent.click(await screen.findByRole('option', { name: /Agregar Producto fresco/ }, { timeout: 2000 }));
    await waitFor(() => expect(methodSelect()).toBeTruthy());
}

function lastPost() {
    const calls = vi.mocked(router.post).mock.calls;
    const [url, data, options] = calls[calls.length - 1] as unknown as [
        string,
        Record<string, unknown>,
        { onSuccess?: (page: unknown) => void; onError?: (e: Record<string, string>) => void; onFinish?: () => void },
    ];
    return { url, data, options };
}

describe('cash in and out', () => {
    it.each([
        ['Ingreso de efectivo', 'Ingreso registrado.'],
        ['Egreso de efectivo', 'Retiro registrado.'],
    ])('leaves the notice of the movement "%s" to the server flash', (button, flash) => {
        renderPos();
        fireEvent.click(within(screen.getByTestId('header-actions')).getByRole('button', { name: /^Caja ·/ }));
        fireEvent.click(screen.getByRole('button', { name: button }));
        fireEvent.change(screen.getByLabelText('Monto *'), { target: { value: '5000' } });
        fireEvent.change(screen.getByLabelText('Concepto *'), { target: { value: 'Fondo extra' } });
        fireEvent.submit(screen.getByRole('button', { name: 'Registrar' }).closest('form') as HTMLFormElement);

        act(() => void lastPost().options.onSuccess?.({ props: { flash: { success: flash } } }));

        expect(toast.success).not.toHaveBeenCalled();
    });
});

describe('lost stock race', () => {
    const failWith = (errors: Record<string, string>) =>
        vi.mocked(router.post).mockImplementation(((
            _u: string,
            _d: unknown,
            options: { onError?: (e: Record<string, string>) => void; onFinish?: () => void },
        ) => {
            options.onError?.(errors);
            options.onFinish?.();
        }) as never);

    const lostRace = { 'products.0.quantity': 'Producto fresco: necesitas 1, sin stock' };
    const errorMessages = () => vi.mocked(toast.error).mock.calls.map(([message]) => message);

    it('tells the server notice at once and takes it away when its own line says the same', async () => {
        renderPos();
        await addFresh();
        stockNow.value = 0;
        failWith(lostRace);

        fireEvent.keyDown(window, { key: 'F9' });
        vi.mocked(toast.dismiss).mockClear();

        expect(errorMessages()).toEqual(['Producto fresco: necesitas 1, sin stock']);
        const line = await screen.findByRole('alert');
        expect(line).toHaveTextContent('Sin stock. Quita el producto para poder cobrar.');
        await waitFor(() => expect(toast.dismiss).toHaveBeenCalledWith('pos-error-0'));
        expect(errorMessages()).toHaveLength(1);
        expect(screen.getAllByRole('alert')).toHaveLength(1);
    });

    it('shows the notice before the stock answers, and keeps it if the answer never explains the line', async () => {
        renderPos();
        await addFresh();
        let release = () => {};
        refreshGate.value = new Promise<void>((resolve) => (release = resolve));
        failWith(lostRace);

        fireEvent.keyDown(window, { key: 'F9' });
        vi.mocked(toast.dismiss).mockClear();

        expect(errorMessages()).toEqual(['Producto fresco: necesitas 1, sin stock']);
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        release();
        await waitFor(() => expect(vi.mocked(fetch).mock.calls.length).toBeGreaterThan(0));
        await new Promise((resolve) => setTimeout(resolve, 100));
        expect(toast.dismiss).not.toHaveBeenCalledWith('pos-error-0');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('keeps the notice of the server when the cart cannot be refreshed', async () => {
        renderPos();
        await addFresh();
        refreshFails.value = true;
        failWith(lostRace);

        fireEvent.keyDown(window, { key: 'F9' });
        vi.mocked(toast.dismiss).mockClear();

        await new Promise((resolve) => setTimeout(resolve, 150));
        expect(errorMessages()).toEqual(['Producto fresco: necesitas 1, sin stock']);
        expect(toast.dismiss).not.toHaveBeenCalledWith('pos-error-0');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('keeps telling every error that is not the stock of a line the cart explains', async () => {
        renderPos();
        await addFresh();
        stockNow.value = 0;
        failWith({
            ...lostRace,
            'products.0.batch': 'Producto fresco: el lote L1 está vencido',
            payment_method: 'El método de pago ya no está disponible',
        });

        fireEvent.keyDown(window, { key: 'F9' });
        vi.mocked(toast.dismiss).mockClear();

        await waitFor(() => expect(toast.dismiss).toHaveBeenCalledWith('pos-error-0'));
        await waitFor(() => expect(errorMessages().length).toBeGreaterThanOrEqual(2));
        const regrouped = vi.mocked(toast.error).mock.calls[1][0];
        expect(typeof regrouped).toBe('function');
        const text = JSON.stringify((regrouped as (t: { id: string }) => unknown)({ id: 'x' }));
        expect(text).toContain('2 errores:');
        expect(text).toContain('el lote L1 está vencido');
        expect(text).toContain('El método de pago ya no está disponible');
        expect(text).not.toContain('sin stock');
        expect(await screen.findByRole('alert')).toHaveTextContent('Sin stock');
    });

    it('does not take away a notice about a quantity that is not a stock problem', async () => {
        renderPos();
        await addFresh();
        stockNow.value = 0;
        failWith({ 'products.0.quantity': 'La cantidad mínima es 1' });

        fireEvent.keyDown(window, { key: 'F9' });
        vi.mocked(toast.dismiss).mockClear();

        await screen.findByRole('alert');
        await new Promise((resolve) => setTimeout(resolve, 100));
        expect(toast.dismiss).not.toHaveBeenCalledWith('pos-error-0');
        expect(errorMessages()).toEqual(['La cantidad mínima es 1']);
    });

    it('says how many units are left when some remain, once in the line and once from the server only until the line explains it', async () => {
        renderPos();
        await addFresh();
        fireEvent.change(screen.getByLabelText('Cantidad de Producto fresco'), { target: { value: '3' } });
        fireEvent.blur(screen.getByLabelText('Cantidad de Producto fresco'));
        stockNow.value = 2;
        failWith({ 'products.0.quantity': 'Producto fresco: necesitas 3, solo hay 2 disponible' });

        fireEvent.keyDown(window, { key: 'F9' });
        vi.mocked(toast.dismiss).mockClear();

        expect(await screen.findByRole('alert')).toHaveTextContent('Solo hay 2 disponibles. Corrígela o quita el producto para poder cobrar.');
        await waitFor(() => expect(toast.dismiss).toHaveBeenCalledWith('pos-error-0'));
    });
});

describe('shortcuts panel', () => {
    it('opens with ? and closes with Escape without clearing the search', async () => {
        renderPos();
        search('FRE-1');
        await screen.findByRole('option', { name: /Agregar Producto fresco/ }, { timeout: 2000 });

        fireEvent.keyDown(window, { key: '?' });
        expect(screen.getByText('Atajos de teclado')).toBeInTheDocument();

        fireEvent.keyDown(window, { key: 'Escape' });

        expect(screen.queryByText('Atajos de teclado')).not.toBeInTheDocument();
        expect(screen.getByLabelText('Buscar producto')).toHaveValue('FRE-1');
        expect(screen.getByRole('option', { name: /Agregar Producto fresco/ })).toBeInTheDocument();
    });

    it('still clears the search with Escape once the panel is closed', async () => {
        renderPos();
        search('FRE-1');
        await screen.findByRole('option', { name: /Agregar Producto fresco/ }, { timeout: 2000 });

        fireEvent.keyDown(screen.getByLabelText('Buscar producto'), { key: 'Escape' });

        await waitFor(() => expect(screen.getByLabelText('Buscar producto')).toHaveValue(''));
    });
});
