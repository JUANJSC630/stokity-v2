import { scanLater } from '@/tests/scan-button-mock';
import { router } from '@inertiajs/react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ComponentProps, ReactNode } from 'react';
import toast from 'react-hot-toast';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import Create from '../create';

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));
const page = vi.hoisted(() => ({ permissions: ['pos.apply_discount'] as string[], includesVat: false }));

vi.mock('@inertiajs/react', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/react')>()),
    router: { post: vi.fn(), reload: vi.fn() },
    Head: () => null,
    Link: 'a',
    usePage: vi.fn(() => ({
        props: {
            auth: { user: { id: 7, branch_id: 1 }, permissions: page.permissions },
            business: { brand_color: '#C4686F', prices_include_vat: page.includesVat },
        },
    })),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/components/clients', () => ({ CardCreateClient: () => <div>crear-cliente</div> }));
vi.mock('react-hot-toast', () => ({ default: { error: vi.fn(), success: vi.fn() } }));
vi.mock('@/components/PaymentMethodSelect', () => ({
    default: ({ onValueChange }: { onValueChange: (value: string) => void }) => (
        <div>
            <button type="button" onClick={() => onValueChange('cash')}>
                pago-efectivo
            </button>
            <button type="button" onClick={() => onValueChange('transfer')}>
                pago-transferencia
            </button>
        </div>
    ),
}));

const products = [
    { id: 11, name: 'Collar de perlas Luna', code: 'COL-001', sale_price: 45000, tax: 0, stock: 12, image_url: '' },
    { id: 12, name: 'Aretes dorados', code: 'ARE-014', sale_price: 38500, tax: 19, stock: 3, image_url: '' },
    { id: 13, name: 'Pulsera agotada', code: 'PUL-032', sale_price: 12000, tax: 0, stock: 0, image_url: '' },
];

const props = {
    branches: [{ id: 1, name: 'Centro' }],
    clients: [
        { id: 1, name: 'Consumidor Final' },
        { id: 3, name: 'María Gómez' },
        { id: 4, name: 'Ferretería Mayor', is_wholesale: true, wholesale_discount_pct: '15.00' },
    ],
    sellers: [],
    discountCap: 10,
} as unknown as ComponentProps<typeof Create>;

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
    page.permissions = ['pos.apply_discount'];
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({ ok: true, json: async () => products })),
    );
});

async function addFromSearch(term: string, name: string) {
    fireEvent.change(screen.getByLabelText('Buscar producto'), { target: { value: term } });
    fireEvent.click(await screen.findByRole('button', { name: `Agregar ${name}` }, { timeout: 2000 }));
}

const normalize = (text: string | null) => (text ?? '').replace(/\s/g, ' ');
const totalOf = () => screen.getAllByText(/^\$\s[\d.]+$/, { selector: '.sr-only' }).map((el) => normalize(el.textContent));

