import { describe, expect, it } from 'vitest';
import { discountProblem, isDiscountExempt, percentLabel } from '../discount-limit';
import { saleTotals } from '../sale-totals';

const sale = [{ subtotal: 20000, tax: 0 }];

describe('discountProblem', () => {
    it('has nothing to say about no discount or an empty cart', () => {
        expect(discountProblem({ lines: sale, type: 'none', value: 90, cap: 10 })).toBeNull();
        expect(discountProblem({ lines: sale, type: 'percentage', value: 0, cap: 10 })).toBeNull();
        expect(discountProblem({ lines: [], type: 'percentage', value: 50, cap: 10 })).toBeNull();
    });

    it('allows up to the cap and explains above it', () => {
        expect(discountProblem({ lines: sale, type: 'percentage', value: 10, cap: 10 })).toBeNull();
        expect(discountProblem({ lines: sale, type: 'percentage', value: '10.01', cap: 10 })).toContain('hasta 10%');
        expect(discountProblem({ lines: sale, type: 'percentage', value: 10.004, cap: 10 })).toContain('hasta 10%');
    });

    it('measures a fixed discount by the share of the sale with its IVA', () => {
        const taxed = [{ subtotal: 10000, tax: 19 }];

        expect(discountProblem({ lines: taxed, type: 'fixed', value: 1190, cap: 10 })).toBeNull();
        expect(discountProblem({ lines: taxed, type: 'fixed', value: 1191, cap: 10 })).toBe(
            'Tu rol permite descuentos de hasta 10% ($1.190 en esta venta). Para uno mayor, pide que haga la venta alguien con un tope más alto.',
        );
    });

    it('refuses a fixed discount above the sale, and one that leaves it at $0, whatever the cap', () => {
        expect(discountProblem({ lines: sale, type: 'fixed', value: 25000, cap: 100 })).toBe(
            'El descuento ($25.000) no puede ser mayor al total de la venta ($20.000).',
        );
        expect(discountProblem({ lines: sale, type: 'fixed', value: 20000, cap: 100 })).toContain('deja la venta en $0');
        expect(discountProblem({ lines: sale, type: 'percentage', value: 100, cap: 100 })).toContain('deja la venta en $0');
        expect(discountProblem({ lines: sale, type: 'percentage', value: 99.999, cap: 100 })).toContain('deja la venta en $0');
        expect(discountProblem({ lines: sale, type: 'percentage', value: 99, cap: 100 })).toBeNull();
    });

    it('refuses more than 100% before anything else', () => {
        expect(discountProblem({ lines: sale, type: 'percentage', value: 150, cap: 10 })).toBe('El descuento no puede ser mayor al 100%.');
    });

    it('does not cap an exempt discount but still keeps the sale above $0', () => {
        expect(discountProblem({ lines: sale, type: 'percentage', value: 15, cap: 10, exempt: true })).toBeNull();
        expect(discountProblem({ lines: sale, type: 'percentage', value: 100, cap: 10, exempt: true })).toContain('deja la venta en $0');
    });

    it('treats a role that cannot discount as a cap of 0', () => {
        expect(discountProblem({ lines: sale, type: 'percentage', value: 1, cap: 0 })).toContain('hasta 0%');
    });

    it('survives text that is not a number', () => {
        expect(discountProblem({ lines: sale, type: 'percentage', value: 'abc', cap: 10 })).toBeNull();
        expect(discountProblem({ lines: sale, type: 'fixed', value: '', cap: 10 })).toBeNull();
    });
});

describe('the cap to the peso', () => {
    const million = [{ subtotal: 1_000_000, tax: 0 }];

    it('accepts exactly the cap and refuses a peso, or a few cents, more', () => {
        expect(discountProblem({ lines: million, type: 'fixed', value: 100000, cap: 10 })).toBeNull();
        expect(discountProblem({ lines: million, type: 'fixed', value: 100001, cap: 10 })).toContain('$100.000 en esta venta');
        expect(discountProblem({ lines: million, type: 'fixed', value: 100049, cap: 10 })).toContain('hasta 10%');
        expect(discountProblem({ lines: million, type: 'fixed', value: 100000.5, cap: 10 })).toContain('hasta 10%');
    });
});

