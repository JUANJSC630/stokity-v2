import { describe, expect, it } from 'vitest';
import { salePriceCopy } from '../product-fields';

const base = { isService: false, variablePrice: false };
const plain = (text: string) => text.replace(/\u00a0/g, ' ');

describe('salePriceCopy', () => {
    it('tells a business that prices with the IVA on top that the IVA goes over the price, and what the customer pays', () => {
        const copy = salePriceCopy({ ...base, includesVat: false, price: 54000, tax: 19 });

        expect(copy.label).toBe('Precio de venta (sin IVA)');
        expect(plain(copy.hint)).toBe('No incluye el IVA: el del producto se suma a este precio al cobrar. Con IVA 19 %, el cliente paga $ 64.260.');
    });

    it('tells a business that prices with the IVA included that the customer pays the price, and what it holds', () => {
        const copy = salePriceCopy({ ...base, includesVat: true, price: 54000, tax: 19 });

        expect(copy.label).toBe('Precio de venta (IVA incluido)');
        expect(plain(copy.hint)).toBe(
            'Lo que paga el cliente: ya incluye el IVA y el POS lo cobra tal cual. Base sin IVA $ 45.378 + IVA 19 % $ 8.622.',
        );
    });

    it.each([
        ['without a tax chosen yet', 54000, ''],
        ['with no tax', 54000, 0],
        ['with no price yet', 0, 19],
    ] as const)('adds no figures %s', (_case, price, tax) => {
        expect(salePriceCopy({ ...base, includesVat: true, price, tax }).hint).toBe(
            'Lo que paga el cliente: ya incluye el IVA y el POS lo cobra tal cual.',
        );
        expect(salePriceCopy({ ...base, includesVat: false, price, tax }).hint).toBe(
            'No incluye el IVA: el del producto se suma a este precio al cobrar.',
        );
    });

    it('keeps what a service says and names its base price', () => {
        expect(salePriceCopy({ isService: true, variablePrice: true, includesVat: true, price: 0, tax: '' })).toEqual({
            label: 'Precio base (IVA incluido)',
            hint: 'Referencia: el vendedor puede modificarlo en cada venta.',
        });
        expect(salePriceCopy({ isService: true, variablePrice: false, includesVat: false, price: 0, tax: '' })).toEqual({
            label: 'Precio base (sin IVA)',
            hint: 'Precio fijo aplicado en el POS.',
        });
    });
});
