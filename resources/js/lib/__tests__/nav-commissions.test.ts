import { describe, expect, it } from 'vitest';
import { tenantNavGroups } from '../nav-groups';
import { filterNavGroups } from '../nav-permissions';

const titles = (can: (permission: string) => boolean, moduleEnabled: (module: string) => boolean) =>
    filterNavGroups(tenantNavGroups, can, moduleEnabled).flatMap((group) => group.items.map((item) => item.title));

describe('the Comisiones menu item', () => {
    it('is in Dinero, gated by its module and by the permission to see one’s own commissions', () => {
        const item = tenantNavGroups.find((group) => group.label === 'Dinero')?.items.find((entry) => entry.title === 'Comisiones');

        expect(item).toMatchObject({ href: '/commissions', permission: 'commissions.view_own', module: 'commissions' });
    });

    it('shows with the module and the permission', () => {
        expect(
            titles(
                () => true,
                () => true,
            ),
        ).toContain('Comisiones');
    });

    it('hides without the module, even for someone who holds the permission', () => {
        expect(
            titles(
                () => true,
                (module) => module !== 'commissions',
            ),
        ).not.toContain('Comisiones');
    });

    it('hides without the permission, even with the module', () => {
        expect(
            titles(
                (permission) => permission !== 'commissions.view_own',
                () => true,
            ),
        ).not.toContain('Comisiones');
    });
});
