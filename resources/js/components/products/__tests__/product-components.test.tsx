import { router } from '@inertiajs/react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { MoneyField, NumberField, PromotionFields, SwitchRow, TaxField, TypeSwitch, priceWithDiscount, todayInBogota } from '../product-fields';
import { ProductCards, ProductTable, priceLabel } from '../product-list';
import { ProductThumb, StatusPill, StockFigure, TypePill, isLowStock } from '../product-meta';

vi.mock('@inertiajs/react', () => ({ Link: 'a', router: { visit: vi.fn() } }));
vi.mock('@/lib/image-upload', () => ({ prepareImageForUpload: vi.fn(async (file: File) => file) }));

const product = (overrides: Record<string, unknown> = {}) =>
    ({
        id: 1,
        name: 'Bolso',
        code: 'SKU-1',
        sale_price: 150000,
        tax: 19,
        stock: 12,
        min_stock: 5,
        status: true,
        type: 'producto',
        variable_price: false,
        image_url: '/img/1.jpg',
        category: { id: 1, name: 'Bolsos' },
        branch: { id: 1, name: 'Centro' },
        ...overrides,
    }) as never;

const text = (node: HTMLElement) => (node.textContent ?? '').replace(/\s/g, ' ');

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

beforeEach(() => vi.clearAllMocks());

describe('product meta', () => {
    it('treats stock at or under the minimum as low, and never a service', () => {
        expect(isLowStock({ type: 'producto', stock: 5, min_stock: 5 })).toBe(true);
        expect(isLowStock({ type: 'producto', stock: 6, min_stock: 5 })).toBe(false);
        expect(isLowStock({ type: 'servicio', stock: 0, min_stock: 5 })).toBe(false);
    });

    it('shows a dash for a service and the figure alone otherwise', () => {
        const { rerender } = render(<StockFigure product={{ type: 'servicio', stock: 0, min_stock: 0 }} />);
        expect(screen.getByText('—')).toBeInTheDocument();

        rerender(<StockFigure product={{ type: 'producto', stock: 3, min_stock: 5 }} />);
        expect(screen.getByText('3').className).toContain('red');

        rerender(<StockFigure product={{ type: 'producto', stock: 9, min_stock: 5 }} />);
        expect(screen.getByText('9').className).not.toContain('red');
    });

    it('names the type and the state', () => {
        const { rerender } = render(<TypePill type="servicio" />);
        expect(screen.getByText('Servicio')).toBeInTheDocument();
        rerender(<TypePill type="producto" />);
        expect(screen.getByText('Producto')).toBeInTheDocument();

        rerender(<StatusPill active={false} />);
        expect(screen.getByText('Inactivo')).toBeInTheDocument();
        rerender(<StatusPill active />);
        expect(screen.getByText('Activo')).toBeInTheDocument();
    });

    it('renders the photo only when there is an address', () => {
        const { rerender } = render(<ProductThumb src="/a.jpg" name="Bolso" />);
        expect(screen.getByAltText('Bolso')).toHaveAttribute('src', '/a.jpg');

        rerender(<ProductThumb src="" name="Bolso" />);
        expect(screen.queryByAltText('Bolso')).not.toBeInTheDocument();
    });

    it('falls back to the placeholder when the photo file is gone, and retries a new address', () => {
        const { rerender } = render(<ProductThumb src="/borrada.webp" name="Escapulario" />);

        fireEvent.error(screen.getByAltText('Escapulario'));
        expect(screen.queryByAltText('Escapulario')).not.toBeInTheDocument();

        rerender(<ProductThumb src="/nueva.webp" name="Escapulario" />);
        expect(screen.getByAltText('Escapulario')).toHaveAttribute('src', '/nueva.webp');
    });
});

