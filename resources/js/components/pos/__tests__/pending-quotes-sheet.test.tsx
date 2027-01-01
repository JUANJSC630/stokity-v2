import { fireEvent, render, screen } from '@testing-library/react';
import { beforeAll, describe, expect, it, vi } from 'vitest';
import { PendingQuotesSheet, type PendingQuote } from '../pending-quotes-sheet';

vi.mock('@inertiajs/react', () => ({ usePage: vi.fn(() => ({ props: { business: { brand_color: '#C4686F' } } })) }));

beforeAll(() => {
    class NoopObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    vi.stubGlobal('ResizeObserver', NoopObserver);
});

const quote = (id: number, own: boolean, extra: Partial<PendingQuote> = {}): PendingQuote => ({
    id,
    code: `20261224000012345${id}`,
    client_name: `Cliente ${id}`,
    created_by: own ? 'Laura' : 'Pedro',
    is_own: own,
    product_count: 3,
    total: 1000,
    created_at: '2026-12-24T14:43:00Z',
    ...extra,
});

const show = (quotes: PendingQuote[], ownOnlyByDefault = false) =>
    render(
        <PendingQuotesSheet
            open
            loading={false}
            quotes={quotes}
            ownOnlyByDefault={ownOnlyByDefault}
            onClose={vi.fn()}
            onLoad={vi.fn()}
            onDelete={vi.fn()}
        />,
    );

describe('PendingQuotesSheet', () => {
    it('shows the date of a quote made on another day, not only the time', () => {
        show([quote(1, true)]);

        const meta = screen.getByText(/3 productos/).textContent ?? '';
        expect(meta).toMatch(/24/);
        expect(meta).toMatch(/dic/i);
        expect(meta).toMatch(/2026/);
    });

    it('offers no filter when every quote is the user own', () => {
        show([quote(1, true), quote(2, true)]);

        expect(screen.queryByRole('button', { name: 'Solo las mías' })).not.toBeInTheDocument();
    });

    it('lists the whole branch by default and narrows to the own quotes on request', () => {
        show([quote(1, true), quote(2, false)]);
        expect(screen.getByText('Cliente 2')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Solo las mías' }));

        expect(screen.getByRole('button', { name: 'Solo las mías' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByText('Cliente 1')).toBeInTheDocument();
        expect(screen.queryByText('Cliente 2')).not.toBeInTheDocument();
    });

    it('starts with the own quotes for a seller and can widen to the branch', () => {
        show([quote(1, true), quote(2, false)], true);
        expect(screen.queryByText('Cliente 2')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Solo las mías' }));

        expect(screen.getByText('Cliente 2')).toBeInTheDocument();
    });

    it('says so when the user has none of their own', () => {
        show([quote(2, false)], true);

        expect(screen.getByText('No tienes cotizaciones pendientes')).toBeInTheDocument();
    });

    it('keeps the plain empty message when there are no quotes at all', () => {
        show([]);

        expect(screen.getByText('No hay cotizaciones pendientes')).toBeInTheDocument();
    });
});
