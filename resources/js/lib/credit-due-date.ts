import { toDateInput } from '@/lib/format';

export type CreditDueDateType = 'layaway' | 'installments' | 'due_date' | 'hold';

/** What is wrong with the deadline of a credit, or null when it can be sent. Only "Fecha acordada" cannot go without one. */
export function creditDueDateError(type: CreditDueDateType, dueDate: string, today: string = toDateInput()): string | null {
    if (type === 'due_date' && dueDate === '') {
        return 'Indica la fecha límite de pago del crédito.';
    }
    if ((type === 'due_date' || type === 'installments') && dueDate !== '' && dueDate < today) {
        return 'La fecha límite de pago no puede ser anterior a hoy.';
    }

    return null;
}
