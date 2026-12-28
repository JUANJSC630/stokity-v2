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
        expect(input).toHaveAttribute('aria-expanded', 'false');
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
});
