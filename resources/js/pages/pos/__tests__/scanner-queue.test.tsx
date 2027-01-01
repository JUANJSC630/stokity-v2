/** Codes sent in a burst at the POS search box (simulated keyboard: there is no physical scanner in the tests). */
import { act, configure, fireEvent, render, screen, waitFor } from '@testing-library/react';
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

const scanProducts = ['ADVILMAX', 'ALKASELT', 'AMBAD-GF', 'AMBPE-MK', 'ACVCRM-GF'].map((code, i) => ({
    id: 200 + i,
    name: `Producto ${code}`,
    code,
    sale_price: 1000,
    tax: 0,
    stock: 50,
    type: 'producto',
    variable_price: false,
    image_url: '',
}));

const soldOut = { ...scanProducts[0], id: 300, name: 'Producto agotado', code: 'AGOTADO', stock: 0 };
const expired = {
    ...scanProducts[0],
    id: 301,
    name: 'Producto vencido',
    code: 'VENCIDO',
    stock: 5,
    expiry: { sellable_stock: 0, next_batch: 'L1', next_band: 'expired', next_days: -5 },
};
const lastOne = { ...scanProducts[0], id: 302, name: 'Producto último', code: 'ULTIMO', stock: 1 };
const catalog = [...scanProducts, soldOut, expired, lastOne];
const brokenCodes = new Set<string>();
const overrides: Record<string, unknown[]> = {};
const latency = { ms: 50 };
const delays: Record<string, number> = {};
// The category each product belongs to, for the searches that are filtered by category.
const categoryOf: Record<string, number> = { ADVILMAX: 1, ACVCRM: 1, ALKASELT: 2, 'AMBAD-GF': 2, 'AMBPE-MK': 2 };
// SCAN_RANDOM_LATENCY=1 gives every search an answer time between 0 and 600 ms, to try the orders in which answers can arrive.
const randomLatency = Boolean(process.env.SCAN_RANDOM_LATENCY);
const searched: string[] = [];
const inflight = new Set<symbol>();

const clients = [{ id: 1, name: 'Consumidor Final', document: '222222222', is_wholesale: false, wholesale_discount_pct: null }];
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

const categoryList = [
    { id: 1, name: 'Analgésicos' },
    { id: 2, name: 'Vitaminas' },
];

function renderPos(categories: { id: number; name: string }[] = []) {
    return render(
        <PosIndex
            branches={[{ id: 1, name: 'Centro' } as never]}
            clients={clients as never}
            categories={categories as never}
            pendingSalesCount={0}
            currentSession={openSession as never}
            requireCashSession={false}
            discountCap={100}
        />,
    );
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

beforeEach(() => {
    vi.clearAllMocks();
    sessionStorage.clear();
    localStorage.clear();
    brokenCodes.clear();
    Object.keys(overrides).forEach((key) => delete overrides[key]);
    latency.ms = 50;
    Object.keys(delays).forEach((key) => delete delays[key]);
    searched.length = 0;
    inflight.clear();
    page.flash = {};
    page.moduleConfig = {};
    page.permissions = ['cash_sessions.open'];
    page.printer = {};
    window.history.replaceState({}, '', '/pos');
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            if (String(url).includes('payment-methods')) return { ok: true, json: async () => [] } as unknown as Response;
            const params = new URL(String(url), 'http://localhost').searchParams;
            const q = params.get('q') ?? '';
            const category = params.get('category_id');
            searched.push(q);
            const ticket = Symbol('search');
            inflight.add(ticket);
            try {
                await new Promise((resolve) =>
                    setTimeout(resolve, delays[q] ?? (randomLatency && latency.ms === 50 ? Math.floor(Math.random() * 600) : latency.ms)),
                );
                if (overrides[q]) return { ok: true, json: async () => overrides[q] } as unknown as Response;
                if (brokenCodes.has(q)) throw new TypeError('Failed to fetch');
                const pool = category === null ? catalog : catalog.filter((p) => categoryOf[p.code] === Number(category));
                const exact = pool.filter((p) => p.code === q);
                const found = exact.length > 0 ? exact : pool.filter((p) => p.name.toLowerCase().includes(q.toLowerCase()));
                return { ok: true, json: async () => found } as unknown as Response;
            } finally {
                inflight.delete(ticket);
            }
        }),
    );
});

