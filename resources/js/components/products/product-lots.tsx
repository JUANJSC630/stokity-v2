import { Section } from '@/components/sales/form-fields';
import { formatDate } from '@/lib/format';

export interface ProductLot {
    id: number;
    batch_number: string;
    expires_at: string | null;
    quantity_received: number;
    quantity_remaining: number;
    supplier: string | null;
    received_at: string;
}

export interface ProductLots {
    items: ProductLot[];
    unassigned: number;
}

/** A Y-m-d calendar date, read as noon in Bogotá so no browser time zone can move it to another day. */
const formatDay = (day: string): string => formatDate(`${day}T12:00:00-05:00`);

/** Today's calendar date in Bogotá (the business day), as Y-m-d. */
export const bogotaToday = (): string => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());

const isExpired = (day: string | null, today: string): boolean => day !== null && day < today;

/**
 * The product's lots in the order they are sold from, and the units not under
 * any lot (optional "batches" module).
 */
export function ProductLotsSection({ lots, today = bogotaToday() }: { lots: ProductLots; today?: string }) {
    return (
        <Section title="Lotes">
            {lots.items.length === 0 ? (
                <p className="px-5 pb-3 text-sm text-muted-foreground">
                    Sin lotes registrados. Registra el lote y el vencimiento al hacer un <b>Ingreso</b> en Movimientos de Stock.
                </p>
            ) : (
                <div className="overflow-x-auto px-5 pb-2">
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="text-left text-xs text-muted-foreground uppercase">
                                <th className="py-2 pr-3 font-medium">Lote</th>
                                <th className="py-2 pr-3 font-medium">Vence</th>
                                <th className="py-2 pr-3 text-right font-medium">Quedan</th>
                                <th className="py-2 font-medium">Proveedor</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border/50">
                            {lots.items.map((lot) => (
                                <tr key={lot.id}>
                                    <td className="py-2.5 pr-3 font-mono">{lot.batch_number}</td>
                                    <td className="py-2.5 pr-3 whitespace-nowrap">
                                        {lot.expires_at ? formatDay(lot.expires_at) : 'Sin fecha'}
                                        {isExpired(lot.expires_at, today) && (
                                            <span className="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-semibold text-red-700 dark:bg-red-950/50 dark:text-red-300">
                                                Vencido
                                            </span>
                                        )}
                                    </td>
                                    <td className="py-2.5 pr-3 text-right font-semibold tabular-nums">
                                        {lot.quantity_remaining}
                                        <span className="font-normal text-muted-foreground"> / {lot.quantity_received}</span>
                                    </td>
                                    <td className="py-2.5 text-muted-foreground">{lot.supplier ?? '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <p className="border-t border-border/50 px-5 py-3 text-sm text-muted-foreground">
                Sin lote: <span className="font-semibold text-foreground tabular-nums">{lots.unassigned}</span> unidades
            </p>
        </Section>
    );
}
