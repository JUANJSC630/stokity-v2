import { actionLabel, BAND, daysLabel, formatDay, type ExpiryAction, type ExpiryBand } from '@/components/batches/expiry-meta';
import { WriteOffDialog, type WriteOffLot } from '@/components/batches/write-off-dialog';
import { SearchField } from '@/components/common/search-field';
import { SELECT_TRIGGER } from '@/components/sales/form-fields';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useModules } from '@/hooks/use-modules';
import { usePermissions } from '@/hooks/use-permissions';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { Download, Printer, Search } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';

type Band = Exclude<ExpiryBand, 'none'>;

export interface ExpiryRow {
    id: number;
    product_id: number;
    product: string;
    batch_number: string;
    supplier: string | null;
    expires_at: string | null;
    band: ExpiryBand;
    days: number | null;
    remaining: number;
    value: number;
    weekly_pace: number;
    unsold: number;
    return_deadline: string | null;
    action: ExpiryAction;
}

interface BandTotals {
    lots: number;
    units: number;
    value: number;
    returns_due: number;
    will_not_sell: number;
}

export type ExpirySummary = Record<Band, BandTotals> & { total?: number; returns_due: number; will_not_sell: number };

interface Props {
    rows: ExpiryRow[];
    truncated: boolean;
    summary: ExpirySummary;
    months: { month: string; value: number; band: Band }[];
    thresholds: { red: number; yellow: number };
    suppliers: { id: number; name: string }[];
    filters: { band: Band | null; supplier: number | null; search: string | null };
    today: string;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inicio', href: '/dashboard' },
    { title: 'Vencimientos', href: '/batches/expiring' },
];

const BANDS: Band[] = ['expired', 'red', 'yellow', 'green'];

const MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

const compact = (value: number): string => (value >= 1000 ? `$${Math.round(value / 1000)}k` : value > 0 ? formatCurrency(value) : '—');

/** "A este ritmo": how fast it sells and what will be left when it expires. */
function paceText(row: ExpiryRow): { pace: string; risk: string; tone: string } {
    const pace = row.weekly_pace > 0 ? `Vende ~${row.weekly_pace.toLocaleString('es-CO')} por semana` : 'Sin ventas en 90 días';
    if (row.band === 'expired') return { pace, risk: 'No se puede vender', tone: BAND.expired.text };
    if (row.days === null) return { pace, risk: 'Sin fecha: no se puede estimar', tone: BAND.none.text };
    if (row.unsold > 0)
        return { pace, risk: `~${row.unsold} no alcanzarán a venderse`, tone: row.band === 'green' ? BAND.yellow.text : BAND[row.band].text };
    return { pace, risk: 'Se alcanza a vender', tone: BAND.green.text };
}

const SEARCH_DEBOUNCE_MS = 300;

