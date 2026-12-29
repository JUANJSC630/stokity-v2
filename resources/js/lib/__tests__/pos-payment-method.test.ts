import { afterEach, describe, expect, it, vi } from 'vitest';
import { cyclePaymentMethod, paymentMethodKey, readPaymentMethod, writePaymentMethod } from '../pos-payment-method';

afterEach(() => {
    localStorage.clear();
    vi.restoreAllMocks();
});

describe('remembered payment method', () => {
    it('keeps one per business, user and branch', () => {
        expect(paymentMethodKey({ id: 7, tenant_id: 2 }, '3')).not.toBe(paymentMethodKey({ id: 8, tenant_id: 2 }, '3'));
        expect(paymentMethodKey({ id: 7, tenant_id: 2 }, '3')).not.toBe(paymentMethodKey({ id: 7, tenant_id: 2 }, '4'));
        expect(paymentMethodKey({ id: 7, tenant_id: 2 }, '3')).not.toBe(paymentMethodKey({ id: 7, tenant_id: 5 }, '3'));
    });

    it('writes and reads it back, and forgets it when written empty', () => {
        writePaymentMethod('k', 'nequi');
        expect(readPaymentMethod('k')).toBe('nequi');
        writePaymentMethod('k', '');
        expect(readPaymentMethod('k')).toBe('');
    });

    it('reads an empty method when nothing was saved', () => {
        expect(readPaymentMethod('nothing')).toBe('');
    });

    it('does not fail when the storage throws', () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('blocked');
        });

        expect(readPaymentMethod('k')).toBe('');
        expect(() => writePaymentMethod('k', 'cash')).not.toThrow();
    });
});

describe('cyclePaymentMethod', () => {
    const codes = ['cash', 'nequi', 'card'];

    it('goes forward and wraps around', () => {
        expect(cyclePaymentMethod(codes, 'cash', 1)).toBe('nequi');
        expect(cyclePaymentMethod(codes, 'card', 1)).toBe('cash');
    });

    it('goes back and wraps around', () => {
        expect(cyclePaymentMethod(codes, 'nequi', -1)).toBe('cash');
        expect(cyclePaymentMethod(codes, 'cash', -1)).toBe('card');
    });

    it('starts from the first (or last) when the current one is not listed', () => {
        expect(cyclePaymentMethod(codes, 'old', 1)).toBe('cash');
        expect(cyclePaymentMethod(codes, '', -1)).toBe('card');
    });

    it('stays on the only method and gives nothing when there are none', () => {
        expect(cyclePaymentMethod(['cash'], 'cash', 1)).toBe('cash');
        expect(cyclePaymentMethod([], 'cash', 1)).toBeNull();
    });
});