const wait = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

/** Types text into the box as a keyboard or scanner does: it replaces a selection and is appended to anything else. */
function typeInto(box: HTMLInputElement, text: string) {
    const replacesAll = box.value !== '' && box.selectionStart === 0 && box.selectionEnd === box.value.length;
    fireEvent.change(box, { target: { value: (replacesAll ? '' : box.value) + text } });
}

/** Types a code the way a handheld scanner does: characters appended to whatever the box already holds, then Enter. */
async function scanAll(gapMs: number) {
    const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
    for (const product of scanProducts) {
        await act(async () => {
            typeInto(box, product.code);
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await act(async () => {
            await wait(gapMs);
        });
    }
    await settle();
}

const cartLines = () => scanProducts.filter((p) => screen.queryByLabelText(`Cantidad de ${p.name}`) !== null).length;

vi.setConfig({ testTimeout: 20_000 });
configure({ asyncUtilTimeout: 10_000 });

describe('C-04: scanner bursts at the POS search box (simulated keyboard, no physical scanner)', () => {
    it.each([400, 320, 280, 150, 50])(
        'adds the 5 scanned products when codes arrive %i ms apart',
        async (gap) => {
            renderPos();
            await scanAll(gap);

            expect({ gap, cartLines: cartLines(), leftover: (screen.getByLabelText('Buscar producto') as HTMLInputElement).value }).toEqual({
                gap,
                cartLines: 5,
                leftover: '',
            });
        },
        20000,
    );
});

/** Sends one code the way a scanner does and waits `gapMs` before the next one. */
async function scan(code: string, gapMs = 30) {
    const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
    await act(async () => {
        typeInto(box, code);
        fireEvent.keyDown(window, { key: 'Enter' });
    });
    await act(async () => {
        await wait(gapMs);
    });
}

/**
 * Waits until the queue is idle: nothing in flight and no new search for a stretch longer than the 250 ms search delay.
 * What is asserted afterwards no longer depends on how fast the machine is, only on the work having finished.
 */
async function settle() {
    let quietTicks = 0;
    let seen = -1;
    const deadline = Date.now() + 40_000;
    while (quietTicks < 5) {
        await act(async () => {
            await wait(100);
        });
        if (inflight.size === 0 && searched.length === seen) quietTicks++;
        else quietTicks = 0;
        seen = searched.length;
        if (Date.now() > deadline) throw new Error('The scan queue did not settle: ' + JSON.stringify(searched.slice(-12)) + inflight.size);
    }
}
const boxValue = () => (screen.getByLabelText('Buscar producto') as HTMLInputElement).value;
const quantityOf = (name: string) => (screen.getByLabelText(`Cantidad de ${name}`) as HTMLInputElement).value;

describe('scanner queue', () => {
    it('empties the search box as soon as Enter arrives, before the product is found', async () => {
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;

        await act(async () => {
            fireEvent.change(box, { target: { value: 'ADVILMAX' } });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        expect(box.value).toBe('');
        await settle();

        expect(box.value).toBe('');
        expect(cartLines()).toBe(1);
    });

    it('starts the next code clean even when the previous one is still being looked up', async () => {
        latency.ms = 400;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;

        await act(async () => {
            fireEvent.change(box, { target: { value: 'ADVILMAX' } });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await act(async () => {
            fireEvent.change(box, { target: { value: 'ALK' } });
        });
        expect(box.value).toBe('ALK');
        await settle();

        expect(box.value).toBe('ALK');
        expect(cartLines()).toBe(1);
    });

    it('looks the codes up one by one, in the order they were read', async () => {
        renderPos();
        for (const product of scanProducts) await scan(product.code, 5);
        await settle();

        expect(searched.filter((q) => scanProducts.some((p) => p.code === q))).toEqual(scanProducts.map((p) => p.code));
    });

    it('counts the same code scanned twice in a burst as two units', async () => {
        renderPos();
        await scan('ADVILMAX', 5);
        await scan('ADVILMAX', 5);
        await scan('ADVILMAX', 5);
        await settle();

        expect(quantityOf('Producto ADVILMAX')).toBe('3');
    });

    it('does not add the product again when Enter is pressed twice for one code', async () => {
        renderPos();
        await scan('ADVILMAX', 0);
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(quantityOf('Producto ADVILMAX')).toBe('1');
        expect(searched.filter((q) => q === 'ADVILMAX')).toHaveLength(1);
    });

    it('ignores Enter on an empty box', async () => {
        renderPos();
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(searched).toEqual([]);
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('warns about a code that does not exist and keeps adding the next ones', async () => {
        renderPos();
        await scan('ADVILMAX', 5);
        await scan('NO-EXISTE', 5);
        await scan('ALKASELT', 5);
        await settle();

        expect(toast.error).toHaveBeenCalledWith('No se encontró «NO-EXISTE»', expect.anything());
        expect(cartLines()).toBe(2);
        expect(boxValue()).toBe('');
    });

    it('warns about a sold-out product, naming it, and keeps going', async () => {
        renderPos();
        await scan('AGOTADO', 5);
        await scan('ALKASELT', 5);
        await settle();

        expect(toast.error).toHaveBeenCalledWith('Sin stock: Producto agotado', expect.anything());
        expect(screen.queryByLabelText('Cantidad de Producto agotado')).toBeNull();
        expect(quantityOf('Producto ALKASELT')).toBe('1');
    });

    it('warns about an expired product apart from a sold-out one', async () => {
        renderPos();
        await scan('VENCIDO', 5);
        await scan('ALKASELT', 5);
        await settle();

        expect(toast.error).toHaveBeenCalledWith('Vencido o bloqueado: Producto vencido', expect.anything());
        expect(screen.queryByLabelText('Cantidad de Producto vencido')).toBeNull();
        expect(cartLines()).toBe(1);
    });

    it('stops at the stock of a product scanned more times than there are units', async () => {
        renderPos();
        await scan('ULTIMO', 5);
        await scan('ULTIMO', 5);
        await scan('ALKASELT', 5);
        await settle();

        expect(quantityOf('Producto último')).toBe('1');
        expect(toast.error).toHaveBeenCalledWith('Stock máximo: Producto último', expect.anything());
        expect(quantityOf('Producto ALKASELT')).toBe('1');
    });

    it('says the search failed for one code and keeps going when the network drops for a moment', async () => {
        brokenCodes.add('AMBAD-GF');
        renderPos();
        await scan('ADVILMAX', 5);
        await scan('AMBAD-GF', 5);
        await scan('ALKASELT', 5);
        await settle();

        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('No se pudo buscar «AMBAD-GF»'), expect.anything());
        expect(cartLines()).toBe(2);
    });

    it('still adds the highlighted result with Enter when the list is already on screen', async () => {
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            fireEvent.change(box, { target: { value: 'ADVILMAX' } });
        });
        await screen.findByRole('option', { name: /Agregar Producto ADVILMAX/ });
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(quantityOf('Producto ADVILMAX')).toBe('1');
        expect(searched.filter((q) => q === 'ADVILMAX')).toHaveLength(1);
    });

    it('does not leave results of a cleared code under the empty box', async () => {
        renderPos();
        await scan('ADVILMAX', 0);
        await settle();

        expect(screen.queryByRole('option', { name: /Agregar Producto ADVILMAX/ })).toBeNull();
    });

    it('drops what is still waiting when the page is closed', async () => {
        const view = renderPos();
        await scan('ADVILMAX', 0);
        await scan('ALKASELT', 0);
        view.unmount();
        await act(async () => {
            await wait(300);
        });

        expect(toast.error).not.toHaveBeenCalled();
    });
});

describe('typed names', () => {
    it('adds the first result when a name is typed and Enter comes before the search answers', async () => {
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;

        await act(async () => {
            fireEvent.change(box, { target: { value: 'ADVIL' } });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(quantityOf('Producto ADVILMAX')).toBe('1');
        expect(box.value).toBe('');
        expect(toast.error).not.toHaveBeenCalled();
    });

    it('says nothing was found and brings the text back, selected, so it can be corrected', async () => {
        latency.ms = 400;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;

        await act(async () => {
            fireEvent.change(box, { target: { value: 'ZZZ' } });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        expect(box.value).toBe('');
        await settle();

        expect(toast.error).toHaveBeenCalledWith('No se encontró «ZZZ»', expect.anything());
        expect(box.value).toBe('ZZZ');
        expect(box.selectionStart).toBe(0);
        expect(box.selectionEnd).toBe(3);
        expect(cartLines()).toBe(0);
    });

    it('does not bring the text back over what was typed meanwhile', async () => {
        latency.ms = 300;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;

        await act(async () => {
            fireEvent.change(box, { target: { value: 'ZZZ' } });
            fireEvent.keyDown(window, { key: 'Enter' });
            fireEvent.change(box, { target: { value: 'A' } });
        });
        await settle();

        expect(box.value).toBe('A');
    });

    it('does not bring the text back after a later Enter emptied the box again', async () => {
        latency.ms = 300;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;

        await act(async () => {
            fireEvent.change(box, { target: { value: 'ZZZ' } });
            fireEvent.keyDown(window, { key: 'Enter' });
            fireEvent.change(box, { target: { value: 'ADVILMAX' } });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(box.value).toBe('');
        expect(cartLines()).toBe(1);
    });

    it('looks the text up again when Enter is pressed once more after a failure', async () => {
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            fireEvent.change(box, { target: { value: 'ZZZ' } });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        // One lookup per Enter, and no list search for the text that was brought back.
        expect(searched.filter((q) => q === 'ZZZ')).toHaveLength(2);
    });
});

describe('the same text, the same product', () => {
    const exactAmb = { ...scanProducts[0], id: 400, name: 'Producto AMB', code: 'AMB' };

    it('adds the product whose code is exactly the text, with the list on screen or not', async () => {
        overrides.AMB = [scanProducts[2], exactAmb];
        for (const waitForList of [true, false]) {
            const view = renderPos();
            const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
            await act(async () => {
                fireEvent.change(box, { target: { value: 'AMB' } });
                if (!waitForList) fireEvent.keyDown(window, { key: 'Enter' });
            });
            if (waitForList) {
                await screen.findByRole('option', { name: /Agregar Producto AMBAD-GF/ });
                await act(async () => {
                    fireEvent.keyDown(window, { key: 'Enter' });
                });
            }
            await settle();

            expect(screen.queryByLabelText('Cantidad de Producto AMB')).not.toBeNull();
            expect(screen.queryByLabelText('Cantidad de Producto AMBAD-GF')).toBeNull();
            view.unmount();
            sessionStorage.clear();
        }
    });

    it('takes the highlighted result when no code matches exactly', async () => {
        overrides.AMB = [scanProducts[2], scanProducts[3]];
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            fireEvent.change(box, { target: { value: 'AMB' } });
        });
        await screen.findByRole('option', { name: /Agregar Producto AMBPE-MK/ });
        await act(async () => {
            fireEvent.keyDown(window, { key: 'ArrowDown' });
        });
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(screen.queryByLabelText('Cantidad de Producto AMBPE-MK')).not.toBeNull();
    });
});

describe('a page that is slow to handle the keys (cold start)', () => {
    it('adds every code of a burst typed key by key, however late the page is for each key', async () => {
        latency.ms = 200;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        for (const product of scanProducts.slice(0, 4)) {
            for (const char of product.code) {
                await act(async () => {
                    typeInto(box, char);
                    await wait(90);
                });
            }
            await act(async () => {
                fireEvent.keyDown(window, { key: 'Enter' });
            });
        }
        await settle();

        expect(cartLines()).toBe(4);
        expect(toast.error).not.toHaveBeenCalled();
        expect(box.value).toBe('');
    });

    it('keeps what a person typed after an Enter that is still being looked up', async () => {
        latency.ms = 400;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            fireEvent.change(box, { target: { value: 'ADVIL' } });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await act(async () => {
            await wait(100);
            fireEvent.change(box, { target: { value: 'M' } });
        });
        await act(async () => {
            await wait(200);
            fireEvent.change(box, { target: { value: 'MA' } });
        });

        expect(box.value).toBe('MA');
    });
});

describe('races between the box, the searches and the queue', () => {
    it('does not merge the next code into the text brought back after a code that was not found', async () => {
        latency.ms = 5;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'NO-EXISTE');
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();
        expect(box.value).toBe('NO-EXISTE');
        expect(box.selectionEnd).toBe(box.value.length);

        await act(async () => {
            typeInto(box, 'ALKASELT');
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(quantityOf('Producto ALKASELT')).toBe('1');
        expect(box.value).toBe('');
    });

    it('leaves the box empty after a code whose product cannot be sold, so the next code starts clean', async () => {
        latency.ms = 5;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        for (const code of ['AGOTADO', 'VENCIDO', 'ALKASELT']) {
            await act(async () => {
                typeInto(box, code);
                fireEvent.keyDown(window, { key: 'Enter' });
            });
            await settle();
            expect(box.value).toBe('');
            expect(box.selectionStart).toBe(box.selectionEnd);
        }

        expect(toast.error).toHaveBeenCalledWith('Sin stock: Producto agotado', expect.anything());
        expect(toast.error).toHaveBeenCalledWith('Vencido o bloqueado: Producto vencido', expect.anything());
        expect(quantityOf('Producto ALKASELT')).toBe('1');
        expect(cartLines()).toBe(1);
    });

    it('ignores the late answer of a list search that was still in flight when Enter sent its text to the queue', async () => {
        delays.ADV = 600;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'ADV');
        });
        // The list search starts after its 250 ms delay and is still waiting for its answer when Enter comes.
        await waitFor(() => expect(searched.filter((q) => q === 'ADV')).toHaveLength(1));
        delays.ADV = 5;
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(box.value).toBe('');
        expect(screen.queryByRole('option', { name: /^Agregar Producto/ })).toBeNull();
        expect(quantityOf('Producto ADVILMAX')).toBe('1');
    });

    it('takes the answers of the codes in the order they were sent, whichever answers first', async () => {
        delays.ADVILMAX = 300;
        delays.ALKASELT = 5;
        renderPos();
        await scan('ADVILMAX', 0);
        await scan('ALKASELT', 0);
        await settle();

        expect(cartLines()).toBe(2);
        expect(screen.getAllByLabelText(/^Cantidad de/).map((input) => input.getAttribute('aria-label'))).toEqual([
            'Cantidad de Producto ALKASELT',
            'Cantidad de Producto ADVILMAX',
        ]);
    });

    it('puts the text back, selected, when a typed name leads to a product that cannot be sold', async () => {
        latency.ms = 5;
        overrides.agot = [soldOut];
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'agot');
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(toast.error).toHaveBeenCalledWith('Sin stock: Producto agotado', expect.anything());
        expect(box.value).toBe('agot');
        expect(box.selectionStart).toBe(0);
        expect(box.selectionEnd).toBe(4);
    });

    it('takes the highlighted result when ArrowDown and Enter come one right after the other, with no pause for the screen to settle', async () => {
        overrides.AMB = [scanProducts[2], scanProducts[3]];
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'AMB');
        });
        await screen.findByRole('option', { name: /Agregar Producto AMBPE-MK/ });
        await act(async () => {
            fireEvent.keyDown(window, { key: 'ArrowDown' });
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(screen.queryByLabelText('Cantidad de Producto AMBPE-MK')).not.toBeNull();
        expect(screen.queryByLabelText('Cantidad de Producto AMBAD-GF')).toBeNull();
    });

    it('drops the late answer of a search made before the category changed', async () => {
        // The old search answers 150 ms after the click, inside the 250 ms the new one still waits to start.
        delays.ADV = 150;
        renderPos(categoryList);
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'ADV');
        });
        await waitFor(() => expect(searched.filter((q) => q === 'ADV')).toHaveLength(1));
        delays.ADV = 5;
        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Analgésicos' }));
            await wait(200);
        });

        // Nothing of the old category's list may be on screen while the new search has not answered yet.
        expect(screen.queryByRole('option', { name: /^Agregar Producto ADVILMAX/ })).toBeNull();
        await settle();

        const categories = vi.mocked(fetch).mock.calls.map(([url]) => new URL(String(url), 'http://localhost').searchParams.get('category_id'));
        expect(categories.filter((c) => c === '1')).toHaveLength(1);
        expect(screen.getAllByRole('option', { name: /^Agregar Producto ADVILMAX/ })).toHaveLength(1);
    });

    it('keeps showing that it is searching while a newer search waits, after the search an Enter dropped answers', async () => {
        delays.ADV = 150;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'ADV');
        });
        await waitFor(() => expect(searched.filter((q) => q === 'ADV')).toHaveLength(1));
        delays.ADV = 5;
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
            typeInto(box, 'ALK');
            // The dropped search answers here, while 'ALK' is still waiting for its turn.
            await wait(200);
        });

        expect(screen.queryByText('Buscando...')).not.toBeNull();
        await settle();
        expect(screen.queryByText('Buscando...')).toBeNull();
    });

    it('adds the first result of a typed name when the list answers late, and the late list never shows', async () => {
        delays.ADVIL = 700;
        renderPos();
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'ADVIL');
        });
        await waitFor(() => expect(searched.filter((q) => q === 'ADVIL')).toHaveLength(1));
        delays.ADVIL = 5;
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();
        await act(async () => {
            await wait(800);
        });

        expect(quantityOf('Producto ADVILMAX')).toBe('1');
        expect(box.value).toBe('');
        expect(screen.queryByRole('option', { name: /^Agregar Producto/ })).toBeNull();
    });
});

