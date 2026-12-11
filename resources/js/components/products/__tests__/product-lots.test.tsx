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

    it('groups lots that expire on the same day under one timeline marker', () => {
        render(
            <ProductLotsSection
                lots={{
                    items: [
                        lot({ id: 1, batch_number: 'A1', band: 'red', days: 30, action: { type: 'sell_first', deadline: null } }),
                        lot({ id: 2, batch_number: 'A2', band: 'expired', days: 30, action: { type: 'withdraw', deadline: null } }),
                        lot({ id: 3, batch_number: 'B1', band: 'green', days: 300, action: { type: 'none', deadline: null } }),
                    ],
                    unassigned: 0,
                }}
                today="2026-12-11"
            />,
        );

        expect(screen.getByText('▲ A1, A2')).toHaveClass('text-zinc-800');
        expect(screen.getByText('▲ B1')).toBeInTheDocument();
    });
});
