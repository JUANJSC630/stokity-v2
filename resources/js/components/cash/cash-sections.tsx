import { Section } from '@/components/sales/form-fields';
import { cn } from '@/lib/utils';
import { type ReactNode } from 'react';
import { MovementKind, formatCOP } from './cash-meta';

export interface SalesRow {
    method: string;
    name: string;
    count: number;
    total?: number;
}

/** Sales of a shift by payment method; a blind cashier sees only the counts. */
export function SalesByMethod({
    title,
    rows,
    isBlind,
    totalLabel,
    total,
}: {
    title: string;
    rows: SalesRow[];
    isBlind: boolean;
    totalLabel: string;
    total: number;
}) {
    return (
        <Section title={title}>
            {rows.length === 0 ? (
                <p className="px-5 pb-5 text-sm text-muted-foreground">Sin ventas en este turno</p>
            ) : (
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-y border-border/60 text-[11px] tracking-wide text-muted-foreground uppercase">
                            <th scope="col" className="px-5 py-2.5 text-left font-medium">
                                Método
                            </th>
                            <th scope="col" className="px-3 py-2.5 text-center font-medium">
                                # Ventas
                            </th>
                            {!isBlind && (
                                <th scope="col" className="px-5 py-2.5 text-right font-medium">
                                    Total
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-border/40">
                        {rows.map((row) => (
                            <tr key={row.method}>
                                <td className="px-5 py-3">{row.name}</td>
                                <td className="px-3 py-3 text-center tabular-nums">{row.count}</td>
                                {!isBlind && <td className="px-5 py-3 text-right font-semibold tabular-nums">{formatCOP(row.total ?? 0)}</td>}
                            </tr>
                        ))}
                        {!isBlind && (
                            <tr className="border-t-2 border-border font-bold">
                                <td className="px-5 py-3">{totalLabel}</td>
                                <td />
                                <td className="px-5 py-3 text-right text-green-700 tabular-nums dark:text-green-300">{formatCOP(total)}</td>
                            </tr>
                        )}
                    </tbody>
                </table>
            )}
        </Section>
    );
}

export interface RefundsByGroup {
    cash: number;
    card: number;
    transfer: number;
    other: number;
}

const REFUND_LABELS = { card: 'Devuelto por tarjeta', transfer: 'Devuelto por transferencia', other: 'Devuelto por otros métodos' } as const;

/** Refunds of sales that were not paid in cash: they do not touch the drawer, but they do change what the card terminal must add up to. */
export function NonCashRefunds({ refunds }: { refunds: RefundsByGroup | null }) {
    const rows = (Object.keys(REFUND_LABELS) as Array<keyof typeof REFUND_LABELS>).filter((group) => Number(refunds?.[group] ?? 0) > 0);

    if (rows.length === 0) return null;

    return (
        <Section title="Devoluciones por otros métodos" description="No salen del efectivo de la caja, pero se restan de lo cobrado por cada método">
            <dl className="divide-y divide-border/40 border-t border-border/60">
                {rows.map((group) => (
                    <div key={group} className="flex justify-between gap-3 px-5 py-3 text-sm">
                        <dt>{REFUND_LABELS[group]}</dt>
                        <dd className="font-semibold text-red-600 tabular-nums dark:text-red-400">-{formatCOP(refunds?.[group] ?? 0)}</dd>
                    </div>
                ))}
            </dl>
        </Section>
    );
}

/** Abonos taken during the shift by payment method; a blind cashier sees only how many. */
export function CreditPaymentsByMethod({ rows, isBlind }: { rows: SalesRow[]; isBlind: boolean }) {
    if (rows.length === 0) return null;

    return (
        <Section
            title="Abonos de crédito"
            description="Los pagados en efectivo ya están en los movimientos de la caja; los demás no entran al efectivo"
        >
            <dl className="divide-y divide-border/40 border-t border-border/60">
                {rows.map((row) => (
                    <div key={row.method} className="flex justify-between gap-3 px-5 py-3 text-sm">
                        <dt>
                            {row.name}{' '}
                            <span className="text-muted-foreground">
                                · {row.count} {row.count === 1 ? 'abono' : 'abonos'}
                            </span>
                        </dt>
                        {!isBlind && <dd className="font-semibold tabular-nums">{formatCOP(row.total ?? 0)}</dd>}
                    </div>
                ))}
            </dl>
        </Section>
    );
}

export interface ManualMovement {
    id: number;
    type: string;
    concept: string;
    amount?: number;
    notes?: string | null;
    user?: { id: number; name: string };
}

/** Cash put in or taken out by hand during the shift; the detail line is the cashier (history) or the note (close form). */
export function ManualMovements({
    movements,
    isBlind,
    detail,
    footer,
}: {
    movements: ManualMovement[];
    isBlind: boolean;
    detail: 'user' | 'notes';
    footer?: ReactNode;
}) {
    return (
        <Section title="Movimientos manuales">
            <ul className="divide-y divide-border/40 border-t border-border/60">
                {movements.map((m) => (
                    <li key={m.id} className="flex items-center justify-between gap-3 px-5 py-3 text-sm">
                        <div className="min-w-0">
                            <MovementKind type={m.type} /> <span className="ml-1">{m.concept}</span>
                            {detail === 'user' && m.user && <span className="text-xs text-muted-foreground"> · {m.user.name}</span>}
                            {detail === 'notes' && m.notes && <span className="text-xs text-muted-foreground"> · {m.notes}</span>}
                        </div>
                        {!isBlind && (
                            <span
                                className={cn(
                                    'shrink-0 font-semibold tabular-nums',
                                    m.type === 'cash_in' ? 'text-green-700 dark:text-green-400' : 'text-red-600 dark:text-red-400',
                                )}
                            >
                                {m.type === 'cash_in' ? '+' : '-'}
                                {formatCOP(m.amount ?? 0)}
                            </span>
                        )}
                    </li>
                ))}
            </ul>
            {footer}
        </Section>
    );
}
