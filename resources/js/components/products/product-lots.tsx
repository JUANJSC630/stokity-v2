import { actionLabel, BAND, ExpiryChip, formatDay, type ExpiryAction, type ExpiryBand } from '@/components/batches/expiry-meta';
import { WriteOffDialog, type WriteOffLot } from '@/components/batches/write-off-dialog';
import { Section } from '@/components/sales/form-fields';
import { useModules } from '@/hooks/use-modules';
import { usePermissions } from '@/hooks/use-permissions';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { useState } from 'react';

export interface ProductLot {
    id: number;
    batch_number: string;
    expires_at: string | null;
    quantity_received: number;
    quantity_remaining: number;
    supplier: string | null;
    received_at: string;
    /** Only present while the expiry traffic light ("expiry_alerts") is on. */
    band?: ExpiryBand;
    days?: number | null;
    action?: ExpiryAction;
}

export interface ProductLots {
    items: ProductLot[];
    unassigned: number;
}

/** Today's calendar date in Bogotá (the business day), as Y-m-d. */
export const bogotaToday = (): string => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Bogota' }).format(new Date());

const isExpired = (day: string | null, today: string): boolean => day !== null && day < today;

/** Most urgent first, to colour a marker shared by several lots. */
const URGENCY: ExpiryBand[] = ['expired', 'red', 'yellow', 'green', 'none'];

/** Days the timeline spans, from today. */
const TIMELINE_DAYS = 540;

/** Each dated lot placed on an 18-month line, coloured by its band. Lots at the same spot share one marker. */
function LotTimeline({ lots }: { lots: ProductLot[] }) {
    const position = (days: number): number => Math.min(100, Math.max(0, (days / TIMELINE_DAYS) * 100));

    const groups = lots
        .filter((lot) => lot.band && lot.days !== null && lot.days !== undefined)
        .sort((a, b) => (a.days ?? 0) - (b.days ?? 0))
        .reduce<{ at: number; band: ExpiryBand; names: string[]; ids: number[] }[]>((acc, lot) => {
            const at = position(lot.days ?? 0);
            const band = lot.band ?? 'none';
            const last = acc[acc.length - 1];
            // Within 1.5 % of the line the labels would collide: one marker, all names, most urgent colour.
            if (last && at - last.at < 1.5) {
                last.names.push(lot.batch_number);
                last.ids.push(lot.id);
                if (URGENCY.indexOf(band) < URGENCY.indexOf(last.band)) last.band = band;
            } else {
                acc.push({ at, band, names: [lot.batch_number], ids: [lot.id] });
            }
            return acc;
        }, []);
    if (groups.length === 0) return null;

    // Labels near an edge align inwards so they are never cut; neighbours alternate rows so they never overlap.
    const anchor = (percent: number): string => (percent < 8 ? 'translate-x-0' : percent > 92 ? '-translate-x-full' : '-translate-x-1/2');

    return (
        <div className="relative mx-5 mb-4 h-[4.5rem]" role="img" aria-label="Línea de tiempo de vencimiento de los lotes">
            <div className="absolute inset-x-0 top-6 h-2 rounded-full bg-muted" />
            <span className="absolute top-0 left-0 text-[11px] text-muted-foreground">hoy</span>
            <span className="absolute top-0 right-0 text-[11px] text-muted-foreground">+ 18 meses</span>
            {groups.map((group, index) => (
                <span
                    key={`label-${group.ids.join('-')}`}
                    className={cn(
                        'absolute text-[11px] font-bold whitespace-nowrap',
                        index % 2 === 0 ? 'top-9' : 'top-[3.25rem]',
                        anchor(group.at),
                        BAND[group.band].text,
                    )}
                    style={{ left: `${group.at}%` }}
                >
                    ▲ {group.names.join(', ')}
                </span>
            ))}
            {groups.map((group) => (
                <span
                    key={`dot-${group.ids.join('-')}`}
                    className={cn('absolute top-5 size-4 -translate-x-1/2 rounded-full border-2 border-card', BAND[group.band].dot)}
                    style={{ left: `${group.at}%` }}
                />
            ))}
        </div>
    );
}

/**
 * The product's lots in the order they are sold from, and the units not under
 * any lot (optional "batches" module). With the expiry traffic light on, each
 * lot shows its colour, what to do with it and where it sits on a timeline;
 * with "traceability" a link to the sales it went into, and with "write_off"
 * a button to take units out of it.
 */
