import { router } from '@inertiajs/react';
import { act, configure, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import toast from 'react-hot-toast';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import PosIndex from '../index';

// These tests wait on timers and requests: a slow machine must not turn a late answer into a failure.
vi.setConfig({ testTimeout: 20_000 });
configure({ asyncUtilTimeout: 10_000 });

const page = vi.hoisted(() => ({
    flash: {} as Record<string, unknown>,
    moduleConfig: {} as Record<string, boolean>,
    permissions: ['credits.create', 'sales.manage_pending', 'cash_sessions.open', 'cash_sessions.movements', 'cash_sessions.close'] as string[],
    play: vi.fn(),
    printer: {} as Record<string, unknown>,
    userId: 7,
    branchId: 1,
}));

vi.mock('@inertiajs/react', () => ({
    router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn(), visit: vi.fn() },
    Head: () => null,
    usePage: vi.fn(() => ({
        props: {
            auth: { user: { id: page.userId, branch_id: page.branchId }, permissions: page.permissions },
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
const activeMethods = { value: [] as typeof methods };
const storageKey = 'stokity_pos_payment::7:1';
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
    localStorage.clear();
    page.flash = {};
    page.moduleConfig = {};
    page.permissions = ['cash_sessions.open'];
    page.printer = {};
    stockNow.value = null;
    page.branchId = 1;
    activeMethods.value = methods;
    window.history.replaceState({}, '', '/pos');
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            const u = String(url);
            if (u.includes('payment-methods')) return { ok: true, json: async () => activeMethods.value } as unknown as Response;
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
    fireEvent.click(await screen.findByRole('option', { name: /Agregar Producto fresco/ }, { timeout: 10000 }));
    await waitFor(() => expect(methodSelect()).toBeTruthy());
}

describe('payment method after a reload', () => {
    it('keeps the method chosen before the page was reloaded', async () => {
        const first = renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));
        fireEvent.change(methodSelect(), { target: { value: 'nequi' } });
        expect(methodSelect().value).toBe('nequi');
        await waitFor(() => expect(Object.keys(sessionStorage).some((k) => k.startsWith('stokity_pos_cart:'))).toBe(true));
        first.unmount();

        renderPos();
        await waitFor(() => expect(screen.getByLabelText('Cantidad de Producto fresco')).toBeInTheDocument(), { timeout: 10000 });
        await waitFor(() => expect(methodSelect()).toBeTruthy());

        expect(methodSelect().value).toBe('nequi');
    });
});

describe('keyboard shortcut for the payment method', () => {
    it('moves to the next method with F4 without tabbing to the box', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        fireEvent.keyDown(window, { key: 'F4' });

        expect(methodSelect().value).toBe('nequi');
    });
});

async function addFreshWithoutNequi() {
    search('FRE-1');
    fireEvent.click(await screen.findByRole('option', { name: /Agregar Producto fresco/ }, { timeout: 10000 }));
}

describe('payment method memory and shortcut: more cases', () => {
    it('opens with the remembered method already chosen', async () => {
        localStorage.setItem(storageKey, 'nequi');
        renderPos();
        await addFresh();

        await waitFor(() => expect(methodSelect().value).toBe('nequi'));
    });

    it('remembers the method after a sale instead of going back to cash', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));
        fireEvent.change(methodSelect(), { target: { value: 'nequi' } });
        expect(localStorage.getItem(storageKey)).toBe('nequi');

        fireEvent.keyDown(window, { key: 'F9' });
        await waitFor(() => expect(router.post).toHaveBeenCalled());
        const [, , options] = vi.mocked(router.post).mock.calls[0] as unknown as [string, unknown, { onSuccess: (page: unknown) => void }];
        act(() => options.onSuccess({ props: { flash: { last_sale_id: 9, last_sale_code: 'X' } } }));
        await addFresh();

        await waitFor(() => expect(methodSelect().value).toBe('nequi'));
    });

    const selectValue = (code: string) => screen.getAllByRole('combobox').find((select) => (select as HTMLSelectElement).value === code);

    it('shows and charges cash, without an error, when the remembered method was turned off', async () => {
        localStorage.setItem(storageKey, 'nequi');
        activeMethods.value = [methods[0]];
        renderPos();
        await addFreshWithoutNequi();

        await waitFor(() => expect(selectValue('cash')).toBeTruthy());
        fireEvent.keyDown(window, { key: 'F9' });
        await waitFor(() => expect(router.post).toHaveBeenCalled());
        expect(vi.mocked(router.post).mock.calls[0][1]).toMatchObject({ payment_method: 'cash' });
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('falls back to the first active method when cash is not among them', async () => {
        localStorage.setItem(storageKey, 'nequi');
        activeMethods.value = [{ id: 3, name: 'Tarjeta', code: 'card', description: null, is_active: true, sort_order: 1 }];
        renderPos();
        await addFreshWithoutNequi();

        await waitFor(() => expect(selectValue('card')).toBeTruthy());
    });

    it('never stores the default it picked for lack of a choice', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        expect(localStorage.getItem(storageKey)).toBeNull();
    });

    it('stores a method only when the person chooses it', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        fireEvent.change(methodSelect(), { target: { value: 'cash' } });

        expect(localStorage.getItem(storageKey)).toBe('cash');
    });

    it('does not use the method remembered by another user or branch', async () => {
        localStorage.setItem('stokity_pos_payment::8:1', 'nequi');
        localStorage.setItem('stokity_pos_payment::7:2', 'nequi');
        renderPos();
        await addFresh();

        await waitFor(() => expect(methodSelect().value).toBe('cash'));
    });

    it('works when the storage is blocked', async () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        fireEvent.keyDown(window, { key: 'F4' });

        expect(methodSelect().value).toBe('nequi');
        vi.restoreAllMocks();
    });

    it('goes back with Shift+F4 and wraps around', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        fireEvent.keyDown(window, { key: 'F4', shiftKey: true });
        expect(methodSelect().value).toBe('nequi');
        fireEvent.keyDown(window, { key: 'F4' });
        expect(methodSelect().value).toBe('cash');
    });

    it('says which method it chose', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        fireEvent.keyDown(window, { key: 'F4' });

        expect(toast.success).toHaveBeenCalledWith('Método de pago: Nequi', expect.objectContaining({ id: 'pos-payment-method' }));
    });

    it('works while the search box has the focus, and typing a 4 there changes nothing', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));
        const box = screen.getByLabelText('Buscar producto');
        box.focus();

        fireEvent.change(box, { target: { value: '4' } });
        fireEvent.keyDown(box, { key: '4' });
        expect(methodSelect().value).toBe('cash');

        fireEvent.keyDown(box, { key: 'F4' });
        expect(methodSelect().value).toBe('nequi');
    });

    it.each([{ altKey: true }, { ctrlKey: true }, { metaKey: true }])('leaves %o + F4 to the browser', async (modifier) => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        const notPrevented = fireEvent.keyDown(window, { key: 'F4', ...modifier });

        expect(notPrevented).toBe(true);
        expect(methodSelect().value).toBe('cash');
    });

    it('does not keep cycling while the key is held down', async () => {
        renderPos();
        await addFresh();
        await waitFor(() => expect(methodSelect().value).toBe('cash'));

        fireEvent.keyDown(window, { key: 'F4' });
        fireEvent.keyDown(window, { key: 'F4', repeat: true });

        expect(methodSelect().value).toBe('nequi');
    });

    it('works with an empty cart, because the list does not depend on the selector being on screen', async () => {
        renderPos();
        await waitFor(() => expect(fetch).toHaveBeenCalledWith('/api.payment-methods.active'));
        await act(async () => {});

        fireEvent.keyDown(window, { key: 'F4' });

        expect(localStorage.getItem(storageKey)).toBe('nequi');
        expect(toast.success).toHaveBeenCalledWith('Método de pago: Nequi', expect.anything());
        expect(toast).not.toHaveBeenCalledWith('Agrega un producto para elegir el método de pago', expect.anything());
    });

    it('says the methods are still loading, not that the cart is empty, when F4 comes first', async () => {
        let answer: (value: Response) => void = () => {};
        vi.mocked(fetch).mockImplementation(((url: string) =>
            String(url).includes('payment-methods')
                ? new Promise((resolve) => {
                      answer = resolve;
                  })
                : Promise.resolve({ ok: true, json: async () => [fresh] })) as never);
        renderPos();

        fireEvent.keyDown(window, { key: 'F4' });

        expect(toast).toHaveBeenCalledWith('Cargando los métodos de pago…', expect.anything());
        await act(async () => answer({ ok: true, json: async () => methods } as Response));
        fireEvent.keyDown(window, { key: 'F4' });
        expect(localStorage.getItem(storageKey)).toBe('nequi');
    });

    it('says so when the methods could not be loaded', async () => {
        vi.mocked(fetch).mockImplementation((async (url: string) => {
            if (String(url).includes('payment-methods')) throw new Error('offline');
            return { ok: true, json: async () => [] };
        }) as never);
        renderPos();
        await act(async () => {});

        fireEvent.keyDown(window, { key: 'F4' });

        expect(toast).toHaveBeenCalledWith('No se pudieron cargar los métodos de pago', expect.anything());
    });

    it('says there are no active methods when the list is empty', async () => {
        activeMethods.value = [];
        renderPos();
        await act(async () => {});

        fireEvent.keyDown(window, { key: 'F4' });

        expect(toast).toHaveBeenCalledWith('No hay métodos de pago activos', expect.anything());
    });

    it('reads the method remembered for the other branch when the branch changes', async () => {
        localStorage.setItem(storageKey, 'cash');
        localStorage.setItem('stokity_pos_payment::7:2', 'nequi');
        const view = renderPos();
        await act(async () => {});
        page.branchId = 2;
        view.rerender(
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
        await act(async () => {});
        expect(localStorage.getItem('stokity_pos_payment::7:2')).toBe('nequi');
        expect(localStorage.getItem(storageKey)).toBe('cash');

        fireEvent.keyDown(window, { key: 'F4' });

        expect(localStorage.getItem('stokity_pos_payment::7:2')).toBe('cash');
        expect(localStorage.getItem(storageKey)).toBe('cash');
    });

    it('lists the shortcut in the help and in the hints under the search box', async () => {
        renderPos();

        fireEvent.keyDown(window, { key: '?' });

        const help = screen.getByText('Atajos de teclado').parentElement?.parentElement as HTMLElement;
        expect(within(help).getByText('Cambiar método de pago')).toBeInTheDocument();
        expect(within(help).getByText('F4')).toBeInTheDocument();
        expect(within(help).getByText('Shift + F4')).toBeInTheDocument();
        expect(screen.getAllByText('F4').length).toBeGreaterThanOrEqual(2);
    });
});
