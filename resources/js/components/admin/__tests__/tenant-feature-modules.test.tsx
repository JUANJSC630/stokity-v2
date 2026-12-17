import { router } from '@inertiajs/react';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { TenantFeatureModules, type FeatureModuleItem } from '../tenant-feature-modules';

import toast from 'react-hot-toast';

vi.mock('@inertiajs/react', () => ({ router: { put: vi.fn(), post: vi.fn() } }));
vi.mock('react-hot-toast', () => ({ default: { error: vi.fn() } }));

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

    it('shows the server rejection when the page was stale', () => {
        renderCard([batches(true)]);

        fireEvent.click(screen.getByRole('switch', { name: 'Vender primero el lote que vence primero (FEFO)' }));
        const options = vi.mocked(router.put).mock.calls[0][2] as { onError: (errors: Record<string, string>) => void };
        options.onError({ key: 'Primero activa el módulo para poder activar esta opción.' });

        expect(toast.error).toHaveBeenCalledWith('Primero activa el módulo para poder activar esta opción.');
    });

    it('shows an option that is not built yet as coming soon and keeps it off', () => {
        renderCard([{ ...batches(true), options: [{ key: 'batches.write_off', label: 'Baja por vencimiento', enabled: true, available: false }] }]);

        const option = screen.getByRole('switch', { name: /Baja por vencimiento/ });
        expect(option).toBeDisabled();
        expect(option).not.toBeChecked();
        expect(screen.getByText('(próximamente)')).toBeInTheDocument();
    });
});
