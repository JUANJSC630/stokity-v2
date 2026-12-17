import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { TenantUnitPriceRounding } from '../tenant-unit-price-rounding';

vi.mock('@inertiajs/react', () => ({ router: { put: vi.fn() } }));
vi.mock('react-hot-toast', () => ({ default: { error: vi.fn() } }));

beforeEach(() => vi.clearAllMocks());

describe('TenantUnitPriceRounding', () => {
    it('marks the current rounding and saves another one', () => {
        render(<TenantUnitPriceRounding tenantId={7} rounding={{ value: 50, options: [10, 50, 100] }} />);

        expect(screen.getByRole('radio', { name: 'Múltiplos de 50' })).toHaveAttribute('aria-checked', 'true');
        fireEvent.click(screen.getByRole('radio', { name: 'Múltiplos de 100' }));
        fireEvent.click(screen.getByRole('radio', { name: 'Al peso' }));

        expect(router.put).toHaveBeenNthCalledWith(1, '/admin/tenants/7/unit-price-rounding', { rounding: 100 }, expect.anything());
        expect(router.put).toHaveBeenNthCalledWith(2, '/admin/tenants/7/unit-price-rounding', { rounding: null }, expect.anything());
    });
});
