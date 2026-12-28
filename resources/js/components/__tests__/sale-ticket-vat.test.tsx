import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import SaleReturnTicket from '../SaleReturnTicket';
import SaleTicket from '../SaleTicket';

const sale = {
    code: 'V-000124',
    created_at: '2026-12-28T10:00:00-05:00',
    saleProducts: [{ id: 1, quantity: 2, price: 54000, subtotal: 90756.3, product: { name: 'Aretes dorados' } }],
    net: 90756.3,
    tax: 17243.7,
    total: 108000,
    payment_method: 'cash',
};

const text = (value: string) => value.replace(/\s/g, ' ');

describe('the ticket of a sale made with the IVA included', () => {
    it('prints the line for what it cost and names the base and the IVA inside the price', () => {
        render(<SaleTicket sale={{ ...sale, prices_include_vat: true }} />);

        expect(screen.getAllByText('$108.000').length).toBeGreaterThanOrEqual(2);
        expect(screen.queryByText('$90.756')).toBeInTheDocument();
        expect(screen.getByText('Base sin IVA:')).toBeInTheDocument();
        expect(screen.getByText('IVA incluido:')).toBeInTheDocument();
        expect(screen.queryByText('Subtotal:')).not.toBeInTheDocument();
        expect(screen.queryByText('Impuesto:')).not.toBeInTheDocument();
    });

    it('prints no base without the IVA when the business does not show the tax', () => {
        render(<SaleTicket sale={{ ...sale, prices_include_vat: true }} ticketConfig={{ show_tax: false } as never} />);

        expect(screen.queryByText('Base sin IVA:')).not.toBeInTheDocument();
        expect(screen.queryByText('IVA incluido:')).not.toBeInTheDocument();
    });
});

describe('the ticket of a discounted sale made with the IVA included', () => {
    const discounted = {
        ...sale,
        saleProducts: [
            { id: 1, quantity: 1, price: 11900, subtotal: 10000, product: { name: 'Aretes dorados' } },
            { id: 2, quantity: 2, price: 5000, subtotal: 10000, product: { name: 'Pulsera' } },
        ],
        net: 20000,
        tax: 1613.45,
        discount_type: 'fixed',
        discount_value: 1000,
        discount_amount: 840.34,
        total: 20900,
        prices_include_vat: true,
    };

    it('prints the lines for what they cost, then the saving, the base and the IVA that make up the total', () => {
        render(<SaleTicket sale={discounted} />);

        expect(screen.getAllByText('$11.900').length).toBeGreaterThan(0);
        expect(screen.getAllByText('$10.000').length).toBeGreaterThan(0);
        expect(screen.getByText('- $1.000')).toBeInTheDocument();
        expect(screen.getByText('Base sin IVA:').nextSibling).toHaveTextContent('$19.287');
        expect(screen.getByText('IVA incluido:').nextSibling).toHaveTextContent('$1.613');
        expect(screen.getAllByText('$20.900').length).toBeGreaterThan(0);
    });

    it('lets the lines and the saving add up to the total when the tax is not shown', () => {
        render(<SaleTicket sale={discounted} ticketConfig={{ show_tax: false } as never} />);

        expect(screen.getByText('- $1.000')).toBeInTheDocument();
        expect(screen.queryByText('Base sin IVA:')).not.toBeInTheDocument();
        expect(screen.queryByText('IVA incluido:')).not.toBeInTheDocument();
    });
});

describe('the ticket of a sale made with the IVA on top', () => {
    it('keeps Subtotal and Impuesto and the subtotal of the line', () => {
        render(
            <SaleTicket sale={{ ...sale, net: 90000, tax: 17100, total: 107100, saleProducts: [{ ...sale.saleProducts[0], subtotal: 90000 }] }} />,
        );

        expect(screen.getByText('Subtotal:')).toBeInTheDocument();
        expect(screen.getByText('Impuesto:')).toBeInTheDocument();
        expect(screen.queryByText('Base sin IVA:')).not.toBeInTheDocument();
        expect(text(screen.getAllByText('$90.000')[0].textContent ?? '')).toBe('$90.000');
    });
});

describe('the ticket of the return of an old line without its refund', () => {
    const saleReturn = {
        id: 3,
        created_at: '2026-12-28T11:00:00-05:00',
        products: [{ id: 1, name: 'Aretes dorados', price: 54000, quantity: 1, tax: 19 }],
    };

    it('adds the IVA to the price only when the prices did not carry it', () => {
        const { unmount } = render(<SaleReturnTicket sale={{ code: 'V-1' }} saleReturn={saleReturn as never} />);
        expect(screen.getAllByText('$64.260').length).toBeGreaterThan(0);
        unmount();

        render(<SaleReturnTicket sale={{ code: 'V-1', prices_include_vat: true }} saleReturn={saleReturn as never} />);
        expect(screen.getAllByText('$54.000').length).toBeGreaterThan(0);
        expect(screen.queryByText('$64.260')).not.toBeInTheDocument();
    });
});
