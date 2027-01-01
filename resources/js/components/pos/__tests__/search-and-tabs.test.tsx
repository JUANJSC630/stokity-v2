import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { createRef } from 'react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { MobileTabs } from '../mobile-tabs';
import { ProductSearchPanel } from '../product-search-panel';

vi.mock('@inertiajs/react', () => ({ usePage: vi.fn(() => ({ props: { business: { brand_color: '#C4686F' } } })) }));

const products = [
    {
        id: 1,
        name: 'Collar de perlas Luna',
        code: 'COL-001',
        sale_price: 45000,
        tax: 0,
        stock: 12,
        type: 'producto',
        variable_price: false,
        image_url: '',
    },
    {
        id: 2,
        name: 'Pulsera agotada',
        code: 'PUL-032',
        sale_price: 12000,
        tax: 0,
        stock: 0,
        type: 'producto',
        variable_price: false,
        image_url: 'https://cdn.test/p.jpg',
    },
    {
        id: 3,
        name: 'Arreglo de joyería',
        code: 'SRV-001',
        sale_price: 20000,
        tax: 0,
        stock: 0,
        type: 'servicio',
        variable_price: true,
        image_url: '',
    },
] as never[];

const categories = [
    { id: 1, name: 'Collares' },
    { id: 2, name: 'Servicios' },
    { id: 3, name: 'Aretes' },
];

function setup(overrides: Partial<React.ComponentProps<typeof ProductSearchPanel>> = {}) {
    const props: React.ComponentProps<typeof ProductSearchPanel> = {
        query: '',
        onQueryChange: vi.fn(),
        searching: false,
        searchRef: createRef<HTMLInputElement>(),
        categories,
        selectedCategory: '',
        selectedType: '',
        onSelectAll: vi.fn(),
        activeIndex: 0,
        onActiveIndexChange: vi.fn(),
        onSelectServices: vi.fn(),
        onSelectCategory: vi.fn(),
        results: [],
        onAdd: vi.fn(),
        cartIsEmpty: true,
        showShortcuts: false,
        onShowShortcuts: vi.fn(),
        ...overrides,
    };
    render(<ProductSearchPanel {...props} />);
    return props;
}

