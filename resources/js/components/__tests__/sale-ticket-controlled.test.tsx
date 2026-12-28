import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import SaleTicket from '../SaleTicket';

const entry = {
    prescription_number: 'RX-2026-001',
    lots: [
        { batch_number: 'L-1', expires_at: '2027-01-28', quantity: 3 },
        { batch_number: 'L-2', expires_at: '2027-12-28', quantity: 2 },
    ],
};

const base = {
    code: 'V-000123',
    created_at: '2026-12-28T10:00:00-05:00',
    saleProducts: [
        { id: 1, quantity: 5, price: 1000, subtotal: 5000, product: { name: 'Tramadol 50 mg' }, dispensing: entry },
        { id: 2, quantity: 1, price: 1000, subtotal: 1000, product: { name: 'Crema dental' }, dispensing: null },
    ],
    net: 6000,
    tax: 0,
    total: 6000,
    payment_method: 'cash',
};

const config = (width: 58 | 80) => ({
    paper_width: width,
    header_size: 'normal' as const,
    show_logo: false,
    show_nit: true,
    show_address: true,
    show_phone: true,
    show_seller: true,
    show_branch: true,
    show_tax: true,
    footer_line1: '',
    footer_line2: '',
    sale_code_graphic: 'none' as const,
});

describe('SaleTicket of a controlled product', () => {
    it('prints the prescription number and each lot under the product, as the thermal ticket does', () => {
        render(<SaleTicket sale={base} />);

        expect(screen.getByText('Fórmula: RX-2026-001')).toBeInTheDocument();
        expect(screen.getByText('Lote: L-1 x3 vence 28/01/27')).toBeInTheDocument();
        expect(screen.getByText('Lote: L-2 x2 vence 28/12/27')).toBeInTheDocument();
        expect(screen.getByText('Tramadol 50 mg').parentElement?.nextElementSibling).toHaveTextContent('Fórmula: RX-2026-001');
    });

    it('adds nothing under a product that is not controlled', () => {
        render(<SaleTicket sale={base} />);

        const row = screen.getByText('Crema dental').parentElement;
        expect(row?.nextElementSibling).not.toHaveTextContent(/Fórmula|Lote/);
        expect(screen.getAllByText(/^Fórmula:/)).toHaveLength(1);
    });

    it.each([
        [58, 32],
        [80, 48],
    ] as const)('keeps every line of the usual case inside the %i mm paper (%i characters)', (width, chars) => {
        render(<SaleTicket sale={base} ticketConfig={config(width)} />);

        for (const line of [/^Fórmula:/, /^Lote:/]) {
            for (const element of screen.getAllByText(line)) {
                expect((element.textContent ?? '').length + 2).toBeLessThanOrEqual(chars);
            }
        }
    });

    it('lets a long number wrap instead of cutting it', () => {
        const long = 'RX-12345678901234567890123456789012345678901234567';
        render(<SaleTicket sale={{ ...base, saleProducts: [{ ...base.saleProducts[0], dispensing: { ...entry, prescription_number: long } }] }} />);

        const line = screen.getByText(`Fórmula: ${long}`);
        expect(line.style.overflowWrap).toBe('anywhere');
        expect(line.style.whiteSpace).not.toBe('nowrap');
    });

    it('prints the prescription alone when the business keeps no lots, and thousands of units with a point', () => {
        render(
            <SaleTicket
                sale={{ ...base, saleProducts: [{ ...base.saleProducts[0], dispensing: { prescription_number: 'RX-9', lots: [{ batch_number: 'G', expires_at: null, quantity: 1200 }] } }] }}
            />,
        );

        expect(screen.getByText('Fórmula: RX-9')).toBeInTheDocument();
        expect(screen.getByText('Lote: G x1.200')).toBeInTheDocument();
    });

    it('prints nothing about the register on a sale without the data', () => {
        render(<SaleTicket sale={{ ...base, saleProducts: [{ id: 1, quantity: 1, price: 1000, product: { name: 'Crema dental' } }] }} />);

        expect(screen.queryByText(/Fórmula|Lote/)).toBeNull();
    });
});
