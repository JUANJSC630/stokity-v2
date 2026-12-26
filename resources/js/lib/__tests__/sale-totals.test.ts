import { describe, expect, it } from 'vitest';
import { saleTotals } from '../sale-totals';

describe('saleTotals', () => {
    it('lowers the IVA with the discount and leaves the total in whole pesos', () => {
        const totals = saleTotals([{ subtotal: 6500, tax: 19 }], 'percentage', '10');

        expect(totals.total).toBe(6962);
        expect(totals.savings).toBe(773.5);
        expect(totals.tax).toBeCloseTo(1111.58, 1);
        expect(totals.net - totals.discount + totals.tax).toBeCloseTo(totals.total, 6);
    });

    it('leaves a sale without discount as it was, cents included', () => {
        expect(saleTotals([{ subtotal: 1550, tax: 19 }], 'none', '0')).toEqual({ net: 1550, discount: 0, savings: 0, tax: 294.5, total: 1844.5 });
    });

    it('never goes below zero nor above the price', () => {
        expect(saleTotals([{ subtotal: 2000, tax: 19 }], 'fixed', '99999')).toMatchObject({ total: 0, tax: 0, discount: 2000 });
        expect(saleTotals([{ subtotal: 1550, tax: 19 }], 'fixed', '0.2').total).toBe(1844);
        expect(saleTotals([], 'percentage', '10')).toMatchObject({ total: 0, tax: 0 });
    });
});
