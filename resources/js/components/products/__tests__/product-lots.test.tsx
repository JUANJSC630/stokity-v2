import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { ProductLotsSection } from '../product-lots';

const lot = (overrides = {}) => ({
    id: 1,
    batch_number: 'A45',
    expires_at: '2027-03-01',
    quantity_received: 20,
    quantity_remaining: 12,
    supplier: 'Drogas La Rebaja',
    received_at: '2026-12-01T10:00:00Z',
    ...overrides,
});

describe('ProductLotsSection', () => {
    it('lists each lot with what is left and the units without a lot', () => {
        render(<ProductLotsSection lots={{ items: [lot()], unassigned: 3 }} today="2026-12-10" />);

        expect(screen.getByText('A45')).toBeInTheDocument();
        expect(screen.getByText('12')).toBeInTheDocument();
        expect(screen.getByText('Drogas La Rebaja')).toBeInTheDocument();
        expect(screen.getByText('3')).toBeInTheDocument();
        expect(screen.queryByText('Vencido')).not.toBeInTheDocument();
    });

    it('marks an expired lot and a lot without a date', () => {
        render(
            <ProductLotsSection
                lots={{ items: [lot({ id: 1, expires_at: '2026-11-30' }), lot({ id: 2, batch_number: 'T9', expires_at: null })], unassigned: 0 }}
                today="2026-12-10"
            />,
        );

        expect(screen.getByText('Vencido')).toBeInTheDocument();
        expect(screen.getByText('Sin fecha')).toBeInTheDocument();
    });

    it('explains how to register lots when there are none', () => {
        render(<ProductLotsSection lots={{ items: [], unassigned: 8 }} />);

        expect(screen.getByText(/Sin lotes registrados/)).toBeInTheDocument();
    });
});
