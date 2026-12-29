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

/** "2027-03-28" for the day that is `months` calendar months after `today` (Bogotá), the 31st falling on the last day of a shorter month. */
export function addMonthsToDay(months: number, today: string = toDateInput()): string {
    const [year, month, day] = today.split('-').map(Number);
    const target = new Date(Date.UTC(year, month - 1 + months, 1));
    const lastDay = new Date(Date.UTC(target.getUTCFullYear(), target.getUTCMonth() + 1, 0)).getUTCDate();
    target.setUTCDate(Math.min(day, lastDay));

    return target.toISOString().slice(0, 10);
}

/** The deadline a form offers when the type changes: installments propose their last due date; no other type keeps a date from a previous choice. */
export function dueDateForType(type: CreditDueDateType, installments: number, today: string = toDateInput()): string {
    return type === 'installments' ? addMonthsToDay(installments, today) : '';
}

/** The deadline to send: only the types that use one send it. */
export function dueDateToSend(type: CreditDueDateType, dueDate: string): string | null {
    return (type === 'due_date' || type === 'installments') && dueDate !== '' ? dueDate : null;
}
