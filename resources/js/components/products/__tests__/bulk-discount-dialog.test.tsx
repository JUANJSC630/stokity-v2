import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { BulkDiscountDialog, describeFilters } from '../bulk-discount-dialog';

function setup(overrides: Partial<React.ComponentProps<typeof BulkDiscountDialog>> = {}) {
    const props: React.ComponentProps<typeof BulkDiscountDialog> = {
        open: true,
        onOpenChange: vi.fn(),
        selectedCount: 3,
        filteredTotal: 100,
        filterLabel: 'categoría Medicamentos',
        busy: false,
        onSubmit: vi.fn(),
        ...overrides,
    };
    const view = render(<BulkDiscountDialog {...props} />);
    return { props, ...view };
}

const typePercent = (value: string) => fireEvent.change(screen.getByLabelText('Descuento (%)'), { target: { value } });

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

const catalog = [
    {
        id: 1,
        name: 'Aspirina',
        code: 'ASP',
        category: { id: 5, name: 'Medicamentos' },
        type: 'producto',
        variable_price: false,
        tax: 0,
        status: true,
        discount_percent: null,
        commission_percent: null,
    },
    {
        id: 2,
        name: 'Ibuprofeno',
        code: 'IBU',
        category: { id: 5, name: 'Medicamentos' },
        type: 'producto',
        variable_price: false,
        tax: 0,
        status: true,
        discount_percent: 10,
        commission_percent: 5,
    },
    {
        id: 3,
        name: 'Champú',
        code: 'CHA',
        category: { id: 6, name: 'Cuidado' },
        type: 'producto',
        variable_price: false,
        tax: 19,
        status: true,
        discount_percent: null,
        commission_percent: null,
    },
];

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({ ok: true, json: async () => ({ products: catalog, truncated: false }) })),
    );
});

describe('BulkDiscountDialog: the list inside the dialog', () => {
    const pick = async (...names: string[]) => {
        for (const name of names) fireEvent.click(await screen.findByRole('checkbox', { name: new RegExp(name) }));
    };

    it('is the first option and the one it starts on when nothing is ticked in the catalog', async () => {
        setup({ selectedCount: 0 });

        expect(screen.getByLabelText('Elegir los productos en una lista')).toBeChecked();
        expect(await screen.findByLabelText('Buscar productos para elegir')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Aplicar descuento' })).toBeDisabled();
    });

    it('starts on the ticked products when there are some, and shows the list only when asked', async () => {
        setup();

        expect(screen.getByLabelText('Los 3 artículos marcados en la lista')).toBeChecked();
        expect(screen.queryByLabelText('Buscar productos para elegir')).not.toBeInTheDocument();

        fireEvent.click(screen.getByLabelText('Elegir los productos en una lista'));
        expect(await screen.findByLabelText('Buscar productos para elegir')).toBeInTheDocument();
    });

    it('applies to exactly the products picked, after asking', async () => {
        const { props } = setup({ selectedCount: 0 });

        await pick('Aspirina', 'Champú');
        expect(screen.getByLabelText('Elegir los productos en una lista (2 elegidos)')).toBeChecked();
        typePercent('15');
        fireEvent.change(screen.getByLabelText('Descuento hasta (opcional)'), { target: { value: '2027-03-01' } });
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));

        expect(screen.getByRole('status')).toHaveTextContent(/Se aplicará 15 % de descuento hasta el .*2027.* a 2 artículos\./);
        expect(screen.getByRole('status')).toHaveTextContent('Elegidos en la lista del cuadro.');
        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));

        expect(props.onSubmit).toHaveBeenCalledWith({
            scope: 'picked',
            productIds: expect.arrayContaining([1, 3]),
            percent: 15,
            endsOn: '2027-03-01',
        });
        expect((props.onSubmit as ReturnType<typeof vi.fn>).mock.calls[0][0].productIds).toHaveLength(2);
    });

    it('takes the promotion off the products picked', async () => {
        const { props } = setup({ selectedCount: 0 });

        await pick('Ibuprofeno');
        fireEvent.click(screen.getByRole('button', { name: 'Quitar descuento' }));
        expect(screen.getByRole('status')).toHaveTextContent('Se quitará el descuento de 1 artículo.');
        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));

        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'picked', productIds: [2], percent: null, endsOn: null });
    });

    it('does not send the products picked when another scope is used', async () => {
        const { props } = setup({ selectedCount: 0 });

        await pick('Aspirina');
        fireEvent.click(screen.getByLabelText('Todos los 100 artículos del filtro actual'));
        typePercent('10');
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));
        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));

        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'filtered', productIds: undefined, percent: 10, endsOn: null });
    });

    it('forgets what was picked each time it opens', async () => {
        const { props, rerender } = setup({ selectedCount: 0 });
        await pick('Aspirina');

        rerender(<BulkDiscountDialog {...props} open={false} />);
        rerender(<BulkDiscountDialog {...props} open />);

        expect(screen.getByLabelText('Elegir los productos en una lista')).toBeChecked();
        expect(await screen.findByRole('checkbox', { name: /Aspirina/ })).not.toBeChecked();
    });

    it('works for the commission too, with the commission each product has', async () => {
        const { props } = setup({ selectedCount: 0, kind: 'commission' });

        const row = (await screen.findByRole('checkbox', { name: /Ibuprofeno/ })).closest('label') as HTMLElement;
        expect(within(row).getByText('5 %')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('checkbox', { name: /Aspirina/ }));
        fireEvent.change(screen.getByLabelText('Comisión (%)'), { target: { value: '10' } });
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar comisión' }));
        expect(screen.getByRole('status')).toHaveTextContent('Se pondrá 10 % de comisión a 1 artículo.');
        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));

        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'picked', productIds: [1], percent: 10, endsOn: null });
    });

    it('waits for the list before enabling anything and keeps the dialog usable if it fails', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({ ok: false, json: async () => ({}) })),
        );
        setup({ selectedCount: 0 });

        expect(await screen.findByRole('alert')).toHaveTextContent('No se pudo cargar la lista de productos.');
        expect(screen.getByRole('button', { name: 'Aplicar descuento' })).toBeDisabled();
        expect(screen.getByLabelText('Todos los 100 artículos del filtro actual')).toBeEnabled();
        await waitFor(() => expect(screen.getByRole('button', { name: 'Cancelar' })).toBeEnabled());
    });
});

