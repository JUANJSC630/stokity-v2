/** Characterization tests for the product form (create and edit): fields, validation, the exact payload and the supplier links. */
import { router } from '@inertiajs/react';
import * as Tooltip from '@radix-ui/react-tooltip';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import axios from 'axios';
import type { ReactNode } from 'react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import CreateProduct from '../create';
import EditProduct from '../edit';

const env = vi.hoisted(() => ({
    post: vi.fn(),
    flash: {} as { error?: string },
    scans: {} as Record<string, (code: string) => unknown>,
    features: [] as string[],
    permissions: [] as string[],
    transform: (data: Record<string, unknown>): Record<string, unknown> => data,
    lastData: {} as Record<string, unknown>,
    hasWebStore: true,
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    return {
        router: { post: vi.fn(), delete: vi.fn() },
        Head: () => null,
        Link: 'a',
        usePage: () => ({
            props: {
                flash: env.flash,
                business: { brand_color: '#C4686F' },
                auth: { permissions: env.permissions },
                hasWebStore: env.hasWebStore,
                features: env.features,
            },
        }),
        useForm: (initial: Record<string, unknown>) => {
            const [data, setAll] = React.useState(initial);
            const [errors, setErrors] = React.useState<Record<string, string>>({});
            env.lastData = data;
            return {
                data,
                errors,
                processing: false,
                setData: (key: string, value: unknown) => setAll((previous) => ({ ...previous, [key]: value })),
                setError: (key: string, message: string) => setErrors((previous) => ({ ...previous, [key]: message })),
                clearErrors: (...keys: string[]) =>
                    setErrors((previous) => (keys.length ? Object.fromEntries(Object.entries(previous).filter(([key]) => !keys.includes(key))) : {})),
                transform: (callback: typeof env.transform) => {
                    env.transform = callback;
                },
                post: (url: string, options: unknown) => env.post(url, options, env.transform(env.lastData)),
            };
        },
    };
});
vi.mock('@/components/scanner/scan-button', () => ({
    ScanButton: ({ label, onDetect }: { label: string; onDetect: (code: string) => unknown }) => {
        env.scans[label] = onDetect;
        return <button type="button">{label}</button>;
    },
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-scroll-to-error', () => ({ useScrollToError: vi.fn() }));
vi.mock('@/lib/image-upload', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@/lib/image-upload')>()),
    prepareImageForUpload: vi.fn(async (file: File) => file),
}));
vi.mock('axios', () => ({
    default: { post: vi.fn(), isAxiosError: (error: unknown) => Boolean((error as { isAxiosError?: boolean })?.isAxiosError) },
}));
vi.mock('@/components/ui/select', () => ({
    Select: ({ value, onValueChange, children }: { value?: string; onValueChange?: (v: string) => void; children: ReactNode }) => (
        <select value={value} onChange={(e) => onValueChange?.(e.target.value)}>
            <option value="">—</option>
            {children}
        </select>
    ),
    SelectTrigger: () => null,
    SelectValue: () => null,
    SelectContent: ({ children }: { children: ReactNode }) => <>{children}</>,
    SelectItem: ({ value, children }: { value: string; children: ReactNode }) => <option value={value}>{children}</option>,
}));

const categories = [
    { id: 1, name: 'Bolsos' },
    { id: 2, name: 'Joyas' },
];
const branches = [
    { id: 1, name: 'Centro' },
    { id: 2, name: 'Norte' },
];
const suppliersList = [
    { id: 11, name: 'Cueros SAS', nit: '900123' },
    { id: 12, name: 'Hilos del Sur', nit: null },
];

const text = (node: HTMLElement) => (node.textContent ?? '').replace(/\s/g, ' ');
const field = (id: string) => document.getElementById(id) as HTMLInputElement;
const typeInto = (id: string, value: string) => fireEvent.change(field(id), { target: { value } });
const combos = () => screen.getAllByRole('combobox') as HTMLSelectElement[];
const supplierPicker = () => combos().find((combo) => within(combo).queryByRole('option', { name: 'Hilos del Sur' })) as HTMLSelectElement;
const chooseVat = () => fireEvent.click(screen.getByRole('button', { name: 'IVA 19%' }));
const submitForm = (button: RegExp | string) => fireEvent.submit(screen.getByRole('button', { name: button }).closest('form') as HTMLFormElement);

function renderCreate(props: { userBranchId?: number | null; suppliers?: unknown[] } = {}) {
    return render(
        <Tooltip.Provider>
            <CreateProduct
                categories={categories as never}
                branches={branches as never}
                suppliers={(props.suppliers ?? []) as never}
                userBranchId={props.userBranchId ?? null}
            />
        </Tooltip.Provider>,
    );
}

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
    vi.stubGlobal('route', (name: string, id?: number) => `/${name}${id ? `/${id}` : ''}`);
});

beforeEach(() => {
    vi.clearAllMocks();
    env.flash = {};
    env.features = [];
    env.permissions = ['products.update', 'products.sync_suppliers', 'batches.manage'];
});

