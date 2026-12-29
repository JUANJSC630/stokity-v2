import { describe, expect, it, vi } from 'vitest';
import {
    formatCurrency,
    formatDate,
    formatDateOnly,
    formatDateTime,
    formatDayMonth,
    formatPeriod,
    formatRelativeTime,
    formatTime,
    toDateInput,
    toDateTimeInput,
} from '../format';

describe('formatDate', () => {
    it('formats an ISO string', () => {
        const result = formatDate('2026-03-13T15:45:00Z');
        expect(result).toContain('13');
        expect(result).toContain('2026');
    });

    it('formats a Date object', () => {
        const result = formatDate(new Date('2026-03-13T15:45:00Z'));
        expect(result).toContain('13');
        expect(result).toContain('2026');
    });

    it('returns dash for null', () => {
        expect(formatDate(null)).toBe('—');
    });

    it('returns dash for undefined', () => {
        expect(formatDate(undefined)).toBe('—');
    });

    it('returns dash for invalid date string', () => {
        expect(formatDate('not-a-date')).toBe('—');
    });
});

describe('formatDateTime', () => {
    it('includes date and time parts', () => {
        const result = formatDateTime('2026-03-13T15:45:00Z');
        expect(result).toContain('13');
        expect(result).toContain('2026');
    });

    it('returns dash for null', () => {
        expect(formatDateTime(null)).toBe('—');
    });

    it('returns dash for invalid date', () => {
        expect(formatDateTime('invalid')).toBe('—');
    });
});

describe('formatTime', () => {
    it('returns a time string', () => {
        const result = formatTime('2026-03-13T15:45:00Z');
        // Should contain hour:minute pattern
        expect(result).toMatch(/\d{1,2}:\d{2}/);
    });

    it('returns dash for null', () => {
        expect(formatTime(null)).toBe('—');
    });

    it('returns dash for undefined', () => {
        expect(formatTime(undefined)).toBe('—');
    });
});

describe('formatCurrency', () => {
    it('formats 12500 as COP currency', () => {
        const result = formatCurrency(12500);
        // Colombian format: $ 12.500 or similar
        expect(result).toContain('12.500');
    });

    it('formats 0 as $ 0', () => {
        const result = formatCurrency(0);
        // Intl may use non-breaking space between $ and 0
        expect(result.replace(/\u00a0/g, ' ')).toBe('$ 0');
    });

    it('returns $ 0 for null', () => {
        expect(formatCurrency(null)).toBe('$ 0');
    });

    it('returns $ 0 for undefined', () => {
        expect(formatCurrency(undefined)).toBe('$ 0');
    });

    it('returns $ 0 for NaN', () => {
        expect(formatCurrency(NaN)).toBe('$ 0');
    });

    it('formats negative amounts', () => {
        const result = formatCurrency(-5000);
        expect(result).toContain('5.000');
    });

    it('formats large numbers with separators', () => {
        const result = formatCurrency(1500000);
        expect(result).toContain('1.500.000');
    });
});

describe('formatRelativeTime', () => {
    const now = new Date('2026-10-08T12:00:00Z');

    it('says "justo ahora" under a minute', () => {
        expect(formatRelativeTime('2026-10-08T11:59:40Z', now)).toBe('justo ahora');
    });

    it('formats minutes, hours, yesterday and days', () => {
        expect(formatRelativeTime('2026-10-08T11:35:00Z', now)).toBe('hace 25 min');
        expect(formatRelativeTime('2026-10-08T09:00:00Z', now)).toBe('hace 3 h');
        expect(formatRelativeTime('2026-10-07T08:00:00Z', now)).toBe('ayer');
        expect(formatRelativeTime('2026-10-01T12:00:00Z', now)).toBe('hace 7 días');
    });

    it('formats months after 30 days', () => {
        expect(formatRelativeTime('2026-09-01T12:00:00Z', now)).toBe('hace 1 mes');
        expect(formatRelativeTime('2026-08-01T12:00:00Z', now)).toBe('hace 2 meses');
    });

    it('falls back to the date after a year', () => {
        expect(formatRelativeTime('2025-08-01T12:00:00Z', now)).toContain('2025');
    });

    it('returns a dash for missing or invalid dates', () => {
        expect(formatRelativeTime(null, now)).toBe('—');
        expect(formatRelativeTime(undefined, now)).toBe('—');
        expect(formatRelativeTime('nope', now)).toBe('—');
    });
});

describe('formatDateOnly', () => {
    it('shows the calendar day as written, without shifting it by timezone', () => {
        expect(formatDateOnly('2026-10-08')).toContain('8');
        expect(formatDateOnly('2026-10-08')).toContain('2026');
        expect(formatDateOnly('2026-01-01')).toContain('1');
    });

    it('accepts a full timestamp but uses only its date part', () => {
        expect(formatDateOnly('2026-10-08T23:59:59-05:00')).toBe(formatDateOnly('2026-10-08'));
    });

    it('returns a dash for missing or invalid input', () => {
        expect(formatDateOnly(null)).toBe('—');
        expect(formatDateOnly(undefined)).toBe('—');
        expect(formatDateOnly('hoy')).toBe('—');
    });
});

describe('values of date fields', () => {
    it('gives the day and time of Bogotá', () => {
        expect(toDateInput('2026-12-24T17:59:27Z')).toBe('2026-12-24');
        expect(toDateTimeInput('2026-12-24T17:59:27Z')).toBe('2026-12-24T12:59');
        expect(toDateTimeInput('2026-12-24T05:00:00Z')).toBe('2026-12-24T00:00');
    });

    it('stays on the same day after 7 p. m., when it is already tomorrow in UTC', () => {
        vi.useFakeTimers({ now: new Date('2026-12-25T01:30:00Z') });

        expect(toDateInput()).toBe('2026-12-24');

        vi.useRealTimers();
    });
});

describe('formatPeriod', () => {
    it('writes a day, a month and a week the way the rest of the app writes dates', () => {
        expect(formatPeriod('2026-12-01', 'day')).toBe('1 de dic de 2026');
        expect(formatPeriod('2026-12', 'month')).toBe('dic de 2026');
        expect(formatPeriod('2026-12', 'week')).toBe('Semana 12 de 2026');
        expect(formatPeriod('2026', 'year')).toBe('2026');
        expect(formatPeriod('2027-00', 'week')).toBe('Días previos a la semana 1 de 2027');
        expect(formatPeriod('2026-53', 'week')).toBe('Semana 53 de 2026');
    });

    it('does not break on empty values or ones it does not know', () => {
        expect(formatPeriod(null)).toBe('—');
        expect(formatPeriod('')).toBe('—');
        expect(formatPeriod('mañana', 'day')).toBe('mañana');
        expect(formatPeriod('2026-13', 'month')).toBe('2026-13');
    });
});

describe('formatDayMonth', () => {
    it('keeps the calendar day of a date-only value, also in a browser behind or ahead of Bogota', () => {
        expect(formatDayMonth('2026-12-24')).toBe('24 de dic');
        expect(formatDayMonth('2026-12-24T00:00:00.000000Z')).toBe('24 de dic');
        expect(formatDayMonth('2026-01-01')).toBe('1 de ene');
    });

    it('does not break on empty or invalid values', () => {
        expect(formatDayMonth(null)).toBe('—');
        expect(formatDayMonth('mañana')).toBe('—');
    });
});