describe('percentLabel', () => {
    it('drops a trailing .0', () => {
        expect([percentLabel(10), percentLabel(12.5), percentLabel(100)]).toEqual(['10%', '12,5%', '100%']);
    });
});

describe('saleTotals with a percentage above 100', () => {
    it('never shows a saving bigger than the sale', () => {
        expect(saleTotals([{ subtotal: 150, tax: 0 }], 'percentage', '150').savings).toBe(150);
    });
});

describe('isDiscountExempt', () => {
    const lines = (subtotal: number) => [{ subtotal, tax: 0 }];

    it('exempts a percentage up to the wholesale rate, never above it', () => {
        expect(isDiscountExempt({ lines: lines(1000), type: 'percentage', value: 15, wholesaleRate: 15 })).toBe(true);
        expect(isDiscountExempt({ lines: lines(1000), type: 'percentage', value: 10, wholesaleRate: 15 })).toBe(true);
        expect(isDiscountExempt({ lines: lines(1000), type: 'percentage', value: 15.01, wholesaleRate: 15 })).toBe(false);
        expect(isDiscountExempt({ lines: lines(1000), type: 'fixed', value: 100, wholesaleRate: 15 })).toBe(false);
        expect(isDiscountExempt({ lines: lines(1000), type: 'percentage', value: 15, wholesaleRate: null })).toBe(false);
    });

    it('exempts the percentage of a quote only while the sale is not worth more than when it was saved', () => {
        const quote = { type: 'percentage', value: 50, gross: 100000 };

        expect(isDiscountExempt({ lines: lines(100000), type: 'percentage', value: 50, quote })).toBe(true);
        expect(isDiscountExempt({ lines: lines(20000), type: 'percentage', value: 50, quote })).toBe(true);
        expect(isDiscountExempt({ lines: lines(100001), type: 'percentage', value: 50, quote })).toBe(false);
        expect(isDiscountExempt({ lines: lines(100000), type: 'percentage', value: 51, quote })).toBe(false);
    });

    it('exempts the fixed discount of a quote only while the sale is not worth less', () => {
        const quote = { type: 'fixed', value: 25000, gross: 100000 };

        expect(isDiscountExempt({ lines: lines(100000), type: 'fixed', value: 25000, quote })).toBe(true);
        expect(isDiscountExempt({ lines: lines(120000), type: 'fixed', value: 25000, quote })).toBe(true);
        expect(isDiscountExempt({ lines: lines(99999), type: 'fixed', value: 25000, quote })).toBe(false);
    });
});

describe('with the IVA included in the prices', () => {
    const taxed = [{ subtotal: 10000, tax: 19 }];

    it('measures the cap on the price itself, not on the price plus IVA', () => {
        expect(discountProblem({ lines: taxed, type: 'fixed', value: 1000, cap: 10, includesVat: true })).toBeNull();
        expect(discountProblem({ lines: taxed, type: 'fixed', value: 1001, cap: 10, includesVat: true })).toBe(
            'Tu rol permite descuentos de hasta 10% ($1.000 en esta venta). Para uno mayor, pide que haga la venta alguien con un tope más alto.',
        );
    });

    it('refuses a fixed discount above what the customer would pay', () => {
        expect(discountProblem({ lines: taxed, type: 'fixed', value: 10001, cap: 100, includesVat: true })).toBe(
            'El descuento ($10.001) no puede ser mayor al total de la venta ($10.000).',
        );
        expect(discountProblem({ lines: taxed, type: 'fixed', value: 10001, cap: 100 })).toBeNull();
    });

    it('lets a quote keep the discount it was saved with, by what it was worth with the same way of pricing', () => {
        const quote = { type: 'percentage', value: 10, gross: 10000 };

        expect(isDiscountExempt({ lines: taxed, type: 'percentage', value: 10, quote, includesVat: true })).toBe(true);
        expect(isDiscountExempt({ lines: [{ subtotal: 10001, tax: 19 }], type: 'percentage', value: 10, quote, includesVat: true })).toBe(false);
    });
});
