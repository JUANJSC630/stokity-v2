import { formatDateOnly } from '@/lib/format';

export type ReportPeriod = 'today' | 'yesterday' | 'current' | 'last' | 'custom' | 'manual';

export interface PeriodRange {
    from: string;
    to: string;
}

const STORAGE_KEY = 'stokity_report_period';
const REMEMBERED: ReportPeriod[] = ['today', 'yesterday', 'current', 'last'];

const businessToday = (): string => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());

/** yyyy-mm-dd of a calendar day (toISOString would shift it by the time-zone offset). */
const calendarDate = (year: number, month: number, day: number): string => {
    const date = new Date(year, month, day);
    const pad = (value: number) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};

/** The dates of a period, or null when they are the ones the user types (or no month was picked yet). */
export function periodRange(period: ReportPeriod, customMonth = '', today: string = businessToday()): PeriodRange | null {
    const [year, month, day] = today.split('-').map(Number);

    switch (period) {
        case 'today':
            return { from: today, to: today };
        case 'yesterday': {
            const yesterday = calendarDate(year, month - 1, day - 1);
            return { from: yesterday, to: yesterday };
        }
        case 'current':
            return { from: calendarDate(year, month - 1, 1), to: calendarDate(year, month, 0) };
        case 'last':
            return { from: calendarDate(year, month - 2, 1), to: calendarDate(year, month - 1, 0) };
        case 'custom': {
            if (!customMonth) return null;
            const [customYear, customMonthNumber] = customMonth.split('-').map(Number);
            return { from: calendarDate(customYear, customMonthNumber - 1, 1), to: calendarDate(customYear, customMonthNumber, 0) };
        }
        default:
            return null;
    }
}

/** Which period the applied dates are, so the selector never says something else than the data on screen. */
export function periodOf(from = '', to = '', today: string = businessToday()): { period: ReportPeriod; customMonth: string } {
    if (!from && !to) return { period: 'current', customMonth: '' };

    const matches = (range: PeriodRange | null) => range?.from === from && range?.to === to;
    const preset = REMEMBERED.find((period) => matches(periodRange(period, '', today)));
    if (preset) return { period: preset, customMonth: '' };

    const month = from.slice(0, 7);
    return matches(periodRange('custom', month, today)) ? { period: 'custom', customMonth: month } : { period: 'manual', customMonth: '' };
}

export function rememberPeriod(period: ReportPeriod): void {
    if (!REMEMBERED.includes(period)) return;
    try {
        localStorage.setItem(STORAGE_KEY, period);
    } catch {
        // Private windows may refuse storage; the period is simply not remembered.
    }
}

export function rememberedPeriod(): ReportPeriod | null {
    try {
        return REMEMBERED.find((period) => period === localStorage.getItem(STORAGE_KEY)) ?? null;
    } catch {
        return null;
    }
}

/** "1 de nov de 2026 – 30 de nov de 2026", or a single date when both are the same day. */
export function formatRange(from: string, to: string): string {
    return from === to ? formatDateOnly(from) : `${formatDateOnly(from)} – ${formatDateOnly(to)}`;
}