describe('New product', () => {
    it('starts as a product without a tax chosen, active, and no stock typed yet', () => {
        renderCreate();

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Crear Producto');
        expect(field('tax').value).toBe('');
        expect(field('stock').value).toBe('');
        expect(field('min_stock').value).toBe('');
        expect(screen.getByText('Activo')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Volver/ })).toHaveAttribute('href', '/products');
    });

    it('preselects the branch of the user', () => {
        renderCreate({ userBranchId: 2 });

        expect(combos()[1].value).toBe('2');
    });

    it('does not offer a variable price on a product: only services are sold at a typed price', () => {
        renderCreate();

        expect(document.getElementById('variable_price')).toBeNull();
    });

    it('switches to a service: no stock, a variable price option and its own wording', () => {
        renderCreate();

        fireEvent.click(screen.getByRole('button', { name: /Servicio/ }));

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Crear Servicio');
        expect(document.getElementById('stock')).toBeNull();
        expect(document.getElementById('min_stock')).toBeNull();
        expect(screen.getByText('Costo del servicio')).toBeInTheDocument();
        expect(screen.getByText(/Precio base/)).toBeInTheDocument();
        expect(screen.getByLabelText(/No — usar el precio base siempre/)).toBeInTheDocument();
    });

    it('refuses to save until the tax is chosen, and 0 % is a valid choice', () => {
        renderCreate();
        typeInto('sale_price', '1000');

        submitForm(/Guardar Producto/);
        expect(screen.getByText('Elige el IVA del producto.')).toBeInTheDocument();
        expect(env.post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Sin IVA (0%)' }));
        expect(screen.queryByText('Elige el IVA del producto.')).not.toBeInTheDocument();
        submitForm(/Guardar Producto/);
        expect(env.post.mock.calls[0][2]).toMatchObject({ tax: 0 });
    });

    it('reminds a drugstore that many medicines are excluded from IVA', () => {
        env.features = ['drug_info'];
        renderCreate();

        expect(screen.getByText(/Muchos medicamentos están excluidos de IVA/)).toBeInTheDocument();
    });

    it('offers the suppliers of the chosen branch and sends them with the product', () => {
        renderCreate({
            suppliers: [
                { id: 11, name: 'Cueros SAS', nit: null, branch_id: 1 },
                { id: 12, name: 'Hilos del Sur', nit: null, branch_id: 2 },
            ],
        });
        expect(screen.queryByText('Proveedores')).not.toBeInTheDocument();

        fireEvent.change(combos()[1], { target: { value: '1' } });
        const picker = combos().find((combo) => within(combo).queryByRole('option', { name: 'Cueros SAS' })) as HTMLSelectElement;
        expect(within(picker).queryByRole('option', { name: 'Hilos del Sur' })).not.toBeInTheDocument();
        fireEvent.change(picker, { target: { value: '11' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar' }));
        typeInto('sale_price', '1000');
        chooseVat();
        submitForm(/Guardar Producto/);

        expect(env.post.mock.calls[0][2]).toMatchObject({
            suppliers: [{ supplier_id: 11, purchase_price: '', supplier_code: '', is_default: false }],
        });
    });

    it('asks for the lot only with the module on and some opening stock', () => {
        renderCreate();
        typeInto('stock', '5');
        expect(document.getElementById('batch_number')).toBeNull();
    });

    it('confirms a lot the server found odd, and only then sends the confirmation', () => {
        env.features = ['batches'];
        renderCreate();
        expect(document.getElementById('batch_number')).toBeNull();
        typeInto('stock', '5');
        typeInto('batch_number', 'V1');
        typeInto('expires_at', '2026-12-01');
        typeInto('sale_price', '1000');
        chooseVat();
        submitForm(/Guardar Producto/);
        expect(env.post.mock.calls[0][2]).toMatchObject({ batch_number: 'V1', expires_at: '2026-12-01' });
        expect(env.post.mock.calls[0][2]).not.toHaveProperty('confirm_lot');

        act(() => env.post.mock.calls[0][1].onError({ lot_warning: 'El lote V1 ya venció el 01/12/2026.' }));
        expect(text(screen.getByRole('dialog'))).toContain('El lote V1 ya venció el 01/12/2026.');
        fireEvent.click(screen.getByRole('button', { name: 'Ingresar de todas formas' }));

        expect(env.post.mock.calls[1][2]).toMatchObject({ batch_number: 'V1', confirm_lot: true });
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        submitForm(/Guardar Producto/);
        expect(env.post.mock.calls[2][2]).not.toHaveProperty('confirm_lot');
    });

    it('does not send the lot of a product that ends up with no opening stock', () => {
        env.features = ['batches'];
        renderCreate();
        typeInto('stock', '5');
        typeInto('batch_number', 'V1');
        typeInto('stock', '0');
        typeInto('sale_price', '1000');
        chooseVat();
        submitForm(/Guardar Producto/);

        expect(document.getElementById('batch_number')).toBeNull();
        expect(env.post.mock.calls[0][2]).not.toHaveProperty('batch_number');
        expect(env.post.mock.calls[0][2]).not.toHaveProperty('expires_at');
    });

    it('puts the transformation back after each save, and reads the lot from the data it sends', () => {
        env.features = ['batches'];
        renderCreate();
        typeInto('stock', '5');
        typeInto('batch_number', 'V1');
        typeInto('sale_price', '1000');
        chooseVat();
        submitForm(/Guardar Producto/);
        act(() => env.post.mock.calls[0][1].onError({ lot_warning: 'El lote V1 ya venció el 01/12/2026.' }));
        act(() => env.post.mock.calls[0][1].onFinish());
        expect(env.transform({ a: 1 })).toEqual({ a: 1 });

        typeInto('stock', '0');
        fireEvent.click(screen.getByRole('button', { name: 'Ingresar de todas formas' }));

        expect(env.post.mock.calls[1][2]).not.toHaveProperty('batch_number');
        expect(env.post.mock.calls[1][2]).not.toHaveProperty('confirm_lot');
    });

    it('asks for the lot only from one whole unit of opening stock, like the server', () => {
        env.features = ['batches'];
        renderCreate();

        typeInto('stock', '0.5');
        expect(document.getElementById('batch_number')).toBeNull();

        typeInto('stock', '1');
        expect(document.getElementById('batch_number')).not.toBeNull();
    });

    it('refuses to save until the sale price has been entered, and says so', () => {
        renderCreate();
        typeInto('name', 'Bolso');

        submitForm(/Guardar Producto/);

        expect(screen.getByText('El precio de venta es obligatorio.')).toBeInTheDocument();
        expect(env.post).not.toHaveBeenCalled();
    });

    it('refuses a sale price that was typed and then erased, instead of sending 0', () => {
        renderCreate();
        typeInto('name', 'Bolso');
        typeInto('sale_price', '1000');
        typeInto('sale_price', '');

        submitForm(/Guardar Producto/);

        expect(screen.getByText('El precio de venta debe ser mayor que 0.')).toBeInTheDocument();
        expect(env.post).not.toHaveBeenCalled();
    });

    it('clears the price error when the item becomes a variable-price service', () => {
        renderCreate();
        typeInto('name', 'Domicilio');
        typeInto('sale_price', '1000');
        typeInto('sale_price', '');
        submitForm(/Guardar Producto/);
        expect(screen.getByText('El precio de venta debe ser mayor que 0.')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Servicio/ }));
        expect(screen.queryByText('El precio de venta debe ser mayor que 0.')).not.toBeInTheDocument();

        submitForm(/Guardar/);
        expect(screen.getByText('El precio de venta debe ser mayor que 0.')).toBeInTheDocument();

        fireEvent.click(document.getElementById('variable_price') as HTMLElement);
        expect(screen.queryByText('El precio de venta debe ser mayor que 0.')).not.toBeInTheDocument();
    });

    it('accepts a sale price filled in by the presentation helper, without typing in the price field', () => {
        env.features = ['presentations'];
        renderCreate();
        typeInto('name', 'Acetaminofén');
        chooseVat();
        fireEvent.click(screen.getByRole('button', { name: 'Agregar presentación' }));
        fireEvent.change(screen.getByPlaceholderText('Ej: Caja x30'), { target: { value: 'Caja x30' } });
        fireEvent.change(screen.getByLabelText('Unidades'), { target: { value: '30' } });
        fireEvent.change(screen.getByLabelText('Precio de la presentación'), { target: { value: '30000' } });
        fireEvent.click(screen.getByRole('button', { name: /Usar .* por unidad/ }));

        submitForm(/Guardar Producto/);

        expect(screen.queryByText('El precio de venta es obligatorio.')).not.toBeInTheDocument();
        expect(env.post).toHaveBeenCalled();
    });

    it('refuses a price above 99.999.999 on create', () => {
        renderCreate();
        typeInto('name', 'Bolso');
        typeInto('sale_price', '100000000');
        submitForm(/Guardar Producto/);

        expect(screen.getByText('El precio de venta no puede superar $99.999.999,99.')).toBeInTheDocument();
        expect(env.post).not.toHaveBeenCalled();
    });

    it('posts the product as multipart form data with every field the server expects', () => {
        renderCreate();
        typeInto('name', 'Bolso de cuero');
        typeInto('code', 'SKU-9');
        fireEvent.change(combos()[0], { target: { value: '1' } });
        fireEvent.change(combos()[1], { target: { value: '2' } });
        typeInto('purchase_price', '80000');
        typeInto('sale_price', '150000');
        typeInto('stock', '12');
        typeInto('min_stock', '3');
        typeInto('description', 'Cierre metálico');

        chooseVat();
        submitForm(/Guardar Producto/);

        expect(env.post).toHaveBeenCalledWith('/products', expect.objectContaining({ forceFormData: true }), {
            name: 'Bolso de cuero',
            code: 'SKU-9',
            description: 'Cierre metálico',
            type: 'producto',
            variable_price: false,
            purchase_price: 80000,
            sale_price: 150000,
            discount_percent: '',
            discount_ends_on: '',
            commission_percent: '',
            vat_treatment: '',
            tax: 19,
            stock: 12,
            min_stock: 3,
            category_id: '1',
            branch_id: '2',
            status: true,
            image: null,
            tag_ids: [],
            material: '',
            dimensions: '',
            weight_grams: '',
            origin: '',
            manufacturing: '',
            care_instructions: '',
            color: '',
            style: '',
            seo_title: '',
            seo_description: '',
        });
    });

    it('sends the promotion the user types: a percentage and its last day', () => {
        renderCreate();
        typeInto('name', 'Bolso de cuero');
        typeInto('code', 'SKU-9');
        fireEvent.change(combos()[0], { target: { value: '1' } });
        fireEvent.change(combos()[1], { target: { value: '2' } });
        typeInto('sale_price', '150000');
        typeInto('stock', '12');
        typeInto('min_stock', '3');
        typeInto('discount_percent', '10');
        typeInto('discount_ends_on', '2027-01-31');

        expect(screen.getByText(/Precio con descuento: .*135\.000/)).toBeInTheDocument();
        chooseVat();
        submitForm(/Guardar Producto/);

        expect(env.post).toHaveBeenCalledWith(
            '/products',
            expect.objectContaining({ forceFormData: true }),
            expect.objectContaining({ discount_percent: 10, discount_ends_on: '2027-01-31' }),
        );
    });

    it('does not offer a promotion on a service priced at each sale', () => {
        renderCreate();
        fireEvent.click(screen.getByRole('button', { name: /Servicio/ }));
        fireEvent.click(screen.getByLabelText(/No — usar el precio base siempre/));

        expect(document.getElementById('discount_percent')).toBeNull();
    });

    it('sends the storefront information the user fills in', () => {
        renderCreate();
        typeInto('name', 'Pulsera luna');
        typeInto('code', 'PUL-1');
        fireEvent.change(combos()[0], { target: { value: '1' } });
        fireEvent.change(combos()[1], { target: { value: '2' } });
        typeInto('sale_price', '45000');
        typeInto('stock', '5');
        typeInto('min_stock', '1');
        typeInto('material', 'Acero dorado');
        typeInto('dimensions', 'Largo 18 cm, dije 2 cm');
        typeInto('weight_grams', '12');
        typeInto('origin', 'Hecho a mano en Zarzal, Colombia');
        fireEvent.change(combos()[2], { target: { value: 'handmade' } });
        typeInto('seo_title', 'Pulsera luna dorada');
        typeInto('seo_description', 'Pulsera artesanal con dije de luna');

        chooseVat();
        submitForm(/Guardar Producto/);

        expect(env.post).toHaveBeenCalledWith(
            '/products',
            expect.anything(),
            expect.objectContaining({
                material: 'Acero dorado',
                dimensions: 'Largo 18 cm, dije 2 cm',
                weight_grams: 12,
                origin: 'Hecho a mano en Zarzal, Colombia',
                manufacturing: 'handmade',
                seo_title: 'Pulsera luna dorada',
                seo_description: 'Pulsera artesanal con dije de luna',
            }),
        );
    });

    it('lets the user deactivate the product before saving', () => {
        renderCreate();
        typeInto('sale_price', '1000');

        fireEvent.click(screen.getByRole('switch', { name: 'Activo' }));
        chooseVat();
        submitForm(/Guardar Producto/);

        expect(env.post.mock.calls[0][2]).toMatchObject({ status: false });
    });

    it('keeps the picked image and shows its preview', async () => {
        renderCreate();
        const file = new File(['x'], 'bolso.png', { type: 'image/png' });

        await act(async () => {
            fireEvent.change(field('image'), { target: { files: [file] } });
        });

        await waitFor(() => expect(screen.getByAltText('Vista previa de imagen del producto')).toBeInTheDocument());
        typeInto('sale_price', '1000');
        chooseVat();
        submitForm(/Guardar Producto/);
        expect(env.post.mock.calls[0][2]).toMatchObject({ image: file });
    });
});

