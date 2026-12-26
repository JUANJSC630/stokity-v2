import { act, renderHook } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { useControlledDispensing } from '../use-controlled-dispensing';

const controlled = { product: { control: { requires_prescription: true, is_controlled: true } } };
const prescriptionOnly = { product: { control: { requires_prescription: true, is_controlled: false } } };

describe('useControlledDispensing', () => {
    it('asks and sends nothing for a cart with nothing controlled', () => {
        const { result } = renderHook(() => useControlledDispensing([prescriptionOnly, { product: {} }]));

        expect(result.current.needed).toBe(false);
        expect(result.current.missing(false)).toBeNull();
        expect(result.current.payload).toEqual({});
    });

    it('needs the client first and then the prescription', () => {
        const { result } = renderHook(() => useControlledDispensing([controlled]));

        expect(result.current.missing(false)).toMatch(/elige al cliente/);
        expect(result.current.missing(true)).toMatch(/número de la fórmula/);
        act(() => result.current.set('prescription_number', 'RX-1'));
        expect(result.current.missing(true)).toBeNull();
        expect(result.current.payload).toEqual({ dispensing: { prescription_number: 'RX-1', prescriber_name: '' } });
    });

    it('forgets the prescription once the controlled product leaves the cart', () => {
        const { result, rerender } = renderHook(({ cart }) => useControlledDispensing(cart), {
            initialProps: { cart: [controlled] as Parameters<typeof useControlledDispensing>[0] },
        });
        act(() => result.current.set('prescription_number', 'RX-1'));

        rerender({ cart: [] });
        rerender({ cart: [controlled] });

        expect(result.current.prescription_number).toBe('');
    });
});
