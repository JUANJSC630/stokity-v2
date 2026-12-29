import { formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';

/** Expiry traffic light of the optional "batches" module (App\Services\Batches\ExpiryTrafficLight). */
export type ExpiryBand = 'expired' | 'red' | 'yellow' | 'green' | 'none';

export type ExpiryActionType = 'withdraw' | 'return' | 'return_late' | 'push_sales' | 'sell_first' | 'watch' | 'watch_pace' | 'none';

export interface ExpiryAction {
    type: ExpiryActionType;
    deadline: string | null;
}

/** What the catalog and the POS get per product (ProductController::attachExpiry). */
export interface ProductExpiry {
    band: ExpiryBand;
    days: number | null;
    next_batch: string | null;
    next_band: ExpiryBand | null;
    next_days: number | null;
    expired_units: number;
    sellable_stock: number;
}

export const BAND: Record<ExpiryBand, { label: string; dot: string; chip: string; text: string; bar: string }> = {
    expired: {
        label: 'Vencido',
        dot: 'bg-zinc-700',
        chip: 'bg-zinc-800 text-white dark:bg-zinc-200 dark:text-zinc-900',
        text: 'text-zinc-800 dark:text-zinc-200',
        bar: 'bg-zinc-700',
    },
    red: {
        label: 'Rojo',
        dot: 'bg-red-600',
        chip: 'bg-red-100 text-red-700 dark:bg-red-950/50 dark:text-red-300',
        text: 'text-red-700 dark:text-red-400',
        bar: 'bg-red-600',
    },
    yellow: {
        label: 'Amarillo',
        dot: 'bg-amber-500',
        chip: 'bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300',
        text: 'text-amber-700 dark:text-amber-400',
        bar: 'bg-amber-500',
    },
    green: {
        label: 'Verde',
        dot: 'bg-green-600',
        chip: 'bg-green-100 text-green-800 dark:bg-green-950/50 dark:text-green-300',
        text: 'text-green-700 dark:text-green-400',
        bar: 'bg-green-600',
    },
    none: { label: 'Sin fecha', dot: 'bg-zinc-300', chip: 'bg-muted text-muted-foreground', text: 'text-muted-foreground', bar: 'bg-zinc-300' },
};

/** Units a sale may take: what the server says is available (net of credits in "Reservado"), else the stock without expired lots. */
export const sellableStock = (product: { stock: number; available_stock?: number | null; expiry?: ProductExpiry | null }): number =>
    product.available_stock ?? product.expiry?.sellable_stock ?? product.stock;

/** A Y-m-d calendar date shown as in the rest of the app, read as noon in Bogotá so it never shifts a day. */
export const formatDay = (day: string): string => formatDate(`${day}T12:00:00-05:00`);

/** "Venció hace 4 d", "Vence hoy", "Vence en 41 d", "Vence en 9 meses". */
export function daysLabel(days: number | null): string {
    if (days === null) return 'Sin fecha';
    if (days < 0) return `Venció hace ${Math.abs(days)} d`;
    if (days === 0) return 'Vence hoy';
    if (days <= 120) return `Vence en ${days} d`;
    const months = Math.round(days / 30);
    return `Vence en ${months} meses`;
}

/** The concrete next step for a lot, as text. */
export function actionLabel(action: ExpiryAction): { title: string; hint: string } {
    const deadline = action.deadline ? formatDay(action.deadline) : '';
    switch (action.type) {
        case 'withdraw':
            return { title: 'Retirar del estante', hint: 'Ya no se puede vender: dar de baja o devolver' };
        case 'return':
            return { title: `Devolver antes del ${deadline}`, hint: 'Plazo de devolución del proveedor' };
        case 'return_late':
            return { title: 'Plazo de devolución vencido', hint: `Era hasta el ${deadline}: priorizar la venta` };
        case 'push_sales':
            return { title: 'Priorizar venta', hint: 'Sin plazo de devolución registrado' };
        case 'sell_first':
            return { title: 'Vender primero', hint: 'Alcanza a venderse a este ritmo' };
        case 'watch':
            return { title: 'Vigilar', hint: 'Alcanza a venderse a este ritmo' };
        case 'watch_pace':
            return { title: 'Vigilar', hint: 'A este ritmo no alcanza a venderse' };
        default:
            return { title: 'Sin acción', hint: '' };
    }
}

export function ExpiryChip({ band, days, className }: { band: ExpiryBand; days: number | null; className?: string }) {
    return (
        <span
            className={cn(
                'inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap',
                BAND[band].chip,
                className,
            )}
        >
            {daysLabel(days)}
        </span>
    );
}
