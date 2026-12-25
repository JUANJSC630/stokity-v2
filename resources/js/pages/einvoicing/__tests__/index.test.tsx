import { router } from '@inertiajs/react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import Index from '../index';

vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn(), post: vi.fn(), visit: vi.fn() },
    Head: () => null,
    Link: 'a',
    usePage: vi.fn(() => ({ props: { business: { brand_color: '#C4686F' } } })),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));

const doc = (id: number, overrides: Record<string, unknown> = {}) => ({
    id,
    kind: 'bill',
    is_annulment: false,
    status: 'validated',
    number: `SETP99004971${id}`,
    reference_code: `STK-1-S${id}-1`,
    public_url: `https://factus.test/d/${id}`,
    client_email: 'ana@cliente.test',

    total: '48900.00',
    environment: 'sandbox',
    error: null,
    rules: [],
    attempts: 1,
    validated_at: '2026-12-22T10:00:00-05:00',
    created_at: '2026-12-22T09:59:00-05:00',
    buyer: 'Ana Pérez',
    sale: { id: 100 + id, code: `V-00${id}`, client: 'Ana Pérez', deleted: false },
    retry: null,
    ...overrides,
});

const counts = { validated: 1, pending: 1, rejected: 1 };
const empty = { status: '' as const, kind: '' as const, search: '' };

function renderPage(data: ReturnType<typeof doc>[], props: Record<string, unknown> = {}) {
    return render(
        <Index
            documents={{ data: data as never, links: [], current_page: 1, from: 1, to: data.length, total: data.length, last_page: 1 }}
            filters={empty}
            counts={counts}
            can_issue
            {...props}
        />,
    );
}

beforeAll(() => {
    vi.stubGlobal('route', (name: string, params?: number | Record<string, unknown>) => `/${name}${params ? `?${JSON.stringify(params)}` : ''}`);
    vi.stubGlobal(
        'matchMedia',
        vi.fn().mockImplementation((query: string) => ({
            matches: false,
            media: query,
            addEventListener: vi.fn(),
            removeEventListener: vi.fn(),
            addListener: vi.fn(),
            removeListener: vi.fn(),
        })),
    );
});

beforeEach(() => vi.clearAllMocks());

describe('Electronic invoices list: files', () => {
    it('offers the files only for what the DIAN validated', () => {
        renderPage([doc(1), doc(2, { status: 'rejected', number: null, error: 'x' }), doc(3, { status: 'queued', number: null })]);

        expect(screen.getAllByRole('link', { name: 'PDF' })).toHaveLength(1);
        expect(screen.getAllByRole('button', { name: 'Enviar por correo' })).toHaveLength(1);
    });
});

describe('Electronic invoices list', () => {
    it('shows a validated invoice with its number, sale, client, total and the way to open the sale', () => {
        renderPage([doc(1)]);

        expect(screen.getByText(/Factura SETP990049711/)).toBeInTheDocument();
        expect(screen.getByText('Validada por la DIAN')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'V-001' })).toHaveAttribute('href', '/sales.show?101');
        expect(screen.getByText(/Ana Pérez/)).toBeInTheDocument();
        expect(screen.getByText(/Pruebas \(sandbox\) · 1 intento/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Reintentar' })).toBeNull();
    });

    it('says why a document was refused, with the DIAN rules, and offers to try again', () => {
        renderPage([
            doc(2, {
                status: 'rejected',
                number: null,
                error: 'Documento rechazado por la DIAN',
                rules: ['Regla: FAK24, Rechazo: NIT inválido.'],
                retry: { sale_id: 102, sale_return_id: null, annulment: false },
            }),
        ]);

        expect(screen.getByText('Rechazada')).toBeInTheDocument();
        expect(screen.getByText('Documento rechazado por la DIAN')).toBeInTheDocument();
        expect(screen.getByText('Regla: FAK24, Rechazo: NIT inválido.')).toBeInTheDocument();
        expect(screen.getByText(/sin número todavía/)).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));

        expect(router.post).toHaveBeenCalledWith(
            '/einvoicing.sales.store?{"sale":102,"from":"list"}',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('asks again for a credit note of a return through the return route', () => {
        renderPage([
            doc(3, {
                kind: 'credit_note',
                status: 'queued',
                number: null,
                error: 'Factus no pudo atender la solicitud.',
                retry: { sale_id: 103, sale_return_id: 9, annulment: false },
            }),
        ]);

        expect(screen.getByText(/Nota crédito \(devolución\)/)).toBeInTheDocument();
        expect(screen.getByText('Pendiente')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Reintentar' }));

        expect(router.post).toHaveBeenCalledWith('/einvoicing.returns.store?{"sale":103,"saleReturn":9,"from":"list"}', {}, expect.anything());
    });

    it('sends an annulment that failed back to its sale, where deleting it tries again', () => {
        renderPage([
            doc(4, {
                kind: 'credit_note',
                is_annulment: true,
                status: 'rejected',
                error: 'x',
                retry: { sale_id: 104, sale_return_id: null, annulment: true },
            }),
        ]);

        expect(screen.getByText(/Nota crédito \(anulación\)/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Reintentar' })).toBeNull();
        expect(screen.getByRole('link', { name: 'Se reintenta al eliminar la venta' })).toBeInTheDocument();
    });

    it('does not link a deleted sale and does not offer a retry to someone who cannot issue', () => {
        renderPage(
            [
                doc(5, { sale: { id: 105, code: 'V-005', client: null, deleted: true } }),
                doc(6, { status: 'rejected', error: 'x', retry: { sale_id: 106, sale_return_id: null, annulment: false } }),
            ],
            { can_issue: false },
        );

        expect(screen.getByText(/V-005 \(eliminada\)/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'V-005' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Reintentar' })).toBeNull();
    });

    it('counts by state and filters by clicking one', () => {
        renderPage([doc(1)], { filters: { ...empty, status: 'validated' } });

        const group = screen.getByRole('group', { name: 'Estado' });
        expect(within(group).getByRole('button', { name: /Validadas/ })).toHaveAttribute('aria-pressed', 'true');
        expect(within(group).getByRole('button', { name: /Pendientes/ })).toHaveTextContent('1');

        fireEvent.click(within(group).getByRole('button', { name: /Rechazadas/ }));

        expect(router.get).toHaveBeenCalledWith(
            '/einvoicing.index',
            { status: 'rejected', kind: '', search: '' },
            expect.objectContaining({ replace: true }),
        );
    });

    it('filters by kind and searches by what was typed', () => {
        renderPage([doc(1)]);

        fireEvent.change(screen.getByLabelText('Tipo de documento'), { target: { value: 'credit_note' } });
        expect(router.get).toHaveBeenCalledWith('/einvoicing.index', { status: '', kind: 'credit_note', search: '' }, expect.anything());

        fireEvent.change(screen.getByRole('searchbox', { name: 'Buscar facturas electrónicas' }), { target: { value: 'SETP9900' } });
        fireEvent.submit(screen.getByRole('search'));
        expect(router.get).toHaveBeenLastCalledWith('/einvoicing.index', { status: '', kind: '', search: 'SETP9900' }, expect.anything());
    });

    it('explains an empty list differently when nothing was issued and when nothing matches', () => {
        const { unmount } = renderPage([]);
        expect(screen.getByText('Todavía no se ha emitido ninguna factura electrónica.')).toBeInTheDocument();
        unmount();

        renderPage([], { filters: { ...empty, search: 'nada' } });
        expect(screen.getByText('Ninguna coincide con lo que buscas.')).toBeInTheDocument();
    });
});
