import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import axios from 'axios';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import TenantEinvoicing from '../einvoicing';

const form = vi.hoisted(() => ({
    put: vi.fn(),
    setData: vi.fn(),
    reset: vi.fn(),
    transform: vi.fn(),
    data: {} as Record<string, unknown>,
    overrides: {} as Record<string, unknown>,
}));

vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a>,
    router: { post: vi.fn(), put: vi.fn() },
    useForm: (initial: Record<string, unknown>) => {
        form.data = { ...initial, ...form.overrides };
        return { data: form.data, errors: {}, processing: false, setData: form.setData, put: form.put, reset: form.reset, transform: form.transform };
    },
}));

const props = {
    tenant: { id: 5, name: 'Farmacia Piloto', module_enabled: true },
    account: {
        environment: 'sandbox' as const,
        zero_rate_vat: 'excluded' as const,
        mode: 'on_request' as const,
        automatic_since: null,
        is_vat_responsible: true,
        credit_note_range_id: 1776,
        has_credentials: true,
        verified_at: null,
    },
    business_nit: '1113656855-7',
    branches: [
        {
            id: 1,
            name: 'Principal',
            range_id: 389,
            municipality_code: null as string | null,
            address: 'Calle 5 # 6-7' as string | null,
            phone: '3001234567' as string | null,
            email: null as string | null,
        },
    ],
    ranges: {
        bills: [{ id: 389, prefix: 'SETP', from: 1, to: 5000, current: 12, end_date: null, expired: false }],
        credit_notes: [{ id: 1776, prefix: 'NC', from: 1, to: 500, current: 1, end_date: null, expired: false }],
        synced_at: '2026-12-22T10:00:00-05:00',
    },
    connection: {
        company: 'FARMACIA PILOTO',
        nit: '1113656855',
        dv: '7',
        nit_matches_business: false,
        packages: [{ name: 'Facturación', available: 138, unlimited: false, expires_at: null, active: true }],
        checked_at: '2026-12-22T10:00:00-05:00',
    },
    documents: { validated: 3, pending: 1, rejected: 0 },
};

vi.mock('axios');

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('route', (name: string, params: Record<string, string> = {}) => `/${name}?${new URLSearchParams(params).toString()}`);
    vi.mocked(axios.get).mockResolvedValue({ data: { data: [{ code: '68679', name: 'SAN GIL', department: 'SANTANDER' }] } });
    form.overrides = {};
});

describe('TenantEinvoicing: IVA of the products at zero', () => {
    it('lets a business responsible for IVA choose excluded or exempt for its products at 0 %', () => {
        render(<TenantEinvoicing {...props} />);

        const select = screen.getByLabelText('Los productos con IVA 0 se facturan como') as HTMLSelectElement;
        expect(select.value).toBe('excluded');

        fireEvent.change(select, { target: { value: 'exempt' } });
        expect(form.setData).toHaveBeenCalledWith('zero_rate_vat', 'exempt');
    });

    it('says everything goes as excluded for a business that is not responsible for IVA', () => {
        form.overrides = { is_vat_responsible: false };
        render(<TenantEinvoicing {...props} />);

        expect(screen.queryByLabelText('Los productos con IVA 0 se facturan como')).toBeNull();
        expect(screen.getByText(/no responsable de IVA: todos los productos se facturan como excluidos/i)).toBeInTheDocument();
    });
});

describe('TenantEinvoicing: how it invoices', () => {
    it('offers on request or automatic, and writes the choice into the form', () => {
        render(<TenantEinvoicing {...props} />);

        fireEvent.change(screen.getByLabelText('Cómo se factura'), { target: { value: 'automatic' } });

        expect(form.setData).toHaveBeenCalledWith('mode', 'automatic');
        expect(screen.queryByText(/Confirmo que desde ahora se factura sola/)).toBeNull();
    });

    it('asks to confirm before turning automatic on', () => {
        form.overrides = { mode: 'automatic' };
        render(<TenantEinvoicing {...props} />);

        expect(screen.getByText(/Confirmo que desde ahora se factura sola/)).toBeInTheDocument();
    });

    it('says since when it is automatic, without asking again', () => {
        render(<TenantEinvoicing {...props} account={{ ...props.account, mode: 'automatic', automatic_since: '2026-12-22T10:00:00-05:00' }} />);

        expect(screen.getByText(/Automático desde el/)).toBeInTheDocument();
        expect(screen.queryByText(/Confirmo que desde ahora se factura sola/)).toBeNull();
    });
});

