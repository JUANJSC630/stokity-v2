import { fireEvent, render, screen } from '@testing-library/react';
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

beforeEach(() => vi.clearAllMocks());

describe('BulkDiscountDialog', () => {
    it('offers the ticked articles and every article of the filter, and says which filter it is', () => {
        setup();

        expect(screen.getByLabelText('Los 3 artículos marcados en la lista')).toBeChecked();
        expect(screen.getByLabelText('Todos los 100 artículos del filtro actual')).not.toBeChecked();
        expect(screen.getByText('Filtro actual: categoría Medicamentos.')).toBeInTheDocument();
    });

    it('starts on the filter when nothing is ticked, and cannot use the ticked option', () => {
        setup({ selectedCount: 0 });

        expect(screen.getByLabelText('Los 0 artículos marcados en la lista')).toBeDisabled();
        expect(screen.getByLabelText('Todos los 100 artículos del filtro actual')).toBeChecked();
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
