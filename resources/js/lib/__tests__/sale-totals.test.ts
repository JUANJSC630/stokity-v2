import { describe, expect, it } from 'vitest';
import { grossOf, saleTotals, vatLabels, vatSplit } from '../sale-totals';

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

describe('saleTotals with the IVA included in the price', () => {
    it('charges the price and takes the base and the IVA out of it', () => {
        expect(saleTotals([{ subtotal: 54000, tax: 19 }], 'none', '0', true)).toEqual({
            net: 45378.15,
            discount: 0,
            savings: 0,
            tax: 8621.85,
            total: 54000,
        });
    });

    it('charges a product without IVA for its price, with no IVA', () => {
        expect(saleTotals([{ subtotal: 1500 * 4, tax: 0 }], 'none', '0', true)).toEqual({ net: 6000, discount: 0, savings: 0, tax: 0, total: 6000 });
    });

    it('is not what the same price comes to when the IVA goes on top', () => {
        expect(saleTotals([{ subtotal: 54000, tax: 19 }], 'none', '0').total).toBe(64260);
        expect(saleTotals([{ subtotal: 54000, tax: 19 }], 'none', '0', true).total).toBe(54000);
    });

    it('gives a saving that is the discount as it was typed, on the price with IVA', () => {
        expect(saleTotals([{ subtotal: 54000, tax: 19 }], 'percentage', '10', true).savings).toBe(5400);
        expect(saleTotals([{ subtotal: 54000, tax: 19 }], 'fixed', '4000', true).savings).toBe(4000);
    });

    it('never saves more than the sale is worth, nor takes more than 100 %', () => {
        expect(saleTotals([{ subtotal: 54000, tax: 19 }], 'fixed', '99999', true)).toMatchObject({ total: 0, savings: 54000 });
        expect(saleTotals([{ subtotal: 54000, tax: 19 }], 'percentage', '150', true)).toMatchObject({ total: 0, savings: 54000 });
        expect(saleTotals([], 'percentage', '10', true)).toMatchObject({ total: 0, tax: 0, net: 0 });
    });

    // The same table is checked against the server in tests/Feature/Sales/VatIncludedPricesTest.php.
    it.each([
        ['one product', [[54000, 1, 19]], 'none', 0, 45378.15, 8621.85, 0, 54000],
        ['ten percent', [[54000, 1, 19]], 'percentage', 10, 45378.15, 7759.66, 4537.81, 48600],
        [
            'mixed rates, percentage',
            [
                [2000, 3, 19],
                [540, 2, 0],
                [1333, 7, 5],
            ],
            'percentage',
            7.5,
            15008.69,
            1297.12,
            1125.81,
            15180,
        ],
        [
            'mixed rates, fixed',
            [
                [2000, 3, 19],
                [540, 2, 0],
                [1333, 7, 5],
            ],
            'fixed',
            777,
            15008.69,
            1335.93,
            710.62,
            15634,
        ],
        [
            'a third off',
            [
                [9999, 7, 19],
                [2500, 3, 5],
            ],
            'percentage',
            33.33,
            65960.51,
            7688.78,
            21984.29,
            51665,
        ],
        ['pesos of a peso', [[1, 3, 19]], 'none', 0, 2.52, 0.48, 0, 3],
        [
            'a large sale',
            [
                [1234567, 2, 19],
                [3, 1, 0],
            ],
            'fixed',
            100000,
            2074905.52,
            378265.11,
            84033.63,
            2369137,
        ],
        ['nothing taxed', [[1500, 4, 0]], 'percentage', 12.5, 6000, 0, 750, 5250],
    ] as [string, [number, number, number][], 'none' | 'percentage' | 'fixed', number, number, number, number, number][])(
        'says what the server says: %s',
        (_name, lines, type, value, net, tax, discount, total) => {
            const result = saleTotals(
                lines.map(([price, quantity, rate]) => ({ subtotal: price * quantity, tax: rate })),
                type,
                value,
                true,
            );

            expect([result.net, result.tax, result.discount, result.total].map((amount) => Math.round(amount * 100))).toEqual(
                [net, tax, discount, total].map((amount) => Math.round(amount * 100)),
            );
        },
    );
});

describe('vatSplit', () => {
    it.each([
        [54000, 19, 45378.15, 8621.85],
        [10000, 19, 8403.36, 1596.64],
        [10500, 5, 10000, 500],
        [123.45, 0, 123.45, 0],
        [0.01, 19, 0.01, 0],
        [10750, 7.5, 10000, 750],
    ])('splits %d at %d %% into base %d and IVA %d', (gross, rate, base, tax) => {
        expect(vatSplit(gross, rate)).toEqual({ base, tax });
    });

    it('takes a missing rate for no IVA', () => {
        expect(vatSplit(500, null)).toEqual({ base: 500, tax: 0 });
        expect(vatSplit(500, undefined)).toEqual({ base: 500, tax: 0 });
    });

    it('always adds up to the price', () => {
        for (const rate of [0, 5, 19]) {
            for (let cents = 0; cents < 2000; cents += 7) {
                const { base, tax } = vatSplit(cents / 100, rate);
                expect(Math.round((base + tax) * 100)).toBe(cents);
            }
        }
    });
});

describe('grossOf and the labels', () => {
    it('adds the IVA on top unless the price carries it', () => {
        expect(grossOf([{ subtotal: 54000, tax: 19 }])).toBe(64260);
        expect(grossOf([{ subtotal: 54000, tax: 19 }], true)).toBe(54000);
    });

    it('names the figures by how the business prices', () => {
        expect(vatLabels(false)).toEqual({ net: 'Subtotal', tax: 'Impuesto' });
        expect(vatLabels(true)).toEqual({ net: 'Base sin IVA', tax: 'IVA incluido' });
    });
});
