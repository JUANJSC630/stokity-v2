import type { CreditStatement } from '@/types';
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import SaleTicket from '../SaleTicket';

const base = {
    code: 'V-000123',
    created_at: '2026-12-28T10:00:00-05:00',
    saleProducts: [{ id: 1, quantity: 2, price: 27000, subtotal: 54000, product: { name: 'Textil Colombiano' } }],
    net: 54000,
    tax: 0,
    total: 54000,
    payment_method: 'credito',
};

const credit: CreditStatement = {
    code: 'CR-01-00001',
    status: 'active',
    total: 54000,
    paid: 9000,
    balance: 45000,
    due_date: '2027-01-15',
    payments: [
        { id: 1, amount: 5000, method: 'cash', date: '2026-12-28' },
        { id: 2, amount: 4000, method: 'nequi', date: '2026-12-29' },
    ],
};

describe('SaleTicket of a sale made on credit', () => {
    it('prints each abono, what was paid, the balance and the agreed date', () => {
        render(<SaleTicket sale={{ ...base, credit }} />);

        expect(screen.getByText('Crédito CR-01-00001')).toBeInTheDocument();
        expect(screen.getByText('28/12/26 Efectivo').nextSibling).toHaveTextContent('$5.000');
        expect(screen.getByText('29/12/26 Nequi').nextSibling).toHaveTextContent('$4.000');
        expect(screen.getByText('Abonado:').nextSibling).toHaveTextContent('$9.000');
        expect(screen.getByText('Saldo:').nextSibling).toHaveTextContent('$45.000');
        expect(screen.getByText('Fecha límite:').nextSibling).toHaveTextContent('15/01/2027');
        expect(screen.queryByText('Total crédito:')).toBeNull();
    });

    it('lists the last six abonos and counts the earlier ones', () => {
        const payments = Array.from({ length: 8 }, (_, index) => ({ id: index + 1, amount: 1000 * (index + 1), method: 'cash', date: '2026-12-28' }));
        render(<SaleTicket sale={{ ...base, credit: { ...credit, payments } }} />);

        expect(screen.getByText('Anteriores (2):').nextSibling).toHaveTextContent('$3.000');
        expect(screen.getAllByText('28/12/26 Efectivo')).toHaveLength(6);
    });

    it('says the credit total when it differs from the sale, and drops the date once paid or cancelled', () => {
        render(<SaleTicket sale={{ ...base, total: 64260, credit: { ...credit, balance: 0, paid: 54000 } }} />);

        expect(screen.getByText('Total crédito:').nextSibling).toHaveTextContent('$54.000');
        expect(screen.queryByText('Fecha límite:')).toBeNull();
    });

    it('says when the credit was cancelled', () => {
        render(<SaleTicket sale={{ ...base, credit: { ...credit, status: 'cancelled' } }} />);

        expect(screen.getByText('Crédito cancelado')).toBeInTheDocument();
        expect(screen.queryByText('Fecha límite:')).toBeNull();
    });

    it('prints nothing about credit on an ordinary sale', () => {
        render(<SaleTicket sale={{ ...base, payment_method: 'cash' }} />);

        expect(screen.queryByText('Abonado:')).toBeNull();
        expect(screen.queryByText('Saldo:')).toBeNull();
    });
});
