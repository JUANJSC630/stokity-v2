import { describe, expect, it } from 'vitest';
import { tenantNavGroups } from '../nav-groups';
import { filterNavGroups } from '../nav-permissions';

const titles = (can: (permission: string) => boolean, moduleEnabled: (module: string) => boolean) =>
    filterNavGroups(tenantNavGroups, can, moduleEnabled).flatMap((group) => group.items.map((item) => item.title));

describe('the Facturas electrónicas menu item', () => {
    it('is in Vender next to Ventas, gated by its module and by its own permission', () => {
        const group = tenantNavGroups.find((entry) => entry.label === 'Vender');
        const titlesInGroup = group?.items.map((item) => item.title) ?? [];

        expect(group?.items.find((item) => item.title === 'Facturas electrónicas')).toMatchObject({
            href: '/einvoicing',
            permission: 'einvoicing.view',
            module: 'einvoicing',
        });
        expect(titlesInGroup.indexOf('Facturas electrónicas')).toBe(titlesInGroup.indexOf('Ventas') + 1);
    });

    it('shows with the module and the permission, and hides without either', () => {
        const yes = () => true;

        expect(titles(yes, yes)).toContain('Facturas electrónicas');
        expect(titles(yes, (module) => module !== 'einvoicing')).not.toContain('Facturas electrónicas');
        expect(titles((permission) => permission !== 'einvoicing.view', yes)).not.toContain('Facturas electrónicas');
    });
});