describe('Enter with a category chosen', () => {
    const pressCategory = (name: string) => fireEvent.click(screen.getByRole('button', { name }));

    it('adds from the list of the category just chosen, never from the list of the one before', async () => {
        renderPos(categoryList);
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'Producto');
        });
        // The list without category is on screen; its first product (ADVILMAX) belongs to category 1.
        await screen.findByRole('option', { name: /^Agregar Producto ADVILMAX/ });

        await act(async () => {
            pressCategory('Vitaminas');
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(screen.queryByLabelText('Cantidad de Producto ADVILMAX')).toBeNull();
        expect(quantityOf('Producto ALKASELT')).toBe('1');
        expect(cartLines()).toBe(1);
    });

    it('adds from the list of the category when it has already answered', async () => {
        renderPos(categoryList);
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'Producto');
            pressCategory('Vitaminas');
        });
        await screen.findByRole('option', { name: /^Agregar Producto ALKASELT/ });
        await act(async () => {
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(quantityOf('Producto ALKASELT')).toBe('1');
        expect(cartLines()).toBe(1);
    });

    it('adds nothing from another category and says there are no results in this one', async () => {
        renderPos(categoryList);
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            typeInto(box, 'ADVIL');
            pressCategory('Vitaminas');
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(cartLines()).toBe(0);
        expect(toast.error).toHaveBeenCalledWith('No hay resultados para «ADVIL» en esta categoría', expect.anything());
        expect(box.value).toBe('ADVIL');
    });

    it('still finds a product by its exact code whatever the category chosen, as a scanner does', async () => {
        renderPos(categoryList);
        const box = screen.getByLabelText('Buscar producto') as HTMLInputElement;
        await act(async () => {
            pressCategory('Vitaminas');
            typeInto(box, 'ADVILMAX');
            fireEvent.keyDown(window, { key: 'Enter' });
        });
        await settle();

        expect(quantityOf('Producto ADVILMAX')).toBe('1');
        expect(box.value).toBe('');
    });
});
