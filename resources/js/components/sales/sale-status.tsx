import { formatCurrency } from '@/lib/format';
import { cn } from '@/lib/utils';
import { CheckCircle2, Clock, CreditCard, RotateCcw, XCircle, type LucideIcon } from 'lucide-react';

export type SaleStatus = 'completed' | 'pending' | 'cancelled' | 'credit_pending';

interface StatusStyle {
    label: string;
    icon: LucideIcon;
    /** Soft pill: tinted background, readable text in light and dark. */
    pill: string;
    /** Round marker shown at the start of a list row. */
    marker: string;
}

const STATUS_STYLES: Record<SaleStatus | 'returned' | 'partially_returned', StatusStyle> = {
    completed: {
        label: 'Completada',
        icon: CheckCircle2,
        pill: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-400',
        marker: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-400',
    },
    pending: {
        label: 'Pendiente',
        icon: Clock,
        pill: 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-400',
        marker: 'bg-amber-100 text-amber-700 dark:bg-amber-950/50 dark:text-amber-400',
    },
    cancelled: {
        label: 'Cancelada',
        icon: XCircle,
        pill: 'bg-red-50 text-red-600 dark:bg-red-950/40 dark:text-red-400',
        marker: 'bg-red-100 text-red-600 dark:bg-red-950/50 dark:text-red-400',
    },
    /** A sale returned in full: the server marks it «cancelled», but the money came in and went back. */
    returned: {
        label: 'Devuelta',
        icon: RotateCcw,
        pill: 'bg-orange-50 text-orange-700 dark:bg-orange-950/40 dark:text-orange-400',
        marker: 'bg-orange-100 text-orange-700 dark:bg-orange-950/50 dark:text-orange-400',
    },
    partially_returned: {
        label: 'Devolución parcial',
        icon: RotateCcw,
        pill: 'bg-orange-50 text-orange-700 dark:bg-orange-950/40 dark:text-orange-400',
        marker: 'bg-orange-100 text-orange-700 dark:bg-orange-950/50 dark:text-orange-400',
    },
    credit_pending: {
        label: 'Crédito pendiente',
        icon: CreditCard,
        pill: 'bg-blue-50 text-blue-700 dark:bg-blue-950/40 dark:text-blue-400',
        marker: 'bg-blue-100 text-blue-700 dark:bg-blue-950/50 dark:text-blue-400',
    },
};

const FALLBACK: StatusStyle = {
    label: '',
    icon: Clock,
    pill: 'bg-muted text-muted-foreground',
    marker: 'bg-muted text-muted-foreground',
};

export const SALE_STATUS_OPTIONS: { value: 'all' | SaleStatus; label: string }[] = [
    { value: 'all', label: 'Todas' },
    { value: 'completed', label: 'Completadas' },
    { value: 'pending', label: 'Pendientes' },
    { value: 'credit_pending', label: 'Crédito' },
    { value: 'cancelled', label: 'Canceladas' },
];

const PAYMENT_METHOD_LABELS: Record<string, string> = {
    cash: 'Efectivo',
    efectivo: 'Efectivo',
    credit_card: 'Tarjeta de crédito',
    debit_card: 'Tarjeta débito',
    transfer: 'Transferencia',
    bank_transfer: 'Transferencia',
    transferencia: 'Transferencia',
    nequi: 'Nequi',
    daviplata: 'DaviPlata',
    credito: 'Crédito',
    other: 'Otro',
};

/** Sales created from a credit are administered from Créditos: the server refuses to edit them and sends the user back. */
export function isCreditLinked(sale: { credit_sale_id?: number | null }): boolean {
    return Boolean(sale.credit_sale_id);
}

export const CREDIT_LINKED_MESSAGE = 'Esta venta está vinculada a un crédito. Adminístrala desde el módulo de créditos.';

/** A payment method without the names of the business at hand; in a component, prefer usePaymentMethodLabel(). */
export function paymentMethodLabel(method: string | null | undefined): string {
    if (!method) return '—';

    const spaced = method.replace(/_/g, ' ');

    return PAYMENT_METHOD_LABELS[method] ?? spaced.charAt(0).toUpperCase() + spaced.slice(1);
}

export function saleStatusStyle(status: string): StatusStyle {
    return STATUS_STYLES[status as SaleStatus] ?? { ...FALLBACK, label: status };
}

/** Money given back on a sale's returns, as a number (the server may send a decimal string). */
export function returnedAmount(sale: { returned_total?: number | string | null }): number {
    return Number(sale.returned_total ?? 0) || 0;
}

/** The status to show: a sale returned in full reads «Devuelta» instead of «Cancelada». */
export function displayStatus(sale: { status: string; returned_total?: number | string | null }): string {
    return sale.status === 'cancelled' && returnedAmount(sale) > 0 ? 'returned' : sale.status;
}

/**
 * What a sale is worth after its returns, with what was sold and given back underneath, so the
 * number never reads as the original total when part of it was returned.
 */
export function SaleAmount({ total, returned, className }: { total: number | string; returned: number; className?: string }) {
    const sold = Number(total) || 0;
    if (returned <= 0) {
        return <span className={cn('tabular-nums', className)}>{formatCurrency(sold)}</span>;
    }

    return (
        <span className="flex flex-col items-end leading-tight">
            <span className={cn('tabular-nums', className)}>{formatCurrency(Math.max(0, sold - returned))}</span>
            <span className="text-[11px] font-normal whitespace-nowrap text-muted-foreground tabular-nums">
                Vendido {formatCurrency(sold)} · <span className="text-red-600 dark:text-red-400">devuelto {formatCurrency(returned)}</span>
            </span>
        </span>
    );
}

export function SaleStatusPill({ status, className }: { status: string; className?: string }) {
    const style = saleStatusStyle(status);
    const Icon = style.icon;

    return (
        <span className={cn('inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium whitespace-nowrap', style.pill, className)}>
            <Icon className="size-3.5" aria-hidden="true" />
            {style.label}
        </span>
    );
}

export function SaleStatusMarker({ status }: { status: string }) {
    const style = saleStatusStyle(status);
    const Icon = style.icon;

    return (
        <span aria-hidden="true" className={cn('flex size-11 shrink-0 items-center justify-center rounded-xl', style.marker)}>
            <Icon className="size-5" />
        </span>
    );
}
