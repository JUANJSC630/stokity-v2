/** What the POS does with a code read by the phone's camera: the same as a hardware scanner, but by exact code. */
import { act, configure, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import PosIndex from '../index';

const env = vi.hoisted(() => ({
    play: vi.fn(),
    onDetect: null as null | ((code: string) => Promise<{ kind: string; text: string; close?: boolean }>),
    scanButtonProps: null as null | Record<string, unknown>,
}));

// These tests wait on timers and requests: a slow machine must not turn a late answer into a failure.
vi.setConfig({ testTimeout: 20_000 });
configure({ asyncUtilTimeout: 10_000 });

vi.mock('@inertiajs/react', () => ({
    router: { post: vi.fn(), patch: vi.fn(), delete: vi.fn(), visit: vi.fn() },
    Head: () => null,
    usePage: vi.fn(() => ({
        props: { auth: { user: { id: 7, branch_id: 1 } }, flash: {}, business: { module_config: {}, brand_color: '#C4686F' } },
    })),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('react-hot-toast', () => ({ default: Object.assign(vi.fn(), { error: vi.fn(), success: vi.fn(), dismiss: vi.fn() }) }));
vi.mock('@/hooks/use-polling', () => ({ usePolling: vi.fn() }));
vi.mock('@/hooks/use-sound', () => ({ useSound: () => ({ play: env.play }) }));
vi.mock('@/hooks/use-printer', () => ({
    usePrinter: () => ({
        status: 'unavailable',
        printers: [],
        selectedPrinter: '',
        autoPrint: false,
        connect: vi.fn(),
        setSelectedPrinter: vi.fn(),
        printReceipt: vi.fn(),
    }),
}));
vi.mock('@/components/PaymentMethodSelect', () => ({ default: () => <div /> }));
vi.mock('@/components/ui/select', () => ({
    Select: ({ value, children }: { value?: string; children: ReactNode }) => <select value={value}>{children}</select>,
    SelectTrigger: () => null,
    SelectValue: () => null,
    SelectContent: ({ children }: { children: ReactNode }) => <>{children}</>,
    SelectItem: ({ value, children }: { value: string; children: ReactNode }) => <option value={value}>{children}</option>,
}));
vi.mock('@/components/scanner/scan-button', () => ({
    ScanButton: (props: { onDetect: (code: string) => Promise<{ kind: string; text: string; close?: boolean }>; label: string }) => {
        env.onDetect = props.onDetect;
        env.scanButtonProps = props;
        return <button type="button">{props.label}</button>;
    },
}));

const collar = {
    id: 11,
    name: 'Collar de perlas Luna',
    code: 'COL-001',
    sale_price: 45000,
    tax: 0,
    stock: 12,
    type: 'producto',
    variable_price: false,
    image_url: '',
};
const aretes = {
    id: 12,
    name: 'Aretes dorados',
    code: 'ARE-014',
    sale_price: 38500,
    tax: 19,
    stock: 3,
    type: 'producto',
    variable_price: false,
    image_url: '',
};
const agotada = {
    id: 13,
    name: 'Pulsera agotada',
    code: 'PUL-032',
    sale_price: 12000,
    tax: 0,
    stock: 0,
    type: 'producto',
    variable_price: false,
    image_url: '',
};
const arreglo = {
    id: 14,
    name: 'Arreglo de joyería',
    code: 'SRV-001',
    sale_price: 20000,
    tax: 0,
    stock: 0,
    type: 'servicio',
    variable_price: true,
    image_url: '',
};
const caja = { ...collar, id: 15, name: 'Aspirina', code: 'ASP', scanned_presentation: { id: 1, name: 'Caja x30', units: 30 }, stock: 100 };

const clients = [{ id: 1, name: 'Consumidor Final', document: '222222222', is_wholesale: false, wholesale_discount_pct: null }];
const session = { id: 5, branch_id: 1, opened_by_user_id: 7, status: 'open', opening_amount: 0, opened_at: new Date().toISOString() };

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

/** Answers every search with the products whose code is the one asked for, as the server does for an exact code. */
function serverWith(...catalog: Record<string, unknown>[]) {
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string) => {
            const q = new URL(String(url), 'http://localhost').searchParams.get('q') ?? '';
            return { ok: true, json: async () => catalog.filter((product) => String(product.code).toLowerCase() === q.toLowerCase()) };
        }),
    );
}

async function scan(code: string) {
    let result: { kind: string; text: string; close?: boolean } | undefined;
    await act(async () => {
        result = await env.onDetect!(code);
    });
    return result!;
}

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    vi.stubGlobal('IntersectionObserver', NoopObserver);
    vi.stubGlobal('route', (name: string) => `/${name}`);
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
    env.onDetect = null;
    serverWith(collar, aretes, agotada, arreglo, caja);
});

