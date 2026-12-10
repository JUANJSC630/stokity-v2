import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { TenantFeatureModules, type FeatureModuleItem } from '../tenant-feature-modules';

vi.mock('@inertiajs/react', () => ({ router: { put: vi.fn(), post: vi.fn() } }));

const batches = (enabled: boolean, fefo = false): FeatureModuleItem => ({
    key: 'batches',
    label: 'Lotes y vencimientos',
    description: 'Lote y fecha de vencimiento',
    enabled,
    options: [{ key: 'batches.fefo', label: 'Vender primero el lote que vence primero (FEFO)', enabled: fefo }],
});

function renderCard(modules: FeatureModuleItem[], profiles = [{ key: 'drogueria', label: 'Droguería' }]) {
    return render(<TenantFeatureModules tenantId={7} modules={modules} profiles={profiles} changes={[]} />);
}

beforeEach(() => vi.clearAllMocks());

describe('TenantFeatureModules', () => {
    it('switches a module with one PUT', () => {
        renderCard([batches(false)]);

        fireEvent.click(screen.getByRole('switch', { name: 'Lotes y vencimientos' }));

        expect(router.put).toHaveBeenCalledWith(
            '/admin/tenants/7/features',
            { key: 'batches', enabled: true },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('disables the options while the module is off, keeping their stored value', () => {
        renderCard([batches(false, true)]);

        const option = screen.getByRole('switch', { name: 'Vender primero el lote que vence primero (FEFO)' });
        expect(option).toBeDisabled();
        expect(option).toBeChecked();
    });

    it('switches an option once the module is on', () => {
        renderCard([batches(true)]);

        fireEvent.click(screen.getByRole('switch', { name: 'Vender primero el lote que vence primero (FEFO)' }));

        expect(router.put).toHaveBeenCalledWith('/admin/tenants/7/features', { key: 'batches.fefo', enabled: true }, expect.anything());
    });

    it('applies a profile with a POST', () => {
        renderCard([batches(false)]);

        fireEvent.click(screen.getByRole('button', { name: 'Aplicar perfil Droguería' }));

        expect(router.post).toHaveBeenCalledWith('/admin/tenants/7/features/profile', { profile: 'drogueria' }, expect.anything());
    });
});