describe('Edit product: sale price', () => {
    const renderEdit = (overrides: Record<string, unknown> = {}) =>
        render(
            <Tooltip.Provider>
                <EditProduct
                    product={
                        {
                            id: 9,
                            name: 'Bolso',
                            code: 'SKU-9',
                            description: '',
                            purchase_price: '1',
                            sale_price: '2',
                            tax: 0,
                            stock: 1,
                            min_stock: 1,
                            status: true,
                            type: 'producto',
                            variable_price: false,
                            category_id: 1,
                            branch_id: 1,
                            suppliers: [],
                            ...overrides,
                        } as never
                    }
                    categories={categories as never}
                    branches={branches as never}
                    suppliers={[] as never}
                    tags={[] as never}
                    userBranchId={null}
                />
            </Tooltip.Provider>,
        );

    it('refuses to save a fixed price that was erased, instead of sending 0', () => {
        renderEdit();
        typeInto('sale_price', '');
        submitForm('Guardar Cambios');

        expect(screen.getByText('El precio de venta debe ser mayor que 0.')).toBeInTheDocument();
        expect(env.post).not.toHaveBeenCalled();
    });

    it('lets a product that was saved at 0 be renamed without inventing a price', () => {
        renderEdit({ sale_price: '0.00' });
        typeInto('name', 'Bolso nuevo');
        submitForm('Guardar Cambios');

        expect(env.post).toHaveBeenCalled();
    });

    it('keeps the negative notice while "-5" is typed key by key in the sale price, and the field stays marked invalid', async () => {
        const user = userEvent.setup();
        renderEdit();
        const price = field('sale_price');

        await user.clear(price);
        await user.type(price, '-5');

        expect(screen.getByText('No se permiten valores negativos.')).toHaveAttribute('role', 'status');
        expect(price).toHaveAttribute('aria-invalid', 'true');
    });

    it('refuses a price above 99.999.999 on edit', () => {
        renderEdit();
        typeInto('sale_price', '100000000');
        submitForm('Guardar Cambios');

        expect(screen.getByText('El precio de venta no puede superar $99.999.999,99.')).toBeInTheDocument();
        expect(env.post).not.toHaveBeenCalled();
    });

    it('saves a variable-price service with a base price of 0', () => {
        renderEdit({ type: 'servicio', variable_price: true });
        typeInto('sale_price', '');
        submitForm('Guardar Cambios');

        expect(env.post).toHaveBeenCalled();
    });
});