describe('Sales create', () => {
    it('starts empty with a hint to search', () => {
        render(<Create {...props} />);

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Nueva venta');
        expect(screen.getByText('Escribe al menos 2 letras para buscar.')).toBeInTheDocument();
        expect(screen.getByText(/Aún no hay productos/)).toBeInTheDocument();
    });

    it('searches products and shows price and stock, disabling those without stock', async () => {
        render(<Create {...props} />);

        fireEvent.change(screen.getByLabelText('Buscar producto'), { target: { value: 'co' } });

        expect(await screen.findByRole('button', { name: 'Agregar Collar de perlas Luna' }, { timeout: 2000 })).toBeEnabled();
        expect(screen.getByText('Sin stock')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Agregar Pulsera agotada' })).toBeDisabled();
    });

    it('adds a product to the sale and updates the total with its tax', async () => {
        render(<Create {...props} />);

        await addFromSearch('ar', 'Aretes dorados');

        expect(screen.getAllByText('Aretes dorados').length).toBeGreaterThan(0);
        await waitFor(() => expect(totalOf()).toContain('$ 45.815'));
    });

    it('charges the price as it is, and names the base and the IVA inside it, when the business prices with the IVA included', async () => {
        page.includesVat = true;
        render(<Create {...props} />);

        await addFromSearch('ar', 'Aretes dorados');

        await waitFor(() => expect(totalOf()).toContain('$ 38.500'));
        expect(screen.getByText('Base sin IVA', { selector: 'dt' })).toBeInTheDocument();
        expect(screen.getByText('IVA incluido', { selector: 'dt' })).toBeInTheDocument();
        expect(screen.queryByText('Impuesto', { selector: 'dt' })).not.toBeInTheDocument();
        expect(screen.getAllByText(/IVA 19% incluido/).length).toBeGreaterThan(0);
        page.includesVat = false;
    });

    it('keeps the quantity inside the stock and shows when the maximum is reached', async () => {
        render(<Create {...props} />);
        await addFromSearch('ar', 'Aretes dorados');

        const more = screen.getAllByRole('button', { name: 'Más Aretes dorados' })[0];
        fireEvent.click(more);
        fireEvent.click(more);

        expect(more).toBeDisabled();
        expect(screen.getAllByText('máx.').length).toBeGreaterThan(0);
        expect(screen.getAllByRole('button', { name: 'Menos Aretes dorados' })[0]).toBeEnabled();
    });

    it('applies a percentage discount to the gross amount', async () => {
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');

        fireEvent.click(screen.getByRole('button', { name: 'Porcentaje %' }));
        fireEvent.change(screen.getByLabelText('Porcentaje de descuento'), { target: { value: '10' } });

        await waitFor(() => expect(totalOf()).toContain('$ 40.500'));
        expect(screen.getAllByText(/− \$ 4\.500/).length).toBeGreaterThan(0);
    });

    it('limits the discount to the cap of the role and does not send a sale over it', async () => {
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'Porcentaje %' }));

        expect(screen.getByLabelText('Porcentaje de descuento')).toHaveAttribute('max', '10');
        fireEvent.change(screen.getByLabelText('Porcentaje de descuento'), { target: { value: '25' } });

        expect(screen.getByRole('alert')).toHaveTextContent('Tu rol permite descuentos de hasta 10%');
        fireEvent.submit(screen.getByRole('button', { name: 'Registrar venta' }).closest('form') as HTMLFormElement);
        expect(router.post).not.toHaveBeenCalled();
        expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('hasta 10%'), { id: 'sale-discount' });
    });

    async function pickClient(name: string) {
        const user = userEvent.setup();
        await user.click(screen.getByRole('combobox', { name: /Cliente/ }));
        await user.click(await screen.findByRole('option', { name }));
    }

    it('applies the wholesale rate of the client, over the cap, without asking for a manual discount', async () => {
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');

        await pickClient('Ferretería Mayor');

        expect(screen.getByLabelText('Porcentaje de descuento')).toHaveValue(15);
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        await waitFor(() => expect(totalOf()).toContain('$ 38.250'));
    });

    it('applies the wholesale rate for a role that cannot discount by hand and shows it without controls', async () => {
        page.permissions = [];
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');

        await pickClient('Ferretería Mayor');

        expect(screen.getByText(/Descuento mayorista de este cliente/)).toHaveTextContent('15%');
        expect(screen.queryByLabelText('Porcentaje de descuento')).not.toBeInTheDocument();
        await waitFor(() => expect(totalOf()).toContain('$ 38.250'));
    });

    it('keeps a discount typed by hand when the client changes, and drops only the one from the wholesale rate', async () => {
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'Porcentaje %' }));
        fireEvent.change(screen.getByLabelText('Porcentaje de descuento'), { target: { value: '7' } });

        await pickClient('María Gómez');
        expect(screen.getByLabelText('Porcentaje de descuento')).toHaveValue(7);

        await pickClient('Ferretería Mayor');
        expect(screen.getByLabelText('Porcentaje de descuento')).toHaveValue(15);
        expect(screen.getByLabelText('Porcentaje de descuento')).not.toHaveAttribute('max');
        expect(screen.queryByText(/^Máximo/)).not.toBeInTheDocument();

        await pickClient('María Gómez');
        expect(screen.queryByLabelText('Porcentaje de descuento')).not.toBeInTheDocument();
    });

    it('shows no discount section to a role without the permission', () => {
        page.permissions = [];
        render(<Create {...props} />);

        expect(screen.queryByRole('button', { name: 'Porcentaje %' })).not.toBeInTheDocument();
    });

    it('refuses to register a sale without products', () => {
        render(<Create {...props} />);

        fireEvent.submit(screen.getByRole('button', { name: 'Registrar venta' }).closest('form') as HTMLFormElement);

        expect(toast.error).toHaveBeenCalledWith('Debes agregar al menos un producto a la venta.');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('asks for enough cash and fills the amount with the quick buttons', async () => {
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'pago-efectivo' }));

        fireEvent.submit(screen.getByRole('button', { name: 'Registrar venta' }).closest('form') as HTMLFormElement);
        expect(toast.error).toHaveBeenCalled();
        expect(router.post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: '10 mil' }));
        expect(normalize((screen.getByLabelText(/Con cuánto paga/) as HTMLInputElement).value)).toBe('50.000');
        expect(within(screen.getByText('Cambio').parentElement as HTMLElement).getByText(/5\.000/)).toBeInTheDocument();
    });

    it('posts the sale with the products, totals and payment method', async () => {
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');
        fireEvent.click(screen.getByRole('button', { name: 'pago-transferencia' }));

        fireEvent.submit(screen.getByRole('button', { name: 'Registrar venta' }).closest('form') as HTMLFormElement);

        expect(router.post).toHaveBeenCalledTimes(1);
        const [url, data] = vi.mocked(router.post).mock.calls[0] as unknown as [string, Record<string, unknown>];
        expect(url).toBe('/sales.store');
        expect(data).toMatchObject({
            payment_method: 'transfer',
            branch_id: '1',
            seller_id: '7',
            total: '45000.00',
            products: [{ id: 11, quantity: 1, price: 45000, subtotal: 45000 }],
        });
    });

    it('removes a product from the sale', async () => {
        render(<Create {...props} />);
        await addFromSearch('co', 'Collar de perlas Luna');

        fireEvent.click(screen.getByRole('button', { name: 'Quitar Collar de perlas Luna' }));

        await waitFor(() => expect(screen.getByText(/Aún no hay productos/)).toBeInTheDocument());
    });

    it('opens the new client dialog', () => {
        render(<Create {...props} />);

        fireEvent.click(screen.getByRole('button', { name: 'Crear cliente' }));

        expect(screen.getByText('crear-cliente')).toBeInTheDocument();
    });
});

describe('Sales create: camera', () => {
    it('adds the product whose exact code was read', async () => {
        render(<Create {...props} />);

        const answer = await scanLater('Escanear productos con la cámara', 'COL-001');

        expect(answer).toEqual({ kind: 'ok', text: 'Agregado: Collar de perlas Luna' });
        expect(fetch).toHaveBeenCalledWith('/api/products/search?q=COL-001', expect.anything());
        expect(await screen.findByText(/Collar de perlas Luna/, { selector: 'p, span' })).toBeInTheDocument();
    });

    it('does not add a product that only matches by name, and says the code was not found', async () => {
        render(<Create {...props} />);

        const answer = await scanLater('Escanear productos con la cámara', 'LUNA');

        expect(answer).toEqual({ kind: 'error', text: 'No se encontró «LUNA»' });
        expect(screen.getByText(/Aún no hay productos/)).toBeInTheDocument();
    });

    it('says the search failed when the server cannot be reached', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({ ok: false, json: async () => [] })),
        );
        render(<Create {...props} />);

        const answer = await scanLater('Escanear productos con la cámara', 'COL-001');

        expect(answer).toEqual({ kind: 'error', text: 'No se pudo buscar el producto. Revisa tu conexión.' });
    });
});
