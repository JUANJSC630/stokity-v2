import { fireEvent, render, screen } from '@testing-library/react';
import { createRef } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { ProductSearchPanel } from '../product-search-panel';

vi.mock('@inertiajs/react', () => ({ usePage: vi.fn(() => ({ props: { business: { brand_color: '#C4686F' } } })) }));

Element.prototype.scrollIntoView = vi.fn();

const product = (id: number, name: string) =>
    ({ id, name, code: `P-${id}`, sale_price: 1000, tax: 0, stock: 5, type: 'producto', variable_price: false, image_url: '' }) as never;

function panel(overrides: Partial<React.ComponentProps<typeof ProductSearchPanel>> = {}) {
    const props: React.ComponentProps<typeof ProductSearchPanel> = {
        query: 'ace',
        onQueryChange: vi.fn(),
        searching: false,
        searchRef: createRef<HTMLInputElement>(),
        categories: [],
        selectedCategory: '',
        selectedType: '',
        onSelectAll: vi.fn(),
        onSelectServices: vi.fn(),
        onSelectCategory: vi.fn(),
        results: [product(1, 'Acetaminofén'), product(2, 'Aceite')],
        activeIndex: 1,
        onActiveIndexChange: vi.fn(),
        onAdd: vi.fn(),
        cartIsEmpty: true,
        showShortcuts: false,
        onShowShortcuts: vi.fn(),
        ...overrides,
    };

    return { props, ...render(<ProductSearchPanel {...props} />) };
}

describe('ProductSearchPanel on a tablet', () => {
    const longName = 'Acetaminofén 500 mg tableta recubierta caja por 100 unidades';

    it('lets the name wrap over three lines on a tablet and keeps the whole name in a tooltip', () => {
        panel({ results: [product(1, longName)] });

        const name = screen.getByText(longName);

        expect(name).toHaveAttribute('title', longName);
        expect(name).toHaveClass('line-clamp-3', 'xl:line-clamp-2');
    });

    it('keeps the info button of the medicine at 44 px and the whole row as the option', () => {
        panel({
            results: [{ ...(product(1, longName) as object), drug_info: { active_ingredients: 'Acetaminofén' } } as never],
            onOpenDrugSheet: vi.fn(),
        });

        expect(screen.getByRole('option', { name: /Agregar Acetaminofén 500 mg tableta recubierta/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Ver ficha de/ })).toHaveClass('size-11');
    });
});

describe('ProductSearchPanel accessibility', () => {
    it('is a combobox that owns a listbox of options', () => {
        panel();

        const input = screen.getByRole('combobox', { name: 'Buscar producto' });
        const list = screen.getByRole('listbox', { name: 'Resultados de la búsqueda' });

        expect(input).toHaveAttribute('aria-controls', list.id);
        expect(input).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getAllByRole('option')).toHaveLength(2);
    });

    it('points aria-activedescendant at the highlighted option and marks it selected', () => {
        panel({ activeIndex: 1 });

        const options = screen.getAllByRole('option');

        expect(screen.getByRole('combobox')).toHaveAttribute('aria-activedescendant', options[1].id);
        expect(options[1]).toHaveAttribute('aria-selected', 'true');
        expect(options[0]).toHaveAttribute('aria-selected', 'false');
    });

    it('has no active descendant and is collapsed without results', () => {
        panel({ results: [], query: '' });

        const input = screen.getByRole('combobox');

        expect(input).not.toHaveAttribute('aria-activedescendant');
        expect(input).not.toHaveAttribute('aria-controls');
        expect(input).toHaveAttribute('aria-expanded', 'false');
        expect(screen.queryByRole('listbox')).not.toBeInTheDocument();
        expect(screen.queryAllByRole('option')).toHaveLength(0);
    });

    it('keeps an out-of-range highlight from naming a missing option', () => {
        panel({ activeIndex: 7 });

        expect(screen.getByRole('combobox')).not.toHaveAttribute('aria-activedescendant');
    });

    it('names the shortcuts button for what it does and keeps a 44 px target on tablets', () => {
        const { props } = panel();

        const button = screen.getByRole('button', { name: 'Mostrar atajos de teclado' });
        expect(button).toHaveAttribute('aria-expanded', 'false');
        expect(button.className).toContain('size-11');
        expect(button.className).toContain('lg:size-8');

        fireEvent.click(button);
        expect(props.onShowShortcuts).toHaveBeenCalledWith(true);
    });

    it('adds the product by clicking the option itself, with no button inside it', () => {
        const { props } = panel();

        const option = screen.getAllByRole('option')[0];
        fireEvent.click(option);

        expect(option.querySelector('button')).toBeNull();
        expect(props.onAdd).toHaveBeenCalledWith(props.results[0]);
    });

    it('does not add a product without stock and says so on the option', () => {
        const { props } = panel({ results: [{ ...(product(3, 'Agotado') as object), stock: 0 } as never] });

        const option = screen.getByRole('option');
        fireEvent.click(option);

        expect(option).toHaveAttribute('aria-disabled', 'true');
        expect(props.onAdd).not.toHaveBeenCalled();
    });

    it('keeps the sheet button next to the option, not inside it, and it does not add the product', () => {
        const onOpenDrugSheet = vi.fn();
        const withSheet = { ...(product(4, 'Con ficha') as object), drug_info: { active_ingredients: 'X' } } as never;
        const { props } = panel({ results: [withSheet], activeIndex: 0, onOpenDrugSheet });

        const option = screen.getByRole('option');
        const sheet = screen.getByRole('button', { name: 'Ver ficha de Con ficha' });
        fireEvent.click(sheet);

        expect(option.contains(sheet)).toBe(false);
        expect(onOpenDrugSheet).toHaveBeenCalled();
        expect(props.onAdd).not.toHaveBeenCalled();
    });
});