describe('Product forms without a web store', () => {
    afterEach(() => {
        env.hasWebStore = true;
    });

    it('hides the tags and storefront information when the business has no web store', () => {
        env.hasWebStore = false;
        renderCreate();

        expect(screen.queryByText('Etiquetas')).not.toBeInTheDocument();
        expect(screen.queryByText('Ley 1480', { exact: false })).not.toBeInTheDocument();
        expect(screen.queryByLabelText('Material')).not.toBeInTheDocument();
    });
});

describe('Product forms: IVA of a product at 0 % on an electronic invoice', () => {
    it('has no such field without the module', () => {
        renderCreate();
        fireEvent.click(screen.getByRole('button', { name: 'Sin IVA (0%)' }));

        expect(document.getElementById('vat_treatment')).toBeNull();
    });

    it('offers it with the module only while the product has no IVA, empty by default, and sends the choice', () => {
        env.features = ['einvoicing'];
        renderCreate();
        expect(document.getElementById('vat_treatment')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Sin IVA (0%)' }));
        expect((document.getElementById('vat_treatment') as HTMLSelectElement).value).toBe('');

        typeInto('name', 'Acetaminofén');
        typeInto('code', 'ACE-1');
        fireEvent.change(combos()[0], { target: { value: '1' } });
        fireEvent.change(combos()[1], { target: { value: '2' } });
        typeInto('sale_price', '1000');
        typeInto('stock', '1');
        typeInto('min_stock', '1');
        fireEvent.change(document.getElementById('vat_treatment') as HTMLSelectElement, { target: { value: 'excluded' } });
        submitForm(/Guardar Producto/);

        expect(env.post).toHaveBeenCalledWith('/products', expect.anything(), expect.objectContaining({ vat_treatment: 'excluded' }));
    });

    it('takes the field away again when the product starts paying IVA', () => {
        env.features = ['einvoicing'];
        renderCreate();
        fireEvent.click(screen.getByRole('button', { name: 'Sin IVA (0%)' }));
        expect(document.getElementById('vat_treatment')).not.toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'IVA 19%' }));

        expect(document.getElementById('vat_treatment')).toBeNull();
    });
});