beforeAll(() => {
    Element.prototype.scrollIntoView = vi.fn();
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

beforeEach(() => vi.clearAllMocks());

describe('ProductSearchPanel', () => {
    it('counts only the units that can be sold, and says when all of them expired', () => {
        const expiry = { band: 'expired', days: -18, next_batch: null, next_band: null, next_days: null, expired_units: 5 };
        setup({
            query: 'metro',
            results: [
                { ...(products[0] as object), id: 8, name: 'Metronidazol', stock: 5, expiry: { ...expiry, sellable_stock: 0 } },
                { ...(products[0] as object), id: 9, name: 'Loratadina', stock: 12, expiry: { ...expiry, sellable_stock: 7 } },
            ] as never[],
        });

        const [expired, partly] = screen.getAllByRole('option', { name: /^Agregar/ });
        expect(expired).toHaveTextContent('Sin stock vendible');
        expect(expired).not.toHaveTextContent('Stock: 5');
        expect(expired).toHaveAttribute('aria-disabled', 'true');
        expect(partly).toHaveTextContent('Stock: 7');
        expect(partly).not.toHaveAttribute('aria-disabled');
    });

    it('counts the units a Reservado credit holds out of what can be sold, and says so', () => {
        setup({
            query: 'dolex',
            results: [
                { ...(products[0] as object), id: 8, name: 'Dolex', stock: 10, held_stock: 10, available_stock: 0 },
                { ...(products[0] as object), id: 9, name: 'Loratadina', stock: 12, held_stock: 5, available_stock: 7 },
                { ...(products[0] as object), id: 10, name: 'Ibuprofeno', stock: 4, held_stock: 0, available_stock: 4 },
            ] as never[],
        });

        const [held, partly, free] = screen.getAllByRole('option', { name: /^Agregar/ });
        expect(held).toHaveTextContent('Sin stock vendible');
        expect(held).toHaveTextContent('10 apartadas en créditos');
        expect(held).toHaveAttribute('aria-disabled', 'true');
        expect(partly).toHaveTextContent('Stock: 7');
        expect(partly).toHaveTextContent('5 apartadas en créditos');
        expect(partly).not.toHaveAttribute('aria-disabled');
        expect(free).not.toHaveTextContent('apartadas');
    });

    it('counts the units a Reservado credit holds out of what can be sold, and says so', () => {
        setup({
            query: 'dolex',
            results: [
                { ...(products[0] as object), id: 8, name: 'Dolex', stock: 10, held_stock: 10, available_stock: 0 },
                { ...(products[0] as object), id: 9, name: 'Loratadina', stock: 12, held_stock: 5, available_stock: 7 },
                { ...(products[0] as object), id: 10, name: 'Ibuprofeno', stock: 4, held_stock: 0, available_stock: 4 },
            ] as never[],
        });

        const [held, partly, free] = screen.getAllByRole('option', { name: /^Agregar/ });
        expect(held).toHaveTextContent('Sin stock vendible');
        expect(held).toHaveTextContent('10 apartadas en créditos');
        expect(held).toHaveAttribute('aria-disabled', 'true');
        expect(partly).toHaveTextContent('Stock: 7');
        expect(partly).toHaveTextContent('5 apartadas en créditos');
        expect(partly).not.toHaveAttribute('aria-disabled');
        expect(free).not.toHaveTextContent('apartadas');
    });

    it('is one Tab stop for all the categories, moved with the arrows', () => {
        const { onSelectCategory } = setup({ selectedCategory: '1' });
        const chips = within(screen.getByRole('toolbar', { name: 'Filtrar por categoría' })).getAllByRole('button');
        expect(chips.map((chip) => chip.textContent)).toEqual(['Todas', 'Servicios', 'Collares', 'Aretes']);
        expect(chips.map((chip) => chip.tabIndex)).toEqual([-1, -1, 0, -1]);

        act(() => chips[2].focus());
        fireEvent.keyDown(chips[2], { key: 'ArrowRight' });
        expect(chips[3]).toHaveFocus();
        expect(chips.map((chip) => chip.tabIndex)).toEqual([-1, -1, -1, 0]);
        fireEvent.keyDown(chips[3], { key: 'ArrowRight' });
        expect(chips[0]).toHaveFocus();
        fireEvent.keyDown(chips[0], { key: 'End' });
        expect(chips[3]).toHaveFocus();
        expect(onSelectCategory).not.toHaveBeenCalled();

        fireEvent.click(chips[3]);
        expect(onSelectCategory).toHaveBeenCalledWith('3');
    });

    it('shows the promotion price with the list price struck out and the percentage', () => {
        const promo = { ...(products[0] as object), sale_price: 40500, list_price: 45000, discount_percent: 10 };
        setup({ query: 'col', results: [promo] as never[] });

        expect(
            screen.getByRole('option', { name: /Agregar Collar de perlas Luna al carrito, .*40\.500, con 10 % de descuento/ }),
        ).toBeInTheDocument();
        expect(screen.getByText('−10 %')).toBeInTheDocument();
        expect(screen.getByText(/45\.000/).tagName).toBe('S');
    });

    it('shows no promotion marks on a product without one', () => {
        setup({ query: 'col', results: [products[0]] as never[] });

        expect(screen.queryByText(/%/)).not.toBeInTheDocument();
        expect(screen.queryByText(/45\.000/, { selector: 's' })).not.toBeInTheDocument();
    });

    it('invites to search when nothing was typed and the cart is empty', () => {
        setup();

        expect(screen.getByText('Escribe para buscar productos')).toBeInTheDocument();
    });

    it('does not show that invitation once the cart has items', () => {
        setup({ cartIsEmpty: false });

        expect(screen.queryByText('Escribe para buscar productos')).not.toBeInTheDocument();
    });

    it('reports typing and clears the search with the inline button', () => {
        const { onQueryChange } = setup({ query: 'co' });

        fireEvent.change(screen.getByLabelText('Buscar producto'), { target: { value: 'col' } });
        fireEvent.click(screen.getByRole('button', { name: 'Borrar búsqueda' }));

        expect(onQueryChange).toHaveBeenCalledWith('col');
        expect(onQueryChange).toHaveBeenCalledWith('');
    });

    it('shows the searching hint instead of the clear button while searching', () => {
        setup({ query: 'co', searching: true });

        expect(screen.getByText('Buscando...')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Borrar búsqueda' })).not.toBeInTheDocument();
    });

    it('lists the services chip once, hides a category that is itself called Servicios, and marks the selection', () => {
        setup({ selectedCategory: '3' });

        expect(screen.getAllByRole('button', { name: 'Servicios' })).toHaveLength(1);
        expect(screen.getByRole('button', { name: 'Aretes' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Todas' })).toHaveAttribute('aria-pressed', 'false');
    });

    it('reports each kind of filter', () => {
        const props = setup();

        fireEvent.click(screen.getByRole('button', { name: 'Servicios' }));
        fireEvent.click(screen.getByRole('button', { name: 'Collares' }));
        fireEvent.click(screen.getByRole('button', { name: 'Todas' }));

        expect(props.onSelectServices).toHaveBeenCalledTimes(1);
        expect(props.onSelectCategory).toHaveBeenCalledWith('1');
        expect(props.onSelectAll).toHaveBeenCalledTimes(1);
    });

    it('lists results with price and stock, and adds the one that is tapped', () => {
        const props = setup({ query: 'co', results: products });

        const collar = screen.getByRole('option', { name: /Agregar Collar de perlas Luna al carrito, \$\s45\.000/ });
        expect(within(collar).getByText('Stock: 12')).toBeInTheDocument();
        fireEvent.click(collar);

        expect(props.onAdd).toHaveBeenCalledWith(products[0]);
    });

    it('highlights the active result and reports the one under the mouse', () => {
        const props = setup({ query: 'co', results: products, activeIndex: 1 });

        const rows = screen.getAllByRole('option', { name: /^Agregar .* al carrito/ });
        expect(rows[1]).toHaveAttribute('aria-selected', 'true');
        expect(rows[0]).not.toHaveAttribute('aria-selected', 'true');

        fireEvent.mouseMove(rows[0]);
        expect(props.onActiveIndexChange).toHaveBeenCalledWith(0);
    });

    it('disables products without stock but keeps services available', () => {
        setup({ query: 'a', results: products });

        expect(screen.getByRole('option', { name: /Agregar Pulsera agotada/ })).toHaveAttribute('aria-disabled', 'true');
        expect(screen.getByRole('option', { name: /Agregar Arreglo de joyería/ })).not.toHaveAttribute('aria-disabled');
        expect(screen.getByText('A cotizar')).toBeInTheDocument();
    });

    it('says when nothing matches', () => {
        setup({ query: 'zzz', results: [] });

        expect(screen.getByText('No se encontraron productos')).toBeInTheDocument();
    });

    it('does not claim "nothing found" while it is still searching', () => {
        setup({ query: 'zzz', searching: true });

        expect(screen.queryByText('No se encontraron productos')).not.toBeInTheDocument();
    });

    it('opens and closes the shortcuts panel', () => {
        const { onShowShortcuts } = setup({ showShortcuts: true });

        expect(screen.getByText('Atajos de teclado')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Cerrar atajos' }));
        fireEvent.click(screen.getByTitle('Ver todos los atajos (?)'));

        expect(onShowShortcuts).toHaveBeenCalledWith(false);
        expect(onShowShortcuts).toHaveBeenCalledWith(true);
    });
});

describe('MobileTabs', () => {
    it('marks the active view and reports the one the user picks', () => {
        const onChange = vi.fn();
        render(<MobileTabs active="search" onChange={onChange} itemCount={0} total={0} />);

        expect(screen.getByRole('tab', { name: 'Buscar' })).toHaveAttribute('aria-selected', 'true');
        expect(screen.getByRole('tab', { name: 'Carrito' })).toHaveAttribute('aria-selected', 'false');

        fireEvent.click(screen.getByRole('tab', { name: 'Carrito' }));
        expect(onChange).toHaveBeenCalledWith('cart');
    });

    it('shows how many lines and the running total on the cart tab', () => {
        render(<MobileTabs active="search" onChange={vi.fn()} itemCount={3} total={135000} />);

        const cart = screen.getByRole('tab', { name: /Ver carrito/ });
        expect(cart.textContent?.replace(/\s/g, ' ')).toContain('Ver carrito · $ 135.000');
        expect(within(cart).getByText('3')).toBeInTheDocument();
    });

    it('goes back to search from the cart view', () => {
        const onChange = vi.fn();
        render(<MobileTabs active="cart" onChange={onChange} itemCount={2} total={90000} />);

        fireEvent.click(screen.getByRole('tab', { name: 'Buscar' }));

        expect(onChange).toHaveBeenCalledWith('search');
    });
});
