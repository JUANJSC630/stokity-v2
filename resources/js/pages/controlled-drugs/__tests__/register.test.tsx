import { router, usePage } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import ControlledDrugsRegister from '../register';

vi.mock('@inertiajs/react', () => ({
    router: { get: vi.fn() },
    Head: () => null,
    Link: ({ href, children }: { href: string; children: ReactNode }) => <a href={href}>{children}</a>,
    usePage: vi.fn(() => ({ props: { auth: { user: {}, permissions: ['sales.view'] } } })),
}));
vi.mock('@/layouts/app-layout', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));

type Props = Parameters<typeof ControlledDrugsRegister>[0];
const entry: Props['entries']['data'][number] = {
    id: 1,
    dispensed_at: '2026-12-24T13:05:00-05:00',
    product: 'Tramadol 50 mg',
    lots: [{ batch_number: 'L-1', expires_at: '2027-05-31', quantity: 2 }],
    quantity: 2,
    returned: 0,
    annulled_at: null,
    patient: 'Paciente Ficticio',
    document: '1020304050',
    prescription: 'RX-1',
    prescriber: 'Dra. Ficticia',
    sale: { id: 9, code: 'V-9', deleted: false },
    user: 'Laura',
    branch: 'Principal',
};
const props = (data: Props['entries']['data'], filters: Partial<Props['filters']> = {}): Props => ({
    entries: { data, links: [], current_page: 1, from: 1, to: data.length, total: data.length, last_page: 1 },
    filters: { search: null, date_from: null, date_to: null, ...filters },
});

beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('route', (name: string, params?: unknown) => `/${name}${params ? `?${JSON.stringify(params)}` : ''}`);
});

describe('Controlled drugs register', () => {
    it('shows who received what, with which prescription, lot and sale', () => {
        render(<ControlledDrugsRegister {...props([entry])} />);

        const row = screen.getByRole('listitem');
        for (const text of ['Tramadol 50 mg', '× 2', 'Paciente Ficticio · 1020304050', 'RX-1 · Dra. Ficticia', 'L-1 × 2', 'Laura']) {
            expect(row).toHaveTextContent(text);
        }
        expect(screen.getByRole('link', { name: 'V-9' })).toBeInTheDocument();
    });

    it('keeps and marks what was returned or whose sale was deleted', () => {
        render(
            <ControlledDrugsRegister
                {...props([{ ...entry, returned: 1, annulled_at: '2026-12-25T10:00:00-05:00', sale: { ...entry.sale, deleted: true } }])}
            />,
        );

        expect(screen.getByText('Devuelto: 1')).toBeInTheDocument();
        expect(screen.getByText('Venta eliminada')).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'V-9' })).not.toBeInTheDocument();
    });

    it('searches and exports with the filters that are set', () => {
        render(<ControlledDrugsRegister {...props([], { date_from: '2026-12-01' })} />);
        expect(screen.getByText('Ninguna entrega coincide con lo que buscas.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Exportar CSV' })).toHaveAttribute(
            'href',
            '/controlled-drugs.register.export?{"date_from":"2026-12-01"}',
        );

        fireEvent.change(screen.getByLabelText('Buscar en el registro'), { target: { value: 'RX-1' } });
        fireEvent.submit(screen.getByRole('search'));

        expect(router.get).toHaveBeenCalledWith('/controlled-drugs.register', { date_from: '2026-12-01', search: 'RX-1' }, expect.anything());
    });

    it('does not link to the sale for someone who cannot see sales', () => {
        vi.mocked(usePage).mockReturnValue({ props: { auth: { user: {}, permissions: [] } } } as unknown as ReturnType<typeof usePage>);
        render(<ControlledDrugsRegister {...props([entry])} />);

        expect(screen.queryByRole('link', { name: 'V-9' })).not.toBeInTheDocument();
    });
});
