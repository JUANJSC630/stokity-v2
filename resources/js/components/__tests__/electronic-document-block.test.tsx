import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { ElectronicDocumentBlock } from '../electronic-document-block';
import SaleReturnTicket from '../SaleReturnTicket';
import SaleTicket from '../SaleTicket';

const document = {
    number: 'SETP990049710',
    document_key: 'ab12'.repeat(24),
    qr_url: 'https://catalogo-vpfe.dian.gov.co/document/searchqr?documentkey=abc',
};

const sale = {
    code: 'V-000123',
    created_at: '2026-12-22T10:00:00-05:00',
    saleProducts: [{ id: 1, quantity: 2, price: 4500, subtotal: 9000, product: { name: 'Acetaminofén 500 mg' } }],
    net: 9000,
    tax: 0,
    total: 9000,
    payment_method: 'cash',
};

const saleReturn = {
    id: 3,
    created_at: '2026-12-22T11:00:00-05:00',
    products: [{ id: 1, name: 'Acetaminofén 500 mg', price: 4500, quantity: 1, refund: 4500 }],
};

describe('ElectronicDocumentBlock', () => {
    it('shows what the document is, its number, the issuer NIT, the key and the DIAN QR', () => {
        render(<ElectronicDocumentBlock title="FACTURA ELECTRÓNICA DE VENTA" keyLabel="CUFE" document={document} nit="1113656855-7" />);

        expect(screen.getByText('FACTURA ELECTRÓNICA DE VENTA')).toBeInTheDocument();
        expect(screen.getByText('No. SETP990049710')).toBeInTheDocument();
        expect(screen.getByText('NIT 1113656855-7')).toBeInTheDocument();
        expect(screen.getByText('Validada por la DIAN')).toBeInTheDocument();
        expect(screen.getByText('CUFE:')).toBeInTheDocument();
        expect(screen.getByText(document.document_key)).toBeInTheDocument();
        expect(screen.getByTestId('electronic-document').querySelector('svg')).not.toBeNull();
    });

    it('leaves the QR out when there is no link', () => {
        render(<ElectronicDocumentBlock title="NOTA CRÉDITO ELECTRÓNICA" keyLabel="CUDE" document={{ ...document, qr_url: null }} />);

        expect(screen.getByTestId('electronic-document').querySelector('svg')).toBeNull();
        expect(screen.getByText('CUDE:')).toBeInTheDocument();
    });
});

describe('tickets', () => {
    it('name who the invoice was made out to, not the client of the sale', () => {
        const buyer = { name: 'Aliada SAS', identification: '900123456-8' };
        const client = { name: 'Cliente Mostrador' };
        const { unmount } = render(<SaleTicket sale={{ ...sale, client }} electronicInvoice={{ ...document, buyer }} />);

        expect(screen.getByText('Aliada SAS')).toBeInTheDocument();
        expect(screen.getByText('900123456-8')).toBeInTheDocument();
        expect(screen.queryByText('Cliente Mostrador')).not.toBeInTheDocument();
        unmount();

        render(<SaleTicket sale={{ ...sale, client }} electronicInvoice={document} />);
        expect(screen.getByText('Cliente Mostrador')).toBeInTheDocument();
    });

    it('adds the electronic invoice to the sale ticket only when it is given', () => {
        const { rerender } = render(<SaleTicket sale={sale} businessName="Farmacia Piloto" businessNit="1113656855-7" />);
        expect(screen.queryByTestId('electronic-document')).toBeNull();

        rerender(<SaleTicket sale={sale} businessName="Farmacia Piloto" businessNit="1113656855-7" electronicInvoice={document} />);

        expect(screen.getByText('FACTURA ELECTRÓNICA DE VENTA')).toBeInTheDocument();
        expect(screen.getByText('CUFE:')).toBeInTheDocument();
    });

    it('adds the electronic credit note to the return ticket only when it is given', () => {
        const props = { saleReturn, sale: { code: 'V-000123' }, businessName: 'Farmacia Piloto', businessNit: '1113656855-7' };
        const { rerender } = render(<SaleReturnTicket {...props} />);
        expect(screen.queryByTestId('electronic-document')).toBeNull();

        rerender(<SaleReturnTicket {...props} electronicCreditNote={{ ...document, number: 'CRTE2114' }} />);

        expect(screen.getByText('NOTA CRÉDITO ELECTRÓNICA')).toBeInTheDocument();
        expect(screen.getByText('No. CRTE2114')).toBeInTheDocument();
        expect(screen.getByText('CUDE:')).toBeInTheDocument();
    });
});