describe('Product forms: commission', () => {
    it('has no commission field without the module', () => {
        renderCreate();

        expect(document.getElementById('commission_percent')).toBeNull();
    });

    it('offers it with the module, empty for a new product, and sends what was typed', () => {
        env.features = ['commissions'];
        renderCreate();
        expect(field('commission_percent').value).toBe('');

        typeInto('name', 'Bolso');
        typeInto('code', 'SKU-1');
        fireEvent.change(combos()[0], { target: { value: '1' } });
        fireEvent.change(combos()[1], { target: { value: '2' } });
        typeInto('sale_price', '1000');
        typeInto('stock', '1');
        typeInto('min_stock', '1');
        typeInto('commission_percent', '10');
        chooseVat();
        submitForm(/Guardar Producto/);

        expect(env.post).toHaveBeenCalledWith('/products', expect.anything(), expect.objectContaining({ commission_percent: 10 }));
    });

    it('warns that a product with tax earns no commission, and says how to fix it', () => {
        env.features = ['commissions'];
        renderCreate();
        chooseVat();

        expect(screen.getByText(/lleva IVA, así que no genera comisión/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Sin IVA (0%)' }));

        expect(screen.queryByText(/lleva IVA, así que no genera comisión/)).not.toBeInTheDocument();
        expect(screen.getByText(/Se calcula sobre el precio de lista/)).toBeInTheDocument();
    });

    it('shows the commission of a product being edited and sends it changed or empty', () => {
        env.features = ['commissions'];
        render(
            <Tooltip.Provider>
                <EditProduct
                    product={
                        {
                            id: 9,
                            name: 'Bolso',
                            code: 'SKU-9',
                            description: '',
                            purchase_price: '1',
                            sale_price: '2',
                            tax: 0,
                            stock: 1,
                            min_stock: 1,
                            status: true,
                            type: 'producto',
                            variable_price: false,
                            commission_percent: '7.50',
                            category_id: 1,
                            branch_id: 1,
                            suppliers: [],
                        } as never
                    }
                    categories={categories as never}
                    branches={branches as never}
                    suppliers={[] as never}
                    tags={[] as never}
                    userBranchId={null}
                />
            </Tooltip.Provider>,
        );

        expect(field('commission_percent').value).toBe('7.5');
        typeInto('commission_percent', '');
        submitForm('Guardar Cambios');

        expect(env.post).toHaveBeenLastCalledWith('/products/9', expect.anything(), expect.objectContaining({ commission_percent: '' }));
    });
});

describe('Product forms: reading the code with the camera', () => {
    const LABEL = 'Leer el código de barras con la cámara';
    const scan = (code: string) => {
        let answer: unknown;
        act(() => {
            answer = env.scans[LABEL](code);
        });
        return answer;
    };

    it('puts the code read into the new product, as if typed', () => {
        renderCreate();
        expect(screen.getByRole('button', { name: LABEL })).toBeInTheDocument();

        const answer = scan('7701234567890');

        expect(field('code').value).toBe('7701234567890');
        expect(answer).toEqual({ kind: 'ok', text: '7701234567890' });
    });

    it('replaces a code typed before, and the form sends the code read', () => {
        renderCreate();
        typeInto('code', 'A MANO');

        scan('7709990001112');
        typeInto('name', 'Bolso');
        typeInto('sale_price', '1000');
        chooseVat();
        submitForm(/Guardar Producto/);

        expect(env.post).toHaveBeenCalledWith('/products', expect.anything(), expect.objectContaining({ code: '7709990001112' }));
    });

    it('puts the code read into the product that is being edited', () => {
        render(
            <Tooltip.Provider>
                <EditProduct
                    product={
                        {
                            id: 9,
                            name: 'Bolso',
                            code: 'VIEJO',
                            description: '',
                            purchase_price: '1',
                            sale_price: '2',
                            tax: 19,
                            stock: 1,
                            min_stock: 1,
                            status: true,
                            type: 'producto',
                            variable_price: false,
                            category_id: 1,
                            branch_id: 1,
                            suppliers: [],
                        } as never
                    }
                    categories={categories as never}
                    branches={branches as never}
                    suppliers={[] as never}
                    tags={[] as never}
                    userBranchId={null}
                />
            </Tooltip.Provider>,
        );

        scan('7701112223334');

        expect(field('code').value).toBe('7701112223334');
    });
});

describe('New product: code generator', () => {
    it('asks for the name first', async () => {
        renderCreate();

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Generar código' }));
        });

        const dialog = screen.getByRole('dialog');
        expect(text(dialog)).toContain('Ingrese el nombre del producto primero');
        expect(axios.post).not.toHaveBeenCalled();
    });

    it('fills the code with the one the server generates', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({ data: { code: '12345678' } });
        renderCreate();
        typeInto('name', 'Bolso');

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Generar código' }));
        });

        expect(axios.post).toHaveBeenCalledWith('/products/generate-code', { name: 'Bolso' });
        expect(field('code').value).toBe('12345678');
    });

    it('shows the server message when the code cannot be generated', async () => {
        vi.mocked(axios.post).mockRejectedValueOnce({ isAxiosError: true, response: { data: { error: 'Nombre demasiado corto' } } });
        renderCreate();
        typeInto('name', 'B');

        await act(async () => {
            fireEvent.click(screen.getByRole('button', { name: 'Generar código' }));
        });

        expect(text(screen.getByRole('dialog'))).toContain('Nombre demasiado corto');
    });
});

