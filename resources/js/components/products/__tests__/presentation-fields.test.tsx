import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { emptyPresentations, PresentationFields, unitPriceFor, type PresentationRow } from '../presentation-fields';

const rows: PresentationRow[] = [
    { id: 3, name: 'Caja x30', units: 30, barcode: '7701' },
    { id: null, name: 'Blíster x10', units: 10, barcode: '' },
];

function renderFields(overrides: Partial<Parameters<typeof PresentationFields>[0]> = {}) {
    const handlers = { onChange: vi.fn(), onUseUnitPrice: vi.fn() };
    render(<PresentationFields rows={rows} errors={{}} rounding={null} {...handlers} {...overrides} />);
    return handlers;
}

describe('unitPriceFor', () => {
    it.each([
        [45000, 30, null, 1500],
        [50000, 30, null, 1667],
        [50000, 30, 50, 1700],
        [50000, 30, 100, 1700],
        [45000, 30, 100, 1500],
        [0, 30, 50, 0],
        [45000, 0, null, 0],
    ])('%i for %i units with rounding %s is %i, never less than the box', (box, units, rounding, expected) => {
        expect(unitPriceFor(box, units, rounding)).toBe(expected);
        if (expected > 0) expect(expected * units).toBeGreaterThanOrEqual(box);
    });
});

describe('PresentationFields', () => {
    it('maps saved presentations to editable rows and always syncs', () => {
        expect(emptyPresentations([{ id: 3, name: 'Caja x30', units: 30, barcode: null }])).toEqual({
            presentations: [{ id: 3, name: 'Caja x30', units: 30, barcode: '' }],
            sync_presentations: true,
        });
    });

    it('adds and removes presentations', () => {
        const { onChange } = renderFields();

        fireEvent.click(screen.getByRole('button', { name: 'Agregar presentación' }));
        expect(onChange).toHaveBeenLastCalledWith([...rows, { id: null, name: '', units: '', barcode: '' }]);

        fireEvent.click(screen.getByRole('button', { name: 'Quitar Caja x30' }));
        expect(onChange).toHaveBeenLastCalledWith([rows[1]]);
    });

    it('derives the unit price from the price of the chosen presentation with the business rounding', () => {
        const { onUseUnitPrice } = renderFields({ rounding: 50 });

        fireEvent.change(screen.getByLabelText('Precio de la presentación'), { target: { value: '50000' } });
        fireEvent.click(screen.getByRole('button', { name: /Usar .*1\.700 por unidad/ }));

        expect(onUseUnitPrice).toHaveBeenCalledWith(1700);
        expect(screen.getByText(/múltiplos de \$\s?50/)).toBeInTheDocument();
    });

    it('shows the server errors of each row', () => {
        renderFields({ errors: { 'presentations.1.barcode': 'Ese código de barras ya lo usa otro producto o presentación.' } });

        expect(screen.getByRole('alert')).toHaveTextContent('Ese código de barras ya lo usa otro producto o presentación.');
    });

    it('hides the price helper until a presentation has units', () => {
        renderFields({ rows: [{ id: null, name: '', units: '', barcode: '' }] });

        expect(screen.queryByText('Calcular el precio por unidad')).not.toBeInTheDocument();
    });
});
