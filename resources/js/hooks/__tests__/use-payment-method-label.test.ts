import { renderHook } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { usePaymentMethodLabel } from '../use-payment-method-label';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

const label = (code: string | null | undefined) => renderHook(() => usePaymentMethodLabel()).result.current(code);

describe('usePaymentMethodLabel', () => {
    beforeEach(() => {
        page.props = {};
    });

    it('says the name the business gave the method', () => {
        page.props = { paymentMethodNames: { nequi: 'Nequi Principal', bold_qr: 'QR Bold' } };

        expect(label('nequi')).toBe('Nequi Principal');
        expect(label('bold_qr')).toBe('QR Bold');
    });

    it('never shows a bare code for the usual methods', () => {
        expect(label('bank_transfer')).toBe('Transferencia');
        expect(label('nequi')).toBe('Nequi');
        expect(label('cash')).toBe('Efectivo');
    });

    it('makes an unknown code readable', () => {
        expect(label('otro_banco')).toBe('Otro banco');
        expect(label(null)).toBe('—');
    });
});
