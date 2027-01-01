import { describe, expect, it } from 'vitest';
import { actionLabel, daysLabel, sellableStock } from '../expiry-meta';

describe('daysLabel', () => {
    it('describes past, today, near and far expiry dates', () => {
        expect(daysLabel(-4)).toBe('Venció hace 4 d');
        expect(daysLabel(0)).toBe('Vence hoy');
        expect(daysLabel(41)).toBe('Vence en 41 d');
        expect(daysLabel(270)).toBe('Vence en 9 meses');
        expect(daysLabel(null)).toBe('Sin fecha');
    });
});

describe('actionLabel', () => {
    it('turns each action into a concrete instruction', () => {
        expect(actionLabel({ type: 'return', deadline: '2026-12-26' }).title).toMatch(/^Devolver antes del 26 (de )?dic (de )?2026$/);
        expect(actionLabel({ type: 'withdraw', deadline: null }).title).toBe('Retirar del estante');
        expect(actionLabel({ type: 'return_late', deadline: '2026-12-01' }).hint).toMatch(/1 (de )?dic (de )?2026/);
        expect(actionLabel({ type: 'none', deadline: null })).toEqual({ title: 'Sin acción', hint: '' });
    });
});

describe('sellableStock', () => {
    it('uses the sellable units when the module sends them and the plain stock otherwise', () => {
        expect(sellableStock({ stock: 12 })).toBe(12);
        expect(
            sellableStock({
                stock: 12,
                expiry: { band: 'expired', days: -3, next_batch: 'B', next_band: 'red', next_days: 30, expired_units: 4, sellable_stock: 8 },
            }),
        ).toBe(8);
    });
});

describe('sellableStock with credits in Reservado', () => {
    it('prefers the units the server says are free over the stock and the lots', () => {
        expect(sellableStock({ stock: 10, available_stock: 4 })).toBe(4);
        expect(
            sellableStock({
                stock: 10,
                available_stock: 0,
                expiry: { band: 'green', days: 90, next_batch: 'B', next_band: 'green', next_days: 90, expired_units: 0, sellable_stock: 10 },
            }),
        ).toBe(0);
    });

    it('falls back to the plain stock for a product the server did not net', () => {
        expect(sellableStock({ stock: 7, available_stock: null })).toBe(7);
    });
});
