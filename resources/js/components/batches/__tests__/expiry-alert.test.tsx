import { render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { ExpiryAlert, expiryNeedsAttention, type DashboardExpiry } from '../../dashboard/expiry-alert';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

const band = (lots: number, value = 0) => ({ lots, units: lots * 2, value, returns_due: 0, will_not_sell: 0 });

const expiry = (overrides: Partial<DashboardExpiry['summary']> = {}): DashboardExpiry => ({
    summary: { expired: band(1, 1000), red: band(2, 5000), yellow: band(0), green: band(3), returns_due: 1, will_not_sell: 0, ...overrides },
    next_return: { product: 'Insulina', batch_number: 'IG1', return_deadline: '2026-12-15' },
});

describe('ExpiryAlert', () => {
    it('shows the urgent lots, the pending returns and the next deadline', () => {
        render(<ExpiryAlert expiry={expiry()} />);

        expect(screen.getByRole('link')).toHaveAttribute('href', '/batches/expiring');
        expect(screen.getByText(/devoluciones por gestionar/)).toBeInTheDocument();
        expect(screen.getByText(/devolver Insulina \(IG1\) antes del 15 (de )?dic (de )?2026/)).toBeInTheDocument();
        expect(screen.queryByText(/no alcanzan a venderse/)).not.toBeInTheDocument();
    });

    it('counts only the red and yellow lots that will not sell in time, not the green ones far away', () => {
        render(
            <ExpiryAlert
                expiry={expiry({
                    red: { ...band(2, 5000), will_not_sell: 1 },
                    yellow: { ...band(3), will_not_sell: 2 },
                    green: { ...band(40), will_not_sell: 30 },
                    will_not_sell: 33,
                })}
            />,
        );

        expect(screen.getByText(/lotes en rojo o amarillo no alcanzan a venderse a este ritmo/).textContent).toContain('3');
        expect(screen.queryByText(/33/)).not.toBeInTheDocument();
    });

    it('renders nothing while the module is off or without lots', () => {
        const { container: off } = render(<ExpiryAlert expiry={null} />);
        const { container: empty } = render(<ExpiryAlert expiry={expiry({ expired: band(0), red: band(0), green: band(0) })} />);

        expect(off).toBeEmptyDOMElement();
        expect(empty).toBeEmptyDOMElement();
    });

    it('asks for attention for expired or red lots, or a pending return', () => {
        expect(expiryNeedsAttention(expiry())).toBe(true);
        expect(expiryNeedsAttention(expiry({ expired: band(0), red: band(0), returns_due: 0 }))).toBe(false);
        expect(expiryNeedsAttention(expiry({ expired: band(0), red: band(0), returns_due: 1 }))).toBe(true);
        expect(expiryNeedsAttention(null)).toBe(false);
    });
});