describe('Edit product', () => {
    const product = {
        id: 9,
        name: 'Bolso de cuero',
        code: 'SKU-9',
        description: 'Cierre metálico',
        purchase_price: '80000.00',
        sale_price: '150000.00',
        tax: 19,
        stock: 12,
        min_stock: 5,
        status: true,
        type: 'producto',
        variable_price: false,
        image_url: '/img/9.jpg',
        category_id: 1,
        branch_id: 1,
        suppliers: [{ id: 11, name: 'Cueros SAS', pivot: { purchase_price: '75000', supplier_code: 'CU-1', is_default: true } }],
    };

    function renderEdit(overrides: Record<string, unknown> = {}, suppliers: unknown[] = suppliersList, tags: unknown[] = []) {
        return render(
            <Tooltip.Provider>
                <EditProduct
                    product={{ ...product, ...overrides } as never}
                    categories={categories as never}
                    branches={branches as never}
                    suppliers={suppliers as never}
                    tags={tags as never}
                    userBranchId={null}
                />
            </Tooltip.Provider>,
        );
    }

    it('is prefilled with the product and shows the stock as read-only', () => {
        renderEdit();

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Editar Producto');
        expect(field('name').value).toBe('Bolso de cuero');
        expect(field('code').value).toBe('SKU-9');
        expect(field('purchase_price').value).toBe('80.000');
        expect(field('sale_price').value).toBe('150.000');
        expect(field('min_stock').value).toBe('5');
        expect(document.getElementById('stock')).toBeNull();
        expect(text(document.body)).toContain('El stock se actualiza mediante movimientos de stock');
        expect(screen.getByAltText('Vista previa de imagen del producto')).toHaveAttribute('src', '/img/9.jpg');
    });

    it('warns when the nightly check found the photo gone, until a new one is picked', () => {
        renderEdit({ image_ok: false });

        expect(screen.getByRole('alert')).toHaveTextContent('Esta foto ya no existe. Súbela de nuevo.');
    });

    it('does not warn about a photo that was found or not checked yet', () => {
        renderEdit({ image_ok: null });

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('shows the promotion of the product and sends it back changed, or empty when it is removed', () => {
        renderEdit({ discount_percent: '15.00', discount_ends_on: '2027-02-10' });

        expect(field('discount_percent').value).toBe('15');
        expect(field('discount_ends_on').value).toBe('2027-02-10');

        typeInto('discount_percent', '20');
        submitForm('Guardar Cambios');
        expect(env.post).toHaveBeenLastCalledWith(
            '/products/9',
            expect.objectContaining({ forceFormData: true }),
            expect.objectContaining({ discount_percent: 20, discount_ends_on: '2027-02-10' }),
        );
    });

    it('starts without a promotion when the product has none', () => {
        renderEdit();

        expect(field('discount_percent').value).toBe('');
        expect(field('discount_ends_on').disabled).toBe(true);
    });

    it('saves with a POST to the product that the server reads as PUT, as multipart', () => {
        renderEdit();
        typeInto('name', 'Bolso nuevo');
        typeInto('sale_price', '160000');

        submitForm('Guardar Cambios');

        expect(env.post).toHaveBeenCalledWith(
            '/products/9',
            expect.objectContaining({ forceFormData: true }),
            expect.objectContaining({
                _method: 'PUT',
                name: 'Bolso nuevo',
                sale_price: 160000,
                purchase_price: 80000,
                min_stock: 5,
                tax: 19,
                type: 'producto',
                sync_tags: true,
            }),
        );
    });

    it('sends the ticked tags with the product, and an explicit sync flag even when none is left', () => {
        renderEdit({ tags: [{ id: 2, name: 'Artesanal' }] }, suppliersList, [
            { id: 1, name: 'Oro' },
            { id: 2, name: 'Artesanal' },
        ]);

        fireEvent.click(screen.getByRole('button', { name: 'Oro' }));
        submitForm('Guardar Cambios');
        expect(env.post).toHaveBeenLastCalledWith('/products/9', expect.anything(), expect.objectContaining({ tag_ids: [2, 1], sync_tags: true }));

        fireEvent.click(screen.getByRole('button', { name: 'Oro' }));
        fireEvent.click(screen.getByRole('button', { name: 'Artesanal' }));
        submitForm('Guardar Cambios');
        expect(env.post).toHaveBeenLastCalledWith('/products/9', expect.anything(), expect.objectContaining({ tag_ids: [], sync_tags: true }));
    });

    it('stops offering more tags after the 10-per-product limit', () => {
        const many = Array.from({ length: 11 }, (_, index) => ({ id: index + 1, name: `Etiqueta ${index + 1}` }));
        renderEdit({ tags: many.slice(0, 10) }, suppliersList, many);

        expect(screen.getByText(/10 de 10 etiquetas/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Etiqueta 11' })).toBeDisabled();
    });

    it('does not offer a variable price on a product, even one that had it on', () => {
        renderEdit({ type: 'producto', variable_price: true });

        expect(document.getElementById('variable_price')).toBeNull();
    });

    it('presents a service without stock, with the variable price option and without suppliers', () => {
        renderEdit({ type: 'servicio', variable_price: true });

        expect(screen.getByRole('heading', { level: 1 })).toHaveTextContent('Editar Servicio');
        expect(document.getElementById('min_stock')).toBeNull();
        expect(screen.getByLabelText(/Activado — el vendedor ingresa el precio en cada venta/)).toBeInTheDocument();
        expect(screen.queryByText('Proveedores')).not.toBeInTheDocument();
    });

    it('does not delete a product that still has stock and explains what to do', () => {
        renderEdit();

        fireEvent.click(screen.getAllByRole('button', { name: 'Eliminar' })[0]);
        const dialog = screen.getByRole('dialog');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Eliminar' }));

        expect(router.delete).not.toHaveBeenCalled();
        expect(text(screen.getByRole('dialog'))).toContain('Este producto tiene 12 unidades en inventario. Debes dar de baja el stock');
        expect(within(screen.getByRole('dialog')).queryByRole('button', { name: 'Eliminar' })).not.toBeInTheDocument();
        expect(within(screen.getByRole('dialog')).getByRole('button', { name: 'Cerrar' })).toBeInTheDocument();
    });

    it('sends a product without stock to the trash after confirming', () => {
        renderEdit({ stock: 0 });

        fireEvent.click(screen.getAllByRole('button', { name: 'Eliminar' })[0]);
        const dialog = screen.getByRole('dialog');
        expect(text(dialog)).toContain('será enviado a la papelera');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Eliminar' }));

        expect(router.delete).toHaveBeenCalledWith('/products/9', expect.objectContaining({ preserveState: true }));
    });

    it('closes the deletion dialog with Cancelar without deleting', () => {
        renderEdit({ stock: 0 });
        fireEvent.click(screen.getAllByRole('button', { name: 'Eliminar' })[0]);

        fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Cancelar' }));

        expect(router.delete).not.toHaveBeenCalled();
    });

    it('opens the deletion dialog with the message the server sent when it blocked the delete', async () => {
        env.flash = { error: 'No se puede eliminar: tiene ventas.' };
        renderEdit({ stock: 0 });
        fireEvent.click(screen.getAllByRole('button', { name: 'Eliminar' })[0]);

        expect(text(screen.getByRole('dialog'))).toContain('No se puede eliminar: tiene ventas.');
    });
});

describe('Edit product: suppliers', () => {
    const product = {
        id: 9,
        name: 'Bolso',
        code: 'SKU-9',
        description: '',
        purchase_price: 1000,
        sale_price: 2000,
        tax: 19,
        stock: 0,
        min_stock: 1,
        status: true,
        type: 'producto',
        variable_price: false,
        image_url: '',
        category_id: 1,
        branch_id: 1,
        suppliers: [{ id: 11, name: 'Cueros SAS', pivot: { purchase_price: '75000', supplier_code: 'CU-1', is_default: true } }],
    };

    const renderEdit = (suppliers: unknown[] = suppliersList) =>
        render(
            <Tooltip.Provider>
                <EditProduct
                    product={product as never}
                    categories={categories as never}
                    branches={branches as never}
                    suppliers={suppliers as never}
                />
            </Tooltip.Provider>,
        );

    it('hides the section when the business has no suppliers', () => {
        renderEdit([]);

        expect(screen.queryByText('Proveedores')).not.toBeInTheDocument();
    });

    it('lists the linked suppliers with price, code and default switch', () => {
        renderEdit();

        expect(screen.getByText('Cueros SAS')).toBeInTheDocument();
        expect(screen.getByDisplayValue('75.000')).toBeInTheDocument();
        expect(screen.getByDisplayValue('CU-1')).toBeInTheDocument();
        expect(screen.getByRole('switch', { name: 'Predeterminado' })).toBeChecked();
    });

    it('offers only suppliers that are not linked yet, and Agregar waits for a choice', () => {
        renderEdit();

        expect(screen.getByRole('button', { name: 'Agregar' })).toBeDisabled();
        const picker = supplierPicker();
        expect(within(picker).queryByRole('option', { name: /Cueros SAS/ })).not.toBeInTheDocument();
        expect(within(picker).getByRole('option', { name: 'Hilos del Sur' })).toBeInTheDocument();
    });

    it('adds a supplier, makes it the default and saves the whole list with the product', () => {
        renderEdit();
        fireEvent.change(supplierPicker(), { target: { value: '12' } });
        fireEvent.click(screen.getByRole('button', { name: 'Agregar' }));
        expect(screen.getByText('Hilos del Sur')).toBeInTheDocument();

        fireEvent.click(screen.getAllByRole('switch', { name: 'Predeterminado' })[1]);
        expect(screen.queryByRole('button', { name: 'Guardar proveedores' })).not.toBeInTheDocument();
        submitForm('Guardar Cambios');

        expect(env.post).toHaveBeenCalledWith(
            '/products/9',
            expect.anything(),
            expect.objectContaining({
                sync_suppliers: true,
                suppliers: [
                    { supplier_id: 11, purchase_price: '75000', supplier_code: 'CU-1', is_default: false },
                    { supplier_id: 12, purchase_price: '', supplier_code: '', is_default: true },
                ],
            }),
        );
    });

    it('removes a supplier link', () => {
        renderEdit();

        fireEvent.click(screen.getByRole('button', { name: 'Quitar proveedor Cueros SAS' }));
        submitForm('Guardar Cambios');

        expect(env.post.mock.calls[0][2]).toMatchObject({ suppliers: [], sync_suppliers: true });
    });

    it('leaves the links alone when nobody touched them', () => {
        renderEdit();
        submitForm('Guardar Cambios');

        expect(env.post.mock.calls[0][2]).toMatchObject({ sync_suppliers: false });
    });

    it('hides the section from who may not link suppliers', () => {
        env.permissions = ['products.update'];
        renderEdit();

        expect(screen.queryByText('Proveedores')).not.toBeInTheDocument();
    });

    it('does not mark the purchase price as required, as when creating', () => {
        renderEdit();

        expect(document.querySelector('label[for="purchase_price"]')).toHaveTextContent(/^Precio de compra$/);
    });

    it('keeps a product without tax at 0 % instead of turning it into 19 %', () => {
        render(
            <Tooltip.Provider>
                <EditProduct product={{ ...product, tax: 0 } as never} categories={categories as never} branches={branches as never} />
            </Tooltip.Provider>,
        );

        expect(field('tax').value).toBe('0');
    });
});