describe('BulkDiscountDialog', () => {
    it('offers the ticked articles and every article of the filter, and says which filter it is', () => {
        setup();

        expect(screen.getByLabelText('Los 3 artículos marcados en la lista')).toBeChecked();
        expect(screen.getByLabelText('Todos los 100 artículos del filtro actual')).not.toBeChecked();
        expect(screen.getByText('Filtro actual: categoría Medicamentos.')).toBeInTheDocument();
    });

    it('cannot use the ticked option when nothing is ticked, and the filter is still there', () => {
        setup({ selectedCount: 0 });

        expect(screen.getByLabelText('Los 0 artículos marcados en la lista')).toBeDisabled();
        expect(screen.getByLabelText('Todos los 100 artículos del filtro actual')).toBeEnabled();
    });

    it('asks before applying and then sends the percentage and the last day', () => {
        const { props } = setup();

        typePercent('10');
        fireEvent.change(screen.getByLabelText('Descuento hasta (opcional)'), { target: { value: '2027-01-31' } });
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));

        expect(props.onSubmit).not.toHaveBeenCalled();
        expect(screen.getByRole('status')).toHaveTextContent(/Se aplicará 10 % de descuento hasta el .*2027.* a 3 artículos\./);

        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));

        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'selected', percent: 10, endsOn: '2027-01-31' });
    });

    it('sends the filter scope when that is chosen, and the confirmation names the filter and the count', () => {
        const { props } = setup();

        fireEvent.click(screen.getByLabelText('Todos los 100 artículos del filtro actual'));
        typePercent('15');
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));

        expect(screen.getByRole('status')).toHaveTextContent('Se aplicará 15 % de descuento a 100 artículos.');
        expect(screen.getByRole('status')).toHaveTextContent('Filtro: categoría Medicamentos.');

        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));
        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'filtered', percent: 15, endsOn: null });
    });

    it.each(['', '0', '100', '150'])('refuses a percentage of "%s" without asking anything', (value) => {
        setup();

        if (value !== '') typePercent(value);
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));

        expect(screen.getByText('Escribe un descuento mayor que 0 y menor que 100.')).toBeInTheDocument();
        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('takes the promotion off after confirming, without a percentage or a date', () => {
        const { props } = setup();

        typePercent('10');
        fireEvent.click(screen.getByRole('button', { name: 'Quitar descuento' }));

        expect(screen.getByRole('status')).toHaveTextContent('Se quitará el descuento de 3 artículos.');
        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));

        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'selected', percent: null, endsOn: null });
    });

    it('goes back from the confirmation without sending anything', () => {
        const { props } = setup();

        typePercent('10');
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));
        fireEvent.click(screen.getByRole('button', { name: 'Volver' }));

        expect(screen.getByLabelText('Descuento (%)')).toHaveValue(10);
        expect(props.onSubmit).not.toHaveBeenCalled();
    });

    it('disables both actions when there is nothing to change', () => {
        setup({ selectedCount: 0, filteredTotal: 0 });

        expect(screen.getByRole('button', { name: 'Aplicar descuento' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Quitar descuento' })).toBeDisabled();
    });

    it('starts clean every time it opens', () => {
        const { props, rerender } = setup();

        typePercent('10');
        rerender(<BulkDiscountDialog {...props} open={false} />);
        rerender(<BulkDiscountDialog {...props} open />);

        expect(screen.getByLabelText('Descuento (%)')).toHaveValue(null);
    });

    it('shows Aplicando… and blocks Volver while sending', () => {
        const { props, rerender } = setup();

        typePercent('10');
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));
        rerender(<BulkDiscountDialog {...props} busy />);

        expect(screen.getByRole('button', { name: 'Aplicando…' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Volver' })).toBeDisabled();
    });
});

describe('BulkDiscountDialog: commission', () => {
    it('speaks of commission, has no last day and keeps the scope choice', () => {
        setup({ kind: 'commission' });

        expect(screen.getByText('Comisión a varios productos')).toBeInTheDocument();
        expect(screen.getByLabelText('Comisión (%)')).toBeInTheDocument();
        expect(screen.queryByLabelText('Descuento hasta (opcional)')).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Aplicar comisión' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Quitar comisión' })).toBeInTheDocument();
        expect(screen.getByLabelText('Todos los 100 artículos del filtro actual')).toBeInTheDocument();
    });

    it('asks before applying and sends the percentage without a date', () => {
        const { props } = setup({ kind: 'commission' });

        fireEvent.click(screen.getByLabelText('Todos los 100 artículos del filtro actual'));
        fireEvent.change(screen.getByLabelText('Comisión (%)'), { target: { value: '10' } });
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar comisión' }));

        expect(props.onSubmit).not.toHaveBeenCalled();
        expect(screen.getByRole('status')).toHaveTextContent('Se pondrá 10 % de comisión a 100 artículos.');
        expect(screen.getByRole('status')).toHaveTextContent('Filtro: categoría Medicamentos.');

        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));
        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'filtered', percent: 10, endsOn: null });
    });

    it('takes the commission off after confirming', () => {
        const { props } = setup({ kind: 'commission' });

        fireEvent.click(screen.getByRole('button', { name: 'Quitar comisión' }));

        expect(screen.getByRole('status')).toHaveTextContent('Se quitará la comisión de 3 artículos.');
        fireEvent.click(screen.getByRole('button', { name: 'Confirmar' }));
        expect(props.onSubmit).toHaveBeenCalledWith({ scope: 'selected', percent: null, endsOn: null });
    });

    it('accepts 100 % (a discount cannot) and refuses 0, nothing and more than 100', () => {
        const { props } = setup({ kind: 'commission' });
        const apply = () => fireEvent.click(screen.getByRole('button', { name: 'Aplicar comisión' }));

        fireEvent.change(screen.getByLabelText('Comisión (%)'), { target: { value: '100' } });
        apply();
        expect(screen.getByRole('status')).toHaveTextContent('Se pondrá 100 % de comisión');
        fireEvent.click(screen.getByRole('button', { name: 'Volver' }));

        for (const value of ['0', '', '150']) {
            fireEvent.change(screen.getByLabelText('Comisión (%)'), { target: { value } });
            apply();
            expect(screen.getByText('Escribe una comisión mayor que 0 y hasta 100.')).toBeInTheDocument();
            expect(screen.queryByRole('status')).not.toBeInTheDocument();
        }
        expect(props.onSubmit).not.toHaveBeenCalled();
    });

    it('does not change the discount dialog: 100 is still refused there', () => {
        setup();

        fireEvent.change(screen.getByLabelText('Descuento (%)'), { target: { value: '100' } });
        fireEvent.click(screen.getByRole('button', { name: 'Aplicar descuento' }));

        expect(screen.getByText('Escribe un descuento mayor que 0 y menor que 100.')).toBeInTheDocument();
    });
});