export default function Expiring({ rows, truncated, summary, months, thresholds, suppliers, filters, today }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const [writingOff, setWritingOff] = useState<WriteOffLot | null>(null);
    const { can } = usePermissions();
    const { moduleEnabled } = useModules();
    const canWriteOff = can('batches.write_off');
    const tracesSales = moduleEnabled('batches.traceability') && can('sales.view');

    const latest = useRef({ search, filters });
    const pending = useRef<ReturnType<typeof setTimeout> | null>(null);
    const lastSentSearch = useRef((filters.search ?? '').trim());
    const inFlight = useRef<string[]>([]);

    useEffect(() => {
        latest.current = { search, filters };
    });

    const cancelPending = useCallback(() => {
        if (pending.current !== null) {
            clearTimeout(pending.current);
            pending.current = null;
        }
    }, []);

    const visit = useCallback(
        (next: Partial<Props['filters']>) => {
            cancelPending();
            const query = { ...latest.current.filters, search: latest.current.search.trim() || null, ...next };
            const sent = (query.search ?? '').trim();
            if (sent !== lastSentSearch.current) {
                inFlight.current.push(sent.toLowerCase());
            }
            lastSentSearch.current = sent;
            router.get('/batches/expiring', Object.fromEntries(Object.entries(query).filter(([, value]) => value !== null && value !== '')), {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            });
        },
        [cancelPending],
    );

    useEffect(() => {
        const term = search.trim();
        if (term === lastSentSearch.current) {
            return;
        }
        pending.current = setTimeout(() => visit({ search: term || null }), SEARCH_DEBOUNCE_MS);
        return cancelPending;
    }, [search, visit, cancelPending]);

    // The server's filters changed without this box asking (clear filters, back button): show them.
    // The answer to one of our own requests, or any answer while the user has text not sent yet, is left alone.
    useEffect(() => {
        const incoming = (filters.search ?? '').trim();
        const answered = inFlight.current.indexOf(incoming.toLowerCase());
        if (answered >= 0) {
            inFlight.current.splice(0, answered + 1);
            return;
        }
        if (incoming.toLowerCase() === lastSentSearch.current.toLowerCase()) {
            return;
        }
        if (latest.current.search.trim() !== lastSentSearch.current) {
            return;
        }
        cancelPending();
        inFlight.current = [];
        lastSentSearch.current = incoming;
        setSearch(incoming);
    }, [filters.search, cancelPending]);

    const exportQuery = new URLSearchParams(
        Object.entries({ band: filters.band, supplier: filters.supplier, search: filters.search }).flatMap(([key, value]) =>
            value === null || value === '' ? [] : [[key, String(value)]],
        ),
    ).toString();

    const totalLots = summary.total ?? BANDS.reduce((sum, band) => sum + summary[band].lots, 0);
    const atRisk = months.reduce((sum, month) => sum + month.value, 0);
    const maxMonth = Math.max(1, ...months.map((month) => month.value));

    const cards: { band: Band; range: string; follow: string }[] = [
        { band: 'expired', range: 'ya vencieron', follow: summary.expired.lots > 0 ? 'Retirar y dar de baja' : 'Nada vencido' },
        {
            band: 'red',
            range: `≤ ${thresholds.red} días`,
            follow: summary.red.returns_due > 0 ? `${summary.red.returns_due} con devolución por gestionar` : 'Vender primero',
        },
        {
            band: 'yellow',
            range: `${thresholds.red + 1}–${thresholds.yellow} días`,
            follow: summary.yellow.will_not_sell > 0 ? `${summary.yellow.will_not_sell} no alcanzan a venderse` : 'Vigilar',
        },
        { band: 'green', range: `> ${thresholds.yellow} días`, follow: 'Sin acción' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Vencimientos" />
            <div className="flex flex-col gap-6 p-4 sm:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">Vencimientos</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Revisión al {formatDay(today)} · regla del negocio: rojo ≤ {thresholds.red} días, amarillo {thresholds.red + 1}–
                            {thresholds.yellow} (un proveedor puede tener la suya)
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {tracesSales && (
                            <Link
                                href="/batches/trace"
                                className="flex h-11 items-center gap-2 rounded-xl border border-border/60 bg-card px-4 text-sm font-medium hover:bg-muted sm:h-10"
                            >
                                <Search className="size-4" aria-hidden="true" />
                                Rastrear lote
                            </Link>
                        )}
                        <Link
                            href={`/batches/expiring/shelf${filters.supplier ? `?supplier=${filters.supplier}` : ''}`}
                            className="flex h-11 items-center gap-2 rounded-xl border border-border/60 bg-card px-4 text-sm font-medium hover:bg-muted sm:h-10"
                        >
                            <Printer className="size-4" aria-hidden="true" />
                            Lista para revisar estantería
                        </Link>
                        <a
                            href={`/batches/expiring/export${exportQuery ? `?${exportQuery}` : ''}`}
                            className="flex h-11 items-center gap-2 rounded-xl border border-border/60 bg-card px-4 text-sm font-medium hover:bg-muted sm:h-10"
                        >
                            <Download className="size-4" aria-hidden="true" />
                            Exportar CSV
                        </a>
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {cards.map(({ band, range, follow }) => (
                        <button
                            key={band}
                            type="button"
                            onClick={() => visit({ band: filters.band === band ? null : band })}
                            aria-pressed={filters.band === band}
                            className={cn(
                                'relative flex flex-col gap-2 overflow-hidden rounded-2xl border border-border/60 bg-card p-4 pl-5 text-left transition-colors hover:bg-muted/40',
                                filters.band === band && 'ring-2 ring-foreground/70',
                            )}
                        >
                            <span className={cn('absolute inset-y-0 left-0 w-1.5', BAND[band].bar)} aria-hidden="true" />
                            <span className="flex items-center justify-between gap-2 text-xs">
                                <span className="flex items-center gap-2 font-semibold">
                                    <span className={cn('size-2.5 rounded-full', BAND[band].dot)} aria-hidden="true" />
                                    {BAND[band].label === 'Vencido' ? 'Vencidos' : BAND[band].label}
                                </span>
                                <span className="text-muted-foreground">{range}</span>
                            </span>
                            <span className="text-2xl font-bold tracking-tight tabular-nums">
                                {summary[band].lots} {summary[band].lots === 1 ? 'lote' : 'lotes'}
                            </span>
                            <span className="text-sm text-muted-foreground tabular-nums">
                                {summary[band].units} unidades · {formatCurrency(summary[band].value)}
                            </span>
                            <span className={cn('text-xs font-semibold', BAND[band].text)}>{follow}</span>
                        </button>
                    ))}
                </div>

                <section className="flex flex-col gap-3 rounded-2xl border border-border/60 bg-card p-5">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <h2 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                Valor en riesgo · próximos 12 meses
                            </h2>
                            <p className="mt-1 text-sm text-muted-foreground">Costo de lo que vence cada mes, con el color que tiene hoy.</p>
                        </div>
                        <p className="text-sm">
                            <b className="tabular-nums">{formatCurrency(atRisk)}</b>
                        </p>
                    </div>
                    <div className="overflow-x-auto">
                        <div className="grid h-44 min-w-[560px] grid-cols-12 items-end gap-2" role="img" aria-label="Valor que vence cada mes">
                            {months.map((month) => {
                                const [, monthIndex] = month.month.split('-');
                                return (
                                    <div key={month.month} className="flex h-full flex-col items-center justify-end gap-1.5">
                                        <span className="text-[11px] font-semibold text-muted-foreground tabular-nums">{compact(month.value)}</span>
                                        <span
                                            className={cn('w-full max-w-12 rounded-t-md', BAND[month.band].bar)}
                                            style={{ height: `${Math.max(4, Math.round((month.value / maxMonth) * 112))}px` }}
                                        />
                                        <span className="text-[11px] text-muted-foreground">{MONTHS[Number(monthIndex) - 1]}</span>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </section>

                <section className="overflow-hidden rounded-2xl border border-border/60 bg-card">
                    <div className="flex flex-wrap items-center gap-3 border-b border-border/40 p-4">
                        <h2 className="mr-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">Lotes por atender</h2>
                        <div className="flex flex-wrap gap-1.5">
                            <button
                                type="button"
                                onClick={() => visit({ band: null })}
                                className={cn(
                                    'h-9 rounded-full px-3 text-sm font-medium',
                                    filters.band === null ? 'bg-foreground text-background' : 'border border-border/60',
                                )}
                            >
                                Todos {totalLots}
                            </button>
                            {BANDS.map((band) => (
                                <button
                                    key={band}
                                    type="button"
                                    onClick={() => visit({ band })}
                                    className={cn(
                                        'flex h-9 items-center gap-1.5 rounded-full px-3 text-sm',
                                        filters.band === band ? 'bg-foreground text-background' : 'border border-border/60',
                                    )}
                                >
                                    <span className={cn('size-2 rounded-full', BAND[band].dot)} aria-hidden="true" />
                                    {band === 'expired' ? 'Vencidos' : BAND[band].label} {summary[band].lots}
                                </button>
                            ))}
                        </div>
                        <div className="flex flex-1 flex-wrap justify-end gap-2">
                            {suppliers.length > 0 && (
                                <div className="w-full sm:w-52">
                                    <Select
                                        value={filters.supplier ? String(filters.supplier) : 'all'}
                                        onValueChange={(value) => visit({ supplier: value === 'all' ? null : Number(value) })}
                                    >
                                        <SelectTrigger aria-label="Proveedor" className={SELECT_TRIGGER}>
                                            <SelectValue placeholder="Proveedor" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="all">Todos los proveedores</SelectItem>
                                            {suppliers.map((supplier) => (
                                                <SelectItem key={supplier.id} value={String(supplier.id)}>
                                                    {supplier.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            )}
                            <div className="w-full sm:w-64">
                                <SearchField
                                    id="expiry-search"
                                    label="Buscar producto o lote"
                                    placeholder="Buscar producto o lote…"
                                    value={search}
                                    onChange={setSearch}
                                    onSubmit={() => visit({ search: search.trim() || null })}
                                    onScan={(code) => {
                                        setSearch(code);
                                        visit({ search: code });
                                    }}
                                    scanLabel="Buscar un producto o lote con la cámara"
                                />
                            </div>
                        </div>
                    </div>

                    {rows.length === 0 ? (
                        <p className="px-6 py-10 text-center text-sm text-muted-foreground">
                            No hay lotes con estos filtros. Los lotes se registran con el <b>Lote</b> y la fecha <b>Vence</b> de cada ingreso.
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[980px] text-sm">
                                <thead>
                                    <tr className="text-left text-[11px] tracking-wide text-muted-foreground uppercase">
                                        <th className="px-5 py-3 font-semibold">Producto · lote</th>
                                        <th className="px-3 py-3 font-semibold">Vence</th>
                                        <th className="px-3 py-3 text-right font-semibold">Quedan</th>
                                        <th className="px-3 py-3 font-semibold">A este ritmo</th>
                                        <th className="px-3 py-3 text-right font-semibold">Valor</th>
                                        <th className="px-5 py-3 font-semibold">Qué hacer</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border/40">
                                    {rows.map((row) => {
                                        const pace = paceText(row);
                                        const action = actionLabel(row.action);
                                        return (
                                            <tr key={row.id}>
                                                <td className="px-5 py-3">
                                                    <div className="flex items-center gap-3">
                                                        <span
                                                            className={cn('h-9 w-1 shrink-0 rounded-full', BAND[row.band].bar)}
                                                            aria-hidden="true"
                                                        />
                                                        <div className="min-w-0">
                                                            <Link
                                                                href={`/products/${row.product_id}`}
                                                                className="block truncate font-semibold hover:underline"
                                                            >
                                                                {row.product}
                                                            </Link>
                                                            <span className="block truncate font-mono text-xs text-muted-foreground">
                                                                Lote {row.batch_number}
                                                                {row.supplier ? ` · ${row.supplier}` : ''}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="px-3 py-3 whitespace-nowrap">
                                                    <span
                                                        className={cn(
                                                            'inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold',
                                                            BAND[row.band].chip,
                                                        )}
                                                    >
                                                        {daysLabel(row.days)}
                                                    </span>
                                                    {row.expires_at && (
                                                        <span className="mt-1 block text-xs text-muted-foreground">{formatDay(row.expires_at)}</span>
                                                    )}
                                                </td>
                                                <td className="px-3 py-3 text-right font-semibold tabular-nums">{row.remaining}</td>
                                                <td className="px-3 py-3">
                                                    <span className="block text-[13px]">{pace.pace}</span>
                                                    <span className={cn('block text-xs font-semibold', pace.tone)}>{pace.risk}</span>
                                                </td>
                                                <td className="px-3 py-3 text-right whitespace-nowrap tabular-nums">{formatCurrency(row.value)}</td>
                                                <td className="px-5 py-3">
                                                    <span className="block text-[13px] font-semibold">{action.title}</span>
                                                    {action.hint && <span className="block text-xs text-muted-foreground">{action.hint}</span>}
                                                    {canWriteOff && ['withdraw', 'return', 'return_late'].includes(row.action.type) && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setWritingOff({
                                                                    id: row.id,
                                                                    batch_number: row.batch_number,
                                                                    remaining: row.remaining,
                                                                    expired: row.band === 'expired',
                                                                })
                                                            }
                                                            className="mt-1.5 inline-flex h-9 items-center rounded-lg border border-red-200 px-3 text-xs font-medium text-red-700 hover:bg-red-50 dark:border-red-900 dark:text-red-300 dark:hover:bg-red-950/40"
                                                        >
                                                            Dar de baja
                                                        </button>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {truncated && (
                        <p className="border-t border-border/40 px-5 py-3 text-xs text-muted-foreground">
                            Se muestran los primeros 300 lotes; usa los filtros o el CSV.
                        </p>
                    )}
                </section>

                <div className="grid gap-3 md:grid-cols-3">
                    <p className="rounded-2xl border border-dashed border-border p-4 text-[13px] text-muted-foreground">
                        <b className="text-foreground">«A este ritmo»</b> usa las ventas de los últimos 90 días del producto: si al vencer van a
                        sobrar unidades, se avisa aunque el lote siga en amarillo o verde.
                    </p>
                    <p className="rounded-2xl border border-dashed border-border p-4 text-[13px] text-muted-foreground">
                        <b className="text-foreground">«Devolver antes del…»</b> sale del plazo de devolución que tenga registrado el proveedor. Sin
                        plazo, la acción es priorizar la venta.
                    </p>
                    <p className="rounded-2xl border border-dashed border-border p-4 text-[13px] text-muted-foreground">
                        <b className="text-foreground">«Valor»</b> es lo que queda del lote por su costo de compra: lo que se pierde si vence sin
                        venderse ni devolverse.
                    </p>
                </div>
            </div>
            {canWriteOff && <WriteOffDialog lot={writingOff} onClose={() => setWritingOff(null)} />}
        </AppLayout>
    );
}