describe('POS: camera scanner', () => {
    it('puts a camera button beside the search box that keeps scanning product after product', () => {
        renderPos();

        expect(screen.getByRole('button', { name: 'Escanear con la cámara' })).toBeInTheDocument();
        expect(env.scanButtonProps).toMatchObject({ mode: 'continuous', beep: false });
    });

    it('adds the product whose code was read and says so', async () => {
        renderPos();

        const result = await scan('COL-001');

        expect(result).toEqual({ kind: 'ok', text: 'Agregado: Collar de perlas Luna' });
        expect(screen.getByLabelText('Cantidad de Collar de perlas Luna')).toHaveValue('1');
        expect(env.play).toHaveBeenCalledWith('success');
    });

    it('looks the product up by its exact code, without touching the search box', async () => {
        renderPos();

        await scan('COL-001');

        expect(fetch).toHaveBeenCalledWith('/api.products.search?q=COL-001');
        expect(screen.getByLabelText('Buscar producto')).toHaveValue('');
    });

    it('adds the same product again when it is scanned again', async () => {
        renderPos();

        await scan('COL-001');
        await scan('COL-001');

        expect(screen.getByLabelText('Cantidad de Collar de perlas Luna')).toHaveValue('2');
    });

    it('adds a different product to the cart on the next code', async () => {
        renderPos();

        await scan('COL-001');
        await scan('ARE-014');

        expect(screen.getByLabelText('Cantidad de Collar de perlas Luna')).toBeInTheDocument();
        expect(screen.getByLabelText('Cantidad de Aretes dorados')).toBeInTheDocument();
    });

    it('does not add a product that only matches by name, and says the code was not found', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({ ok: true, json: async () => [{ ...collar, code: 'OTRO', name: 'Contiene 7701234567890' }] })),
        );
        renderPos();

        const result = await scan('7701234567890');

        expect(result).toEqual({ kind: 'error', text: 'No se encontró «7701234567890»' });
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
        expect(env.play).toHaveBeenCalledWith('error');
    });

    it('finds a product saved as UPC-A when the camera read an EAN-13 with a leading zero', async () => {
        serverWith({ ...collar, code: '012345678905' });
        renderPos();

        const result = await scan('0012345678905');

        expect(result.kind).toBe('ok');
        expect(vi.mocked(fetch).mock.calls.filter(([url]) => String(url).includes('products.search'))).toHaveLength(2);
        expect(screen.getByLabelText('Cantidad de Collar de perlas Luna')).toBeInTheDocument();
    });

    it('adds the units of a box when its barcode is the one read', async () => {
        serverWith(caja);
        renderPos();

        await scan('ASP');

        expect(screen.getByLabelText('Cantidad de Aspirina')).toHaveValue('30');
    });

    it('refuses a sold-out product and keeps the cart empty', async () => {
        renderPos();

        const result = await scan('PUL-032');

        expect(result).toEqual({ kind: 'error', text: 'Sin stock: Pulsera agotada' });
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('refuses a product whose whole stock is expired, saying so instead of a generic warning', async () => {
        serverWith({
            ...collar,
            code: 'VENCIDO',
            name: 'Jarabe vencido',
            stock: 6,
            expiry: { sellable_stock: 0, next_batch: 'L1', next_band: 'expired', next_days: -9 },
        });
        renderPos();

        const result = await scan('VENCIDO');

        expect(result).toEqual({ kind: 'error', text: 'Vencido o bloqueado: Jarabe vencido' });
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
    });

    it('says the maximum was reached instead of claiming it added one more', async () => {
        renderPos();

        const results = [await scan('ARE-014'), await scan('ARE-014'), await scan('ARE-014'), await scan('ARE-014')];

        expect(results.map((result) => result.kind)).toEqual(['ok', 'ok', 'ok', 'error']);
        expect(results[3].text).toBe('Stock máximo: Aretes dorados');
        expect(screen.getByLabelText('Cantidad de Aretes dorados')).toHaveValue('3');
    });

    it('opens the price box for a service priced at each sale and closes the camera to let it be typed', async () => {
        renderPos();

        const result = await scan('SRV-001');

        expect(result).toEqual({ kind: 'ok', text: 'Arreglo de joyería: escribe el precio', close: true });
        await waitFor(() => expect(screen.getByRole('textbox', { name: 'Precio del servicio' })).toBeInTheDocument());
    });

    it('says the search failed when the server cannot be reached, without adding anything', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({ ok: false, json: async () => [] })),
        );
        renderPos();

        const result = await scan('COL-001');

        expect(result).toEqual({ kind: 'error', text: 'No se pudo buscar el producto. Revisa tu conexión.' });
        expect(screen.getByText('Carrito vacío')).toBeInTheDocument();
        expect(env.play).toHaveBeenCalledWith('error');
    });
});
