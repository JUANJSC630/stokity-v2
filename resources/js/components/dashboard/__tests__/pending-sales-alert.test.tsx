import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { PendingSalesAlert } from '../pending-sales-alert';

vi.mock('@inertiajs/react', () => ({ Link: ({ children, ...props }: { children: React.ReactNode }) => <a {...props}>{children}</a> }));
vi.stubGlobal('route', (name: string) => `/${name}`);

const sale = { id: 1, code: 'V-1', total: 10000, seller: { name: 'Laura Vendedora' }, products: [{ product_id: 1, name: 'Collar', quantity: 2 }] };

describe('PendingSalesAlert', () => {
    it('shows the name of the seller in solid colours, in light and dark, that do not rely on transparency', () => {
        render(<PendingSalesAlert sales={[sale]} total={1} />);

        const seller = screen.getByText('Laura Vendedora');

        expect(seller.className).toContain('text-blue-700');
        expect(seller.className).toContain('dark:text-blue-200');
        expect(seller.className).not.toMatch(/text-blue-\d+\/\d+/);
    });

    it('renders nothing without pending sales', () => {
        const { container } = render(<PendingSalesAlert sales={[]} total={0} />);

        expect(container).toBeEmptyDOMElement();
    });

    it('says how many are not listed', () => {
        render(<PendingSalesAlert sales={[sale]} total={4} />);

        expect(screen.getByText(/3/)).toBeInTheDocument();
    });
});
