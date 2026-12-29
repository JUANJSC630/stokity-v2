import { describe, expect, it } from 'vitest';
import { creditDueDateError } from '../credit-due-date';

const TODAY = '2026-12-29';

describe('creditDueDateError', () => {
    it('asks for the date of an agreed-date credit', () => {
        expect(creditDueDateError('due_date', '', TODAY)).toBe('Indica la fecha límite de pago del crédito.');
    });

    it('accepts today and later days', () => {
        expect(creditDueDateError('due_date', TODAY, TODAY)).toBeNull();
        expect(creditDueDateError('due_date', '2027-01-15', TODAY)).toBeNull();
    });

    it('refuses yesterday', () => {
        expect(creditDueDateError('due_date', '2026-12-28', TODAY)).toBe('La fecha límite de pago no puede ser anterior a hoy.');
        expect(creditDueDateError('installments', '2026-12-28', TODAY)).toBe('La fecha límite de pago no puede ser anterior a hoy.');
    });

    it('does not require a date for installments, layaway or hold', () => {
        expect(creditDueDateError('installments', '', TODAY)).toBeNull();
        expect(creditDueDateError('layaway', '', TODAY)).toBeNull();
        expect(creditDueDateError('hold', '', TODAY)).toBeNull();
    });
});
