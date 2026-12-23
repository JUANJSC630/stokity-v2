import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { VatTreatmentField } from '../product-fields';

describe('VatTreatmentField', () => {
    it('offers what the business decided, excluded or exempt, for a product at 0 %', () => {
        const onChange = vi.fn();
        render(<VatTreatmentField value="" tax={0} onChange={onChange} />);

        const select = screen.getByLabelText('IVA 0: cómo se factura') as HTMLSelectElement;
        expect(select.value).toBe('');
        expect(screen.getByRole('option', { name: 'Como lo decidió el negocio' })).toBeInTheDocument();

        fireEvent.change(select, { target: { value: 'exempt' } });
        expect(onChange).toHaveBeenCalledWith('exempt');
        fireEvent.change(select, { target: { value: 'excluded' } });
        expect(onChange).toHaveBeenLastCalledWith('excluded');
    });

    it('shows a saved choice and the message of the server', () => {
        render(<VatTreatmentField value="excluded" tax={0} onChange={vi.fn()} error="Elige una opción de la lista." />);

        expect((screen.getByLabelText('IVA 0: cómo se factura') as HTMLSelectElement).value).toBe('excluded');
        expect(screen.getByText('Elige una opción de la lista.')).toBeInTheDocument();
    });

    it('has nothing to choose for a product that pays IVA', () => {
        const { container } = render(<VatTreatmentField value="" tax={19} onChange={vi.fn()} />);

        expect(container).toBeEmptyDOMElement();
    });
});
