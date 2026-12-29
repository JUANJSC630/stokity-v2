import { describe, expect, it } from 'vitest';
import { addMonthsToDay, creditDueDateError, dueDateForType, dueDateToSend } from '../credit-due-date';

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

describe('addMonthsToDay', () => {
    it('adds calendar months to the day it is given, across the year', () => {
        expect(addMonthsToDay(3, '2026-12-29')).toBe('2027-03-29');
        expect(addMonthsToDay(12, '2026-12-29')).toBe('2027-12-29');
        expect(addMonthsToDay(24, '2026-02-10')).toBe('2028-02-10');
    });

    it('lands on the last day of a shorter month instead of spilling into the next', () => {
        expect(addMonthsToDay(1, '2026-01-31')).toBe('2026-02-28');
        expect(addMonthsToDay(1, '2028-01-31')).toBe('2028-02-29');
        expect(addMonthsToDay(6, '2026-08-31')).toBe('2027-02-28');
    });
});

describe('dueDateForType', () => {
    it('proposes a date only for installments, and clears it for every other type', () => {
        expect(dueDateForType('installments', 3, '2026-12-29')).toBe('2027-03-29');
        expect(dueDateForType('due_date', 3, '2026-12-29')).toBe('');
        expect(dueDateForType('layaway', 3, '2026-12-29')).toBe('');
        expect(dueDateForType('hold', 3, '2026-12-29')).toBe('');
    });
});

describe('dueDateToSend', () => {
    it('sends the date only for the types that use it', () => {
        expect(dueDateToSend('due_date', '2027-01-15')).toBe('2027-01-15');
        expect(dueDateToSend('installments', '2027-01-15')).toBe('2027-01-15');
        expect(dueDateToSend('layaway', '2027-01-15')).toBeNull();
        expect(dueDateToSend('hold', '2027-01-15')).toBeNull();
        expect(dueDateToSend('due_date', '')).toBeNull();
    });
});
