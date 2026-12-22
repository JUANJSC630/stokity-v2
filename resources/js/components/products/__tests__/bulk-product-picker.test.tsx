import { scan } from '@/tests/scan-button-mock';
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { BulkProductPicker, type PickerProduct } from '../bulk-product-picker';

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));

const product = (id: number, name: string, overrides: Partial<PickerProduct> = {}): PickerProduct => ({
    id,
    name,
    code: `C-${id}`,
    category: { id: 1, name: 'Medicamentos' },
    type: 'producto',
    variable_price: false,
    tax: 0,
    status: true,
    discount_percent: null,
    commission_percent: null,
    ...overrides,
});

const categories = [
    { id: 1, name: 'Medicamentos' },
    { id: 2, name: 'Cuidado' },
];

let answer: { products: PickerProduct[]; truncated: boolean } | ((url: string) => unknown);
const fetchMock = vi.fn();

function Harness({
    kind = 'discount',
    initial = [] as number[],
    onChange,
}: {
    kind?: 'discount' | 'commission';
    initial?: number[];
    onChange?: (set: Set<number>) => void;
}) {
    const [picked, setPicked] = useState(new Set(initial));
    return (
        <BulkProductPicker
            kind={kind}
            categories={categories}
            picked={picked}
            onChange={(next) => {
                setPicked(next);
                onChange?.(next);
            }}
        />
    );
}

async function load(ms = 300) {
    await act(async () => {
        await vi.advanceTimersByTimeAsync(ms);
    });
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.clearAllMocks();
    answer = {
        products: [
            product(1, 'Aspirina'),
            product(2, 'Ibuprofeno', { discount_percent: 10, commission_percent: 5 }),
            product(3, 'Champú', { tax: 19 }),
        ],
        truncated: false,
    };
    fetchMock.mockImplementation(async (url: string) => ({ ok: true, json: async () => (typeof answer === 'function' ? answer(url) : answer) }));
    vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => vi.useRealTimers());