describe('product list', () => {
    const base = { selectable: true, selectedIds: new Set<number>(), onToggle: vi.fn(), busy: false, showBranch: false, canEdit: true };

    it('words the price, with "Variable" for a quoted service', () => {
        expect(priceLabel(product()).replace(/\s/g, ' ')).toBe('$ 150.000');
        expect(priceLabel(product({ type: 'servicio', variable_price: true }))).toBe('Variable');
        expect(priceLabel(product({ type: 'servicio', variable_price: false })).replace(/\s/g, ' ')).toBe('$ 150.000');
    });

    it('lets a card be ticked for labels without opening it', () => {
        render(<ProductCards {...base} products={[product()]} />);

        fireEvent.click(screen.getByLabelText('Seleccionar Bolso para imprimir etiqueta'));

        expect(base.onToggle).toHaveBeenCalledWith(1);
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('has no checkbox when the user cannot print labels', () => {
        render(<ProductCards {...base} selectable={false} products={[product()]} />);

        expect(screen.queryByLabelText(/para imprimir etiqueta/)).not.toBeInTheDocument();
    });

    it('shows the branch next to the category only when asked', () => {
        const { rerender } = render(<ProductCards {...base} products={[product()]} />);
        expect(text(screen.getByRole('link', { name: /Bolso/ }))).not.toContain('Centro');

        rerender(<ProductCards {...base} showBranch products={[product()]} />);
        expect(text(screen.getByRole('link', { name: /Bolso/ }))).toContain('SKU-1 · Bolsos · Centro');
    });

    it('opens the product when a table row is pressed, but not when its checkbox or links are', () => {
        render(<ProductTable {...base} canEdit products={[product()]} />);

        fireEvent.click(screen.getByLabelText('Seleccionar Bolso para imprimir etiqueta'));
        expect(router.visit).not.toHaveBeenCalled();

        const edit = screen.getByRole('link', { name: 'Editar Bolso' });
        edit.addEventListener('click', (event) => event.preventDefault());
        fireEvent.click(edit);
        expect(router.visit).not.toHaveBeenCalled();

        fireEvent.click(within(screen.getByRole('table')).getByText('SKU-1'));
        expect(router.visit).toHaveBeenCalledWith('/products/1');
    });

    it('offers the edit shortcut only with permission and marks the selected row', () => {
        const { rerender } = render(<ProductTable {...base} canEdit={false} selectedIds={new Set([1])} products={[product()]} />);
        expect(screen.queryByRole('link', { name: 'Editar Bolso' })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver Bolso' })).toHaveAttribute('href', '/products/1');
        expect(screen.getByLabelText('Seleccionar Bolso para imprimir etiqueta')).toBeChecked();

        rerender(<ProductTable {...base} canEdit products={[product()]} />);
        expect(screen.getByRole('link', { name: 'Editar Bolso' })).toHaveAttribute('href', '/products/1/edit');
    });

    it('hides the selection and branch columns when they do not apply', () => {
        render(<ProductTable {...base} selectable={false} products={[product()]} />);

        expect(screen.queryByText('Sucursal')).not.toBeInTheDocument();
        expect(screen.queryByLabelText(/para imprimir etiqueta/)).not.toBeInTheDocument();
    });
});

describe('promotion fields', () => {
    const promotion = (overrides: Partial<React.ComponentProps<typeof PromotionFields>> = {}) => {
        const props: React.ComponentProps<typeof PromotionFields> = {
            listPrice: 50000,
            percent: '',
            endsOn: '',
            onPercent: vi.fn(),
            onEndsOn: vi.fn(),
            ...overrides,
        };
        render(<PromotionFields {...props} />);
        return props;
    };

    it('computes the price with the discount the way the server does', () => {
        expect(priceWithDiscount(50000, 10)).toBe(45000);
        expect(priceWithDiscount(100, 33.33)).toBe(66.67);
        expect(priceWithDiscount(50000, 0)).toBe(50000);
    });

    it('says nothing and keeps the date closed while there is no percentage', () => {
        promotion();

        expect(screen.queryByRole('status')).not.toBeInTheDocument();
        expect(document.getElementById('discount_ends_on')).toBeDisabled();
    });

    it('reports the percentage as a number, or empty when it is cleared', () => {
        const { onPercent } = promotion({ percent: 10 });

        fireEvent.change(document.getElementById('discount_percent') as HTMLInputElement, { target: { value: '25.5' } });
        fireEvent.change(document.getElementById('discount_percent') as HTMLInputElement, { target: { value: '' } });

        expect(onPercent).toHaveBeenNthCalledWith(1, 25.5);
        expect(onPercent).toHaveBeenNthCalledWith(2, '');
    });

    it('shows the final price and what is saved', () => {
        promotion({ percent: 10 });

        expect(screen.getByRole('status')).toHaveTextContent(/Precio con descuento: .*45\.000.* \(ahorra .*5\.000\)/);
    });

    it('reports the last day of the promotion', () => {
        const { onEndsOn } = promotion({ percent: 10 });

        fireEvent.change(document.getElementById('discount_ends_on') as HTMLInputElement, { target: { value: '2027-01-15' } });

        expect(onEndsOn).toHaveBeenCalledWith('2027-01-15');
    });

    it('warns when the last day has already passed and says it sells at the list price', () => {
        promotion({ percent: 10, endsOn: '2020-01-01' });

        expect(screen.getByRole('status')).toHaveTextContent('Esta promoción ya terminó: se vende al precio de lista.');
    });

    it('keeps a promotion that ends today, and today is the day in Bogotá', () => {
        expect(todayInBogota()).toMatch(/^\d{4}-\d{2}-\d{2}$/);
        promotion({ percent: 10, endsOn: todayInBogota() });

        expect(screen.getByRole('status')).toHaveTextContent('Precio con descuento');
    });

    it('shows the errors the server sent', () => {
        promotion({ percent: 150, percentError: 'El descuento no puede ser mayor que 99,99.', endsOnError: 'Fecha inválida.' });

        expect(screen.getByText('El descuento no puede ser mayor que 99,99.')).toBeInTheDocument();
        expect(screen.getByText('Fecha inválida.')).toBeInTheDocument();
    });
});

describe('product fields', () => {
    it('chooses the type and says which one is chosen', () => {
        const onChange = vi.fn();
        render(<TypeSwitch value="producto" onChange={onChange} />);

        expect(screen.getByRole('button', { name: /Producto/ })).toHaveAttribute('aria-pressed', 'true');
        fireEvent.click(screen.getByRole('button', { name: /Servicio/ }));

        expect(onChange).toHaveBeenCalledWith('servicio');
    });

    it('lets the tax be typed, cleared or chosen between 19% and 0%, and marks the chosen one', () => {
        const onInput = vi.fn();
        const { rerender } = render(<TaxField value="" hint="ayuda" onInput={onInput} />);

        expect((document.getElementById('tax') as HTMLInputElement).value).toBe('');
        expect(screen.getByRole('button', { name: 'IVA 19%' })).toHaveAttribute('aria-pressed', 'false');
        expect(screen.getByRole('button', { name: 'Sin IVA (0%)' })).toHaveAttribute('aria-pressed', 'false');
        fireEvent.change(document.getElementById('tax') as HTMLInputElement, { target: { value: '5' } });
        expect(onInput).toHaveBeenLastCalledWith(5);
        fireEvent.click(screen.getByRole('button', { name: 'Sin IVA (0%)' }));
        expect(onInput).toHaveBeenLastCalledWith(0);

        rerender(<TaxField value={19} hint="ayuda" onInput={onInput} />);
        expect(screen.getByRole('button', { name: 'IVA 19%' })).toHaveAttribute('aria-pressed', 'true');
        fireEvent.change(document.getElementById('tax') as HTMLInputElement, { target: { value: '' } });
        expect(onInput).toHaveBeenLastCalledWith('');
    });

    it('formats money while typing and reports the number', () => {
        const onChange = vi.fn();
        render(<MoneyField id="sale_price" label="Precio de venta" required value={0} onChange={onChange} error="Obligatorio" />);

        fireEvent.change(document.getElementById('sale_price') as HTMLInputElement, { target: { value: '150000' } });

        expect(onChange).toHaveBeenCalledWith(150000);
        expect(screen.getByRole('alert')).toHaveTextContent('Obligatorio');
    });

    it('keeps an empty number empty instead of turning it into zero', () => {
        const onChange = vi.fn();
        render(<NumberField id="stock" label="Stock inicial" value={4} onChange={onChange} />);
        const input = document.getElementById('stock') as HTMLInputElement;

        fireEvent.change(input, { target: { value: '' } });
        expect(onChange).toHaveBeenLastCalledWith('');
        fireEvent.change(input, { target: { value: '7' } });
        expect(onChange).toHaveBeenLastCalledWith(7);
    });

    it('toggles a labeled switch row through its label', () => {
        const onCheckedChange = vi.fn();
        render(<SwitchRow id="status" title="Visibilidad" checked label="Activo" hint="ayuda" onCheckedChange={onCheckedChange} />);

        fireEvent.click(screen.getByRole('switch', { name: 'Activo' }));

        expect(onCheckedChange).toHaveBeenCalledWith(false);
    });
});