describe('TenantEinvoicing', () => {
    it('shows the state of the account without any credential', () => {
        render(<TenantEinvoicing {...props} />);

        expect(screen.getByText(/Ya hay credenciales guardadas/)).toBeInTheDocument();
        expect(screen.getByText('3 validados')).toBeInTheDocument();
        expect(screen.getByText(/FARMACIA PILOTO · NIT 1113656855-7/)).toBeInTheDocument();
        expect((screen.getByLabelText('Client secret') as HTMLInputElement).value).toBe('');
        expect((screen.getByLabelText('Contraseña') as HTMLInputElement).value).toBe('');
    });

    it('warns when the NIT of Factus is not the business one and lists the package left', () => {
        render(<TenantEinvoicing {...props} />);

        expect(screen.getByText(/no coincide con el del negocio \(1113656855-7\)/)).toBeInTheDocument();
        expect(screen.getByText(/138 documentos disponibles/)).toBeInTheDocument();
    });

    it('checks the connection and reads the ranges from the server', () => {
        render(<TenantEinvoicing {...props} />);

        fireEvent.click(screen.getByRole('button', { name: /Probar conexión/ }));
        fireEvent.click(screen.getByRole('button', { name: /Sincronizar con Factus/ }));

        expect(router.post).toHaveBeenCalledWith('/admin/tenants/5/einvoicing/test', {}, expect.anything());
        expect(router.post).toHaveBeenCalledWith('/admin/tenants/5/einvoicing/ranges', {}, expect.anything());
    });

    it('cannot check anything before the credentials are saved', () => {
        render(<TenantEinvoicing {...props} account={null} connection={null} ranges={null} />);

        expect(screen.getByRole('button', { name: /Probar conexión/ })).toBeDisabled();
        expect(screen.getByRole('button', { name: /Sincronizar con Factus/ })).toBeDisabled();
        expect(screen.getByText(/Aún no hay credenciales guardadas/)).toBeInTheDocument();
    });

    it('says what the invoice will carry for each branch, and warns when it falls back to the NIT address', () => {
        render(
            <TenantEinvoicing
                {...props}
                branches={[
                    {
                        id: 1,
                        name: 'Principal',
                        range_id: 389,
                        municipality_code: '68679',
                        address: 'Calle 5 # 6-7',
                        phone: '3001234567',
                        email: 'p@farmacia.test',
                    },
                    { id: 2, name: 'Norte', range_id: 389, municipality_code: null, address: 'Carrera 1', phone: null, email: null },
                    { id: 3, name: 'Sur', range_id: 389, municipality_code: null, address: null, phone: null, email: null },
                ]}
            />,
        );

        expect(screen.getByText('La factura saldrá con: Principal · Calle 5 # 6-7 · 3001234567 · p@farmacia.test.')).toBeInTheDocument();
        expect(screen.getByText(/Carrera 1\. Sin municipio, también saldrá con la del NIT\./)).toBeInTheDocument();
        expect(screen.getByText(/La sede no tiene dirección/)).toBeInTheDocument();
    });

    it('saves the range of each branch, empty meaning none', () => {
        render(
            <TenantEinvoicing
                {...props}
                branches={[
                    { id: 1, name: 'Principal', range_id: 389, municipality_code: '68679', address: 'Calle 5 # 6-7', phone: null, email: null },
                    { id: 2, name: 'Norte', range_id: null, municipality_code: null, address: null, phone: null, email: null },
                ]}
            />,
        );

        fireEvent.change(screen.getByLabelText('Norte'), { target: { value: '389' } });
        fireEvent.change(screen.getByLabelText('Principal'), { target: { value: '' } });
        fireEvent.click(screen.getByRole('button', { name: 'Guardar rangos por sede' }));

        expect(router.put).toHaveBeenCalledWith(
            '/admin/tenants/5/einvoicing/branches',
            { ranges: { 1: null, 2: 389 }, municipalities: { 1: '68679', 2: null } },
            expect.anything(),
        );
    });
});