describe('BulkProductPicker', () => {
    it('lists the products with their code, category and what they have now', async () => {
        render(<Harness />);
        expect(screen.getByRole('status')).toHaveTextContent('Cargando productos…');
        await load();

        const row = screen.getByRole('checkbox', { name: /Ibuprofeno/ }).closest('label') as HTMLElement;
        expect(within(row).getByText('C-2')).toBeInTheDocument();
        expect(row).toHaveTextContent('Medicamentos');
        expect(within(row).getByText('10 %')).toBeInTheDocument();
        expect(within(screen.getByRole('checkbox', { name: /Aspirina/ }).closest('label') as HTMLElement).getByText('—')).toBeInTheDocument();
    });

    it('shows the commission each product has when it is the commission being set, and says which ones carry tax', async () => {
        render(<Harness kind="commission" />);
        await load();

        expect(within(screen.getByRole('checkbox', { name: /Ibuprofeno/ }).closest('label') as HTMLElement).getByText('5 %')).toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: /Champú/ }).closest('label')).toHaveTextContent('Lleva IVA: no genera comisión');
        expect(screen.getByRole('checkbox', { name: /Champú/ })).toBeEnabled();
    });

    it('searches by name or code a moment after typing, with what was typed', async () => {
        render(<Harness />);
        await load();
        fetchMock.mockClear();

        fireEvent.change(screen.getByLabelText('Buscar productos para elegir'), { target: { value: ' ibu ' } });
        await load(100);
        expect(fetchMock).not.toHaveBeenCalled();
        await load(200);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0][0])).toBe('/products/picker?search=ibu');
    });

    it('narrows to a category and asks for it', async () => {
        render(<Harness />);
        await load();
        fetchMock.mockClear();

        fireEvent.change(screen.getByLabelText('Categoría'), { target: { value: '2' } });
        await load();

        expect(String(fetchMock.mock.calls[0][0])).toBe('/products/picker?category=2');
    });

    it('combines the search and the category', async () => {
        render(<Harness />);
        await load();
        fetchMock.mockClear();

        fireEvent.change(screen.getByLabelText('Buscar productos para elegir'), { target: { value: 'asp' } });
        fireEvent.change(screen.getByLabelText('Categoría'), { target: { value: '1' } });
        await load();

        expect(String(fetchMock.mock.calls.at(-1)?.[0])).toBe('/products/picker?search=asp&category=1');
    });

    it('fills the search with a code read by the camera', async () => {
        render(<Harness />);
        await load();

        scan('Buscar un producto para elegir con la cámara', '7701234567890');
        await load();

        expect(screen.getByLabelText('Buscar productos para elegir')).toHaveValue('7701234567890');
        expect(String(fetchMock.mock.calls.at(-1)?.[0])).toBe('/products/picker?search=7701234567890');
    });

    it('ticks and unticks one product and counts what is chosen', async () => {
        const onChange = vi.fn();
        render(<Harness onChange={onChange} />);
        await load();

        fireEvent.click(screen.getByRole('checkbox', { name: /Aspirina/ }));
        expect(screen.getByText('1 elegido')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('checkbox', { name: /Ibuprofeno/ }));
        expect(screen.getByText('2 elegidos')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('checkbox', { name: /Aspirina/ }));

        expect([...onChange.mock.calls.at(-1)![0]]).toEqual([2]);
        expect(screen.getByText('1 elegido')).toBeInTheDocument();
    });

    it('ticks every product in view at once, and unticks them at once', async () => {
        render(<Harness />);
        await load();

        fireEvent.click(screen.getByRole('checkbox', { name: 'Marcar los 3 que se ven' }));
        expect(screen.getByText('3 elegidos')).toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: /Champú/ })).toBeChecked();

        fireEvent.click(screen.getByRole('checkbox', { name: 'Quitar los que se ven' }));
        expect(screen.getByText('0 elegidos')).toBeInTheDocument();
    });

    it('keeps what was ticked while the search changes, so several searches add up to one choice', async () => {
        render(<Harness />);
        await load();
        fireEvent.click(screen.getByRole('checkbox', { name: /Aspirina/ }));

        answer = { products: [product(9, 'Paracetamol')], truncated: false };
        fireEvent.change(screen.getByLabelText('Buscar productos para elegir'), { target: { value: 'para' } });
        await load();
        fireEvent.click(screen.getByRole('checkbox', { name: /Paracetamol/ }));
        fireEvent.click(screen.getByRole('checkbox', { name: 'Quitar los que se ven' }));

        expect(screen.getByText('1 elegido')).toBeInTheDocument();
        answer = { products: [product(1, 'Aspirina')], truncated: false };
        fireEvent.change(screen.getByLabelText('Buscar productos para elegir'), { target: { value: '' } });
        await load();
        expect(screen.getByRole('checkbox', { name: /Aspirina/ })).toBeChecked();
    });

    it('clears everything that was chosen', async () => {
        render(<Harness initial={[1, 2]} />);
        await load();

        fireEvent.click(screen.getByRole('button', { name: 'Limpiar' }));

        expect(screen.getByText('0 elegidos')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Limpiar' })).not.toBeInTheDocument();
    });

    it('does not let a service priced at each sale be picked for a discount, but does for a commission', async () => {
        answer = { products: [product(5, 'Domicilio', { type: 'servicio', variable_price: true })], truncated: false };
        const { unmount } = render(<Harness kind="discount" />);
        await load();

        expect(screen.getByRole('checkbox', { name: /Domicilio/ })).toBeDisabled();
        expect(screen.getByRole('checkbox', { name: /Domicilio/ }).closest('label')).toHaveTextContent('Precio variable: no lleva descuento');
        expect(screen.getByRole('checkbox', { name: 'Marcar los 0 que se ven' })).toBeDisabled();
        unmount();

        render(<Harness kind="commission" />);
        await load();
        expect(screen.getByRole('checkbox', { name: /Domicilio/ })).toBeEnabled();
    });

    it('marks the inactive ones', async () => {
        answer = { products: [product(6, 'Descontinuado', { status: false })], truncated: false };
        render(<Harness />);
        await load();

        expect(screen.getByRole('checkbox', { name: /Descontinuado/ }).closest('label')).toHaveTextContent('Inactivo');
    });

    it('says there is nothing when the search finds nothing', async () => {
        answer = { products: [], truncated: false };
        render(<Harness />);
        await load();

        expect(screen.getByText('No hay productos con esa búsqueda.')).toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: 'Marcar los 0 que se ven' })).toBeDisabled();
    });

    it('says when there are more products than it shows', async () => {
        answer = { products: [product(1, 'Aspirina')], truncated: true };
        render(<Harness />);
        await load();

        expect(screen.getByRole('note')).toHaveTextContent('Hay más de 1.000 productos con esta búsqueda');
    });

    it('says the list could not be loaded and tries again on request', async () => {
        fetchMock.mockResolvedValueOnce({ ok: false, json: async () => ({}) });
        render(<Harness />);
        await load();

        expect(screen.getByRole('alert')).toHaveTextContent('No se pudo cargar la lista de productos.');
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await load();

        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: /Aspirina/ })).toBeInTheDocument();
    });

    it('does not fail when the request cannot even be made', async () => {
        fetchMock.mockRejectedValueOnce(new TypeError('offline'));
        render(<Harness />);
        await load();

        expect(screen.getByRole('alert')).toHaveTextContent('No se pudo cargar la lista de productos.');
    });

    it('keeps the answer of the last search when an earlier one is slow', async () => {
        let release: (value: unknown) => void = () => undefined;
        fetchMock.mockImplementationOnce(() => new Promise((resolve) => (release = resolve)));
        render(<Harness />);
        await load(260);

        answer = { products: [product(2, 'Ibuprofeno')], truncated: false };
        fireEvent.change(screen.getByLabelText('Buscar productos para elegir'), { target: { value: 'ibu' } });
        await load(260);
        await act(async () => release({ ok: true, json: async () => ({ products: [product(1, 'Aspirina')], truncated: false }) }));

        expect(screen.getByRole('checkbox', { name: /Ibuprofeno/ })).toBeInTheDocument();
        expect(screen.queryByRole('checkbox', { name: /Aspirina/ })).not.toBeInTheDocument();
    });
});