export function ProductLotsSection({ lots, today = bogotaToday() }: { lots: ProductLots; today?: string }) {
    const withTraffic = lots.items.some((lot) => lot.band !== undefined);
    const { can } = usePermissions();
    const { moduleEnabled } = useModules();
    const canWriteOff = can('batches.write_off');
    const tracesSales = moduleEnabled('batches.traceability') && can('sales.view');
    const withActions = canWriteOff || tracesSales;
    const [writingOff, setWritingOff] = useState<WriteOffLot | null>(null);

    return (
        <Section title="Lotes">
            {lots.items.length === 0 ? (
                <p className="px-5 pb-3 text-sm text-muted-foreground">
                    Sin lotes registrados. Registra el lote y el vencimiento al hacer un <b>Ingreso</b> en Movimientos de Stock.
                </p>
            ) : (
                <>
                    {withTraffic && <LotTimeline lots={lots.items} />}
                    <div className="overflow-x-auto px-5 pb-2">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left text-xs text-muted-foreground uppercase">
                                    <th className="py-2 pr-3 font-medium">Lote</th>
                                    <th className="py-2 pr-3 font-medium">Vence</th>
                                    <th className="py-2 pr-3 text-right font-medium">Quedan</th>
                                    <th className="py-2 pr-3 font-medium">Proveedor</th>
                                    {withTraffic && <th className="py-2 pr-3 font-medium">Qué hacer</th>}
                                    {withActions && (
                                        <th className="py-2 font-medium">
                                            <span className="sr-only">Acciones</span>
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border/50">
                                {lots.items.map((lot) => (
                                    <tr key={lot.id}>
                                        <td className="py-2.5 pr-3 font-mono">{lot.batch_number}</td>
                                        <td className="py-2.5 pr-3 whitespace-nowrap">
                                            {lot.band ? (
                                                <span className="flex flex-col items-start gap-1">
                                                    <ExpiryChip band={lot.band} days={lot.days ?? null} />
                                                    {lot.expires_at && (
                                                        <span className="text-xs text-muted-foreground">{formatDay(lot.expires_at)}</span>
                                                    )}
                                                </span>
                                            ) : (
                                                <>
                                                    {lot.expires_at ? formatDay(lot.expires_at) : 'Sin fecha'}
                                                    {isExpired(lot.expires_at, today) && (
                                                        <span className="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-[11px] font-semibold text-red-700 dark:bg-red-950/50 dark:text-red-300">
                                                            Vencido
                                                        </span>
                                                    )}
                                                </>
                                            )}
                                        </td>
                                        <td className="py-2.5 pr-3 text-right font-semibold tabular-nums">
                                            {lot.quantity_remaining}
                                            <span className="font-normal text-muted-foreground"> / {lot.quantity_received}</span>
                                        </td>
                                        <td className="py-2.5 pr-3 text-muted-foreground">{lot.supplier ?? '—'}</td>
                                        {withTraffic && (
                                            <td className="py-2.5 pr-3 text-[13px]">{lot.action ? actionLabel(lot.action).title : '—'}</td>
                                        )}
                                        {withActions && (
                                            <td className="py-2.5 text-right whitespace-nowrap">
                                                <span className="inline-flex gap-2">
                                                    {tracesSales && (
                                                        <Link
                                                            href={`/batches/trace?search=${encodeURIComponent(lot.batch_number)}`}
                                                            className="inline-flex h-9 items-center rounded-lg border border-border/60 px-3 text-xs font-medium hover:bg-muted"
                                                        >
                                                            Ventas
                                                        </Link>
                                                    )}
                                                    {canWriteOff && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setWritingOff({
                                                                    id: lot.id,
                                                                    batch_number: lot.batch_number,
                                                                    remaining: lot.quantity_remaining,
                                                                    expired: lot.band === 'expired' || isExpired(lot.expires_at, today),
                                                                })
                                                            }
                                                            className="inline-flex h-9 items-center rounded-lg border border-red-200 px-3 text-xs font-medium text-red-700 hover:bg-red-50 dark:border-red-900 dark:text-red-300 dark:hover:bg-red-950/40"
                                                        >
                                                            Dar de baja
                                                        </button>
                                                    )}
                                                </span>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
            <p className="border-t border-border/50 px-5 py-3 text-sm text-muted-foreground">
                Sin lote: <span className="font-semibold text-foreground tabular-nums">{lots.unassigned}</span> unidades
            </p>
            {canWriteOff && <WriteOffDialog lot={writingOff} onClose={() => setWritingOff(null)} />}
        </Section>
    );
}
