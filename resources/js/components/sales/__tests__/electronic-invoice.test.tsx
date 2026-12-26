import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ElectronicInvoiceNotice, type ElectronicInvoice } from '../electronic-invoice';

vi.mock('@inertiajs/react', () => ({ router: { post: vi.fn() } }));

const base: ElectronicInvoice = {
    id: null,
    public_url: null,
    client_email: null,
    can_issue: true,
    status: null,
    number: null,
    document_key: null,
    qr_url: null,
    validated_at: null,
    error: null,
};

const setup = (invoice: Partial<ElectronicInvoice>) => render(<ElectronicInvoiceNotice saleId={42} invoice={{ ...base, ...invoice }} />);

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal(
        'route',
        (name: string, params: number | Record<string, number>) =>
            `/${name}/${typeof params === 'number' ? params : Object.values(params).join('/')}`,
    );
});

describe('ElectronicInvoiceNotice', () => {
    it('asks only for document, name and e-mail before issuing, and sends them to the server', () => {
        setup({ customer: { identification_type: '', identification: '', name: '', email: 'ana@cliente.test' } });

        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura electrónica' }));
        expect(router.post).not.toHaveBeenCalled();
        expect(screen.getByText(/déjalos vacíos y se factura a consumidor final/)).toBeInTheDocument();
        expect(screen.getByLabelText('Correo')).toHaveValue('ana@cliente.test');
        expect(screen.queryByLabelText(/dirección|municipio/i)).toBeNull();

        fireEvent.change(screen.getByLabelText('Tipo de documento'), { target: { value: '31' } });
        fireEvent.change(screen.getByLabelText('Número de documento'), { target: { value: '900123456-8' } });
        fireEvent.change(screen.getByLabelText('Nombre o razón social'), { target: { value: 'Aliada SAS' } });
        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura' }));

        expect(router.post).toHaveBeenCalledWith(
            '/einvoicing.sales.store/42',
            { customer: { identification_type: '31', identification: '900123456-8', name: 'Aliada SAS', email: 'ana@cliente.test' } },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('lets the counter issue to consumidor final with nothing written', () => {
        setup({});

        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura electrónica' }));
        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura' }));

        expect(router.post).toHaveBeenCalledWith(
            '/einvoicing.sales.store/42',
            { customer: { identification_type: '13', identification: '', name: '', email: '' } },
            expect.anything(),
        );
    });

    it('shows what the server did not accept next to the field and keeps the form open', () => {
        vi.mocked(router.post).mockImplementation(((_url: string, _data: unknown, options: { onError?: (e: Record<string, string>) => void }) => {
            options.onError?.({ 'customer.name': 'Escribe el nombre o la razón social del cliente.' });
        }) as never);
        setup({});

        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura electrónica' }));
        fireEvent.change(screen.getByLabelText('Número de documento'), { target: { value: '1020304050' } });
        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura' }));

        expect(screen.getByText('Escribe el nombre o la razón social del cliente.')).toBeInTheDocument();
        expect(screen.getByLabelText('Nombre o razón social')).toHaveAttribute('aria-invalid', 'true');
    });

    it('takes a number with check digit for a NIT without being told, and never the other way around', () => {
        setup({});
        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura electrónica' }));
        const type = screen.getByLabelText('Tipo de documento');
        const number = screen.getByLabelText('Número de documento');

        fireEvent.change(number, { target: { value: '1020304050' } });
        expect(type).toHaveValue('13');
        fireEvent.change(number, { target: { value: '900.123.456-8' } });
        expect(type).toHaveValue('31');

        fireEvent.change(type, { target: { value: '41' } });
        fireEvent.change(number, { target: { value: '900123456-8' } });
        expect(type).toHaveValue('41');
    });

    it('offers the usual kinds of document first', () => {
        setup({});
        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura electrónica' }));

        const options = Array.from(screen.getByLabelText<HTMLSelectElement>('Tipo de documento').options).map((option) => option.text);
        expect(options.slice(0, 2)).toEqual(['Cédula de ciudadanía', 'NIT']);
    });

    it('drops the error of a field as soon as it is corrected, and only that one', () => {
        vi.mocked(router.post).mockImplementation(((_url: string, _data: unknown, options: { onError?: (e: Record<string, string>) => void }) => {
            options.onError?.({ 'customer.name': 'Escribe el nombre o la razón social del cliente.', 'customer.email': 'El correo no es válido.' });
        }) as never);
        setup({});
        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura electrónica' }));
        fireEvent.click(screen.getByRole('button', { name: 'Emitir factura' }));
        expect(screen.getAllByRole('alert')).toHaveLength(2);

        fireEvent.change(screen.getByLabelText('Nombre o razón social'), { target: { value: 'Ana' } });

        expect(screen.getByRole('alert')).toHaveTextContent('El correo no es válido.');
    });

    it('retries a waiting invoice straight away, because it already knows who it is for', () => {
        setup({ status: 'queued', error: 'Factus no pudo atender la solicitud.' });

        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));

        expect(router.post).toHaveBeenCalledWith('/einvoicing.sales.store/42', {}, expect.objectContaining({ preserveScroll: true }));
    });

    it('shows nothing to someone who cannot issue it when there is no invoice', () => {
        setup({ can_issue: false });

        expect(screen.queryByRole('region')).toBeNull();
    });

    it('shows the validated invoice with its number and a link to the DIAN, and no button', () => {
        setup({
            status: 'validated',
            number: 'SETP990049710',
            document_key: 'a'.repeat(96),
            qr_url: 'https://dian.test/qr?documentkey=abc',
            validated_at: '2026-12-22T10:00:00-05:00',
        });

        expect(screen.getByText(/SETP990049710 validada por la DIAN/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Consultar en la DIAN' })).toHaveAttribute('href', 'https://dian.test/qr?documentkey=abc');
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('explains a rejection with the reason and lets the business try again', () => {
        setup({ status: 'rejected', error: 'Regla FAK24: el NIT del adquirente no es válido.' });

        expect(screen.getByText('La factura electrónica no pasó')).toBeInTheDocument();
        expect(screen.getByText(/FAK24/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(screen.getByRole('button', { name: 'Emitir factura' })).toBeInTheDocument();
    });

    it('says a waiting invoice is pending, not rejected', () => {
        setup({ status: 'queued', error: 'Factus no pudo atender la solicitud.' });

        expect(screen.getByText('La factura electrónica quedó pendiente')).toBeInTheDocument();
        expect(screen.queryByText('La factura electrónica no pasó')).toBeNull();
    });

    it('hides the retry button from someone who cannot issue it', () => {
        setup({ status: 'rejected', can_issue: false, error: 'x' });

        expect(screen.queryByRole('button')).toBeNull();
    });

    describe('a business that invoices by itself', () => {
        it('says the sale will be invoiced in a few minutes and still lets it be issued now', () => {
            setup({ automatic: true });

            expect(screen.getByText('Esta venta se facturará sola en unos minutos')).toBeInTheDocument();
            fireEvent.click(screen.getByRole('button', { name: 'Emitir ahora' }));
            expect(screen.getByRole('button', { name: 'Emitir factura' })).toBeInTheDocument();
        });

        it('keeps the usual wording for a business that invoices on request', () => {
            setup({ automatic: false });

            expect(screen.getByText('Esta venta no tiene factura electrónica')).toBeInTheDocument();
        });
    });

    describe('the files of a validated invoice', () => {
        it('offers the PDF, the XML, the e-mail and the link, with the e-mail of the client already written', () => {
            setup({
                status: 'validated',
                id: 5,
                number: 'SETP1',
                document_key: 'a'.repeat(96),
                public_url: 'https://factus.test/d/1',
                client_email: 'ana@cliente.test',
            });

            expect(screen.getByRole('link', { name: 'PDF' })).toHaveAttribute('href', '/einvoicing.documents.pdf/5');
            expect(screen.getByRole('link', { name: 'XML' })).toHaveAttribute('href', '/einvoicing.documents.xml/5');
            expect(screen.getByRole('button', { name: 'Enviar por correo' })).toBeInTheDocument();
            expect(screen.getByRole('button', { name: 'Copiar enlace' })).toBeInTheDocument();
        });

        it('does not offer them for what is not validated', () => {
            setup({ status: 'rejected', id: 5, error: 'x' });

            expect(screen.queryByRole('link', { name: 'PDF' })).toBeNull();
            expect(screen.queryByRole('button', { name: 'Enviar por correo' })).toBeNull();
        });

        it('offers them for each validated credit note too', () => {
            setup({
                status: 'validated',
                id: 5,
                number: 'SETP1',
                document_key: 'a'.repeat(96),
                credit_notes: [
                    {
                        id: 70,
                        public_url: null,
                        sale_return_id: 7,
                        status: 'validated',
                        number: 'CRTE1',
                        document_key: null,
                        qr_url: null,
                        error: null,
                        can_issue: false,
                    },
                ],
            });

            expect(screen.getAllByRole('link', { name: 'PDF' })).toHaveLength(2);
            expect(document.querySelector('a[href="/einvoicing.documents.pdf/70"]')).not.toBeNull();
        });
    });

    describe('credit notes of the returns', () => {
        const validatedBill = { status: 'validated' as const, number: 'SETP1', document_key: 'a'.repeat(96), qr_url: null, validated_at: null };

        it('lists each return with its note and asks again only for those that need it', () => {
            setup({
                ...validatedBill,
                credit_notes: [
                    {
                        id: 70,
                        public_url: null,
                        sale_return_id: 7,
                        status: 'validated',
                        number: 'CRTE2114',
                        document_key: null,
                        qr_url: null,
                        error: null,
                        can_issue: false,
                    },
                    {
                        id: null,
                        public_url: null,
                        sale_return_id: 9,
                        status: 'rejected',
                        number: null,
                        document_key: null,
                        qr_url: null,
                        error: 'Regla CAD04',
                        can_issue: true,
                    },
                    {
                        id: null,
                        public_url: null,
                        sale_return_id: 11,
                        status: null,
                        number: null,
                        document_key: null,
                        qr_url: null,
                        error: null,
                        can_issue: true,
                    },
                ],
            });

            expect(screen.getByText(/nota crédito CRTE2114 validada por la DIAN/)).toBeInTheDocument();
            expect(screen.getByText(/la nota crédito no pasó/)).toBeInTheDocument();
            expect(screen.getByText('Regla CAD04')).toBeInTheDocument();
            expect(screen.getByText(/sin nota crédito electrónica/)).toBeInTheDocument();
            expect(screen.getAllByRole('button', { name: /Reintentar|Emitir/ })).toHaveLength(2);

            fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
            expect(router.post).toHaveBeenCalledWith('/einvoicing.returns.store/42/9', {}, expect.objectContaining({ preserveScroll: true }));
        });

        it('shows nothing extra when the sale has no returns', () => {
            setup({ ...validatedBill, credit_notes: [] });

            expect(screen.queryByRole('list')).toBeNull();
        });
    });
});
