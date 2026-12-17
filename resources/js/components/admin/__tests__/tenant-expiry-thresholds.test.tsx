import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { TenantExpiryThresholds } from '../tenant-expiry-thresholds';

vi.mock('@inertiajs/react', () => ({ router: { put: vi.fn(), delete: vi.fn() } }));
vi.mock('react-hot-toast', () => ({ default: { error: vi.fn() } }));

const thresholds = {
    defaults: { red_days: 60, yellow_days: 120 },
    business: null,
    suppliers: [{ id: 4, name: 'Biofarma', rule: { red_days: null, yellow_days: null, return_days: 15 } }],
};

beforeEach(() => vi.clearAllMocks());

describe('TenantExpiryThresholds', () => {
    it('saves the business rule from a shortcut', () => {
        render(<TenantExpiryThresholds tenantId={7} thresholds={thresholds} />);

        fireEvent.click(screen.getByRole('button', { name: /Guía 3 \/ 6 meses/ }));

        expect(router.put).toHaveBeenCalledWith('/admin/tenants/7/expiry-thresholds', { red_days: 90, yellow_days: 180 }, expect.anything());
    });

    it('saves a supplier rule, empty fields meaning the business rule', () => {
        render(<TenantExpiryThresholds tenantId={7} thresholds={thresholds} />);

        fireEvent.click(screen.getAllByRole('button', { name: 'Guardar' })[0]);

        expect(router.put).toHaveBeenCalledWith(
            '/admin/tenants/7/expiry-thresholds/suppliers/4',
            { red_days: null, yellow_days: null, return_days: 15 },
            expect.anything(),
        );
    });

    it('removes a supplier rule', () => {
        render(<TenantExpiryThresholds tenantId={7} thresholds={thresholds} />);

        fireEvent.click(screen.getByRole('button', { name: 'Quitar' }));

        expect(router.delete).toHaveBeenCalledWith('/admin/tenants/7/expiry-thresholds/suppliers/4', expect.anything());
    });
});