describe('describeFilters', () => {
    const categories = [{ id: 2, name: 'Medicamentos' }];
    const branches = [{ id: 7, name: 'Norte' }];

    it('says there is no filter when none is active', () => {
        expect(describeFilters({}, categories, branches)).toBe('sin filtros (todo el catálogo)');
        expect(describeFilters({ category: 'all', branch: 'all', type: 'all', status: 'all', search: '' }, categories, branches)).toBe(
            'sin filtros (todo el catálogo)',
        );
    });

    it('names every active filter', () => {
        expect(describeFilters({ search: 'ibu', category: '2', branch: '7', type: 'servicio', status: '0' }, categories, branches)).toBe(
            'búsqueda «ibu» · categoría Medicamentos · sucursal Norte · solo servicios · solo inactivos',
        );
        expect(describeFilters({ type: 'producto', status: '1' }, categories, branches)).toBe('solo productos · solo activos');
    });

    it('falls back to the raw value when the category is not in the list', () => {
        expect(describeFilters({ category: '99' }, categories, branches)).toBe('categoría 99');
    });
});

describe('BulkDiscountDialog: layout on narrow screens', () => {
    it('keeps long product names from widening the dialog', () => {
        setup();

        const dialog = screen.getByRole('dialog');
        expect(dialog.className).toContain('grid-cols-[minmax(0,1fr)]');
        expect(dialog.className).toContain('overflow-x-hidden');
    });
});
