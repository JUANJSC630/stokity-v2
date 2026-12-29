import { formatDay } from '@/components/batches/expiry-meta';
import { SearchField } from '@/components/common/search-field';
import { usePermissions } from '@/hooks/use-permissions';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { useState } from 'react';

interface TracedSale {
    id: number;
    code: string;
    date: string | null;
    status: string;
    deleted: boolean;
    client_id: number | null;
    client: string | null;
    phone: string | null;
    sold: number;
    returned: number;
}

/** Units that left the lot without a sale. */
interface OtherExit {
    id: number;
    date: string;
    label: string;
    detail: string | null;
    quantity: number;
}

interface TracedLot {
    id: number;
    batch_number: string;
    product_id: number;
    product: string;
    supplier: string | null;
    expires_at: string | null;
    received: number;
    remaining: number;
    sales: TracedSale[];
    other_exits: OtherExit[];
}

interface Props {
    search: string;
    truncated: boolean;
    lots: TracedLot[];
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inicio', href: '/dashboard' },
    { title: 'Rastrear lote', href: '/batches/trace' },
];

const STATUS: Record<string, string> = {
    completed: 'Completada',
    cancelled: 'Devuelta',
    credit_pending: 'Crédito',
    pending: 'Pendiente',
};

function SaleCode({ sale }: { sale: TracedSale }) {
    const { can } = usePermissions();

    if (sale.deleted) {
        return can('sales.view_deleted') ? (
            <Link href={`/sales/deleted/${sale.id}`} className="font-mono font-semibold hover:underline">
                {sale.code}
            </Link>
        ) : (
            <span className="font-mono font-semibold">{sale.code}</span>
        );
    }

    return (
        <Link href={`/sales/${sale.id}`} className="font-mono font-semibold hover:underline">
            {sale.code}
        </Link>
    );
}

function LotCard({ lot }: { lot: TracedLot }) {
    const sold = lot.sales.reduce((sum, sale) => sum + sale.sold, 0);
    const returned = lot.sales.reduce((sum, sale) => sum + sale.returned, 0);
    const otherExits = lot.other_exits.reduce((sum, exit) => sum + exit.quantity, 0);
    const clients = new Set(lot.sales.map((sale) => sale.client_id).filter((id) => id !== null)).size;

    return (
        <section className="break-inside-avoid overflow-hidden rounded-2xl border border-border/60 bg-card">
            <header className="flex flex-wrap items-start justify-between gap-3 border-b border-border/40 px-5 py-4">
                <div className="min-w-0">
                    <Link href={`/products/${lot.product_id}`} className="block truncate text-base font-bold hover:underline">
                        {lot.product}
                    </Link>
                    <p className="mt-0.5 font-mono text-sm text-muted-foreground">
                        Lote {lot.batch_number}
                        {lot.expires_at ? ` · vence ${formatDay(lot.expires_at)}` : ' · sin fecha'}
                        {lot.supplier ? ` · ${lot.supplier}` : ''}
                    </p>
                </div>
                <dl className="flex gap-5 text-right text-sm">
                    <div>
                        <dt className="text-xs text-muted-foreground">Recibidas</dt>
                        <dd className="font-semibold tabular-nums">{lot.received}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-muted-foreground">Vendidas</dt>
                        <dd className="font-semibold tabular-nums">{sold - returned}</dd>
                    </div>
                    {otherExits > 0 && (
                        <div>
                            <dt className="text-xs text-muted-foreground">Bajas y ajustes</dt>
                            <dd className="font-semibold tabular-nums">{otherExits}</dd>
                        </div>
                    )}
                    <div>
                        <dt className="text-xs text-muted-foreground">Quedan</dt>
                        <dd className="font-semibold tabular-nums">{lot.remaining}</dd>
                    </div>
                </dl>
            </header>

            {lot.sales.length === 0 ? (
                <p className="px-5 py-4 text-sm text-muted-foreground">Ninguna venta registrada de este lote.</p>
            ) : (
                <>
                    <p className="px-5 pt-3 text-xs text-muted-foreground">
                        {lot.sales.length} {lot.sales.length === 1 ? 'venta' : 'ventas'}
                        {clients > 0 && ` · ${clients} ${clients === 1 ? 'cliente identificado' : 'clientes identificados'}`}
                        {returned > 0 && ` · ${returned} ${returned === 1 ? 'devuelta' : 'devueltas'}`}
                    </p>
                    <div className="overflow-x-auto px-5 pb-3">
                        <table className="w-full min-w-[560px] text-sm">
                            <thead>
                                <tr className="text-left text-xs text-muted-foreground uppercase">
                                    <th className="py-2 pr-3 font-medium">Venta</th>
                                    <th className="py-2 pr-3 font-medium">Fecha</th>
                                    <th className="py-2 pr-3 font-medium">Cliente</th>
                                    <th className="py-2 pr-3 text-right font-medium">Vendidas</th>
                                    <th className="py-2 text-right font-medium">Devueltas</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border/40">
                                {lot.sales.map((sale) => (
                                    <tr key={sale.id}>
                                        <td className="py-2.5 pr-3">
                                            <SaleCode sale={sale} />
                                            {(sale.deleted || sale.status !== 'completed') && (
                                                <span className="ml-2 text-xs text-muted-foreground">
                                                    {sale.deleted ? 'Anulada' : (STATUS[sale.status] ?? sale.status)}
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-2.5 pr-3 whitespace-nowrap">{sale.date ? formatDay(sale.date) : '—'}</td>
                                        <td className="py-2.5 pr-3">
                                            {sale.client ?? <span className="text-muted-foreground">Consumidor final</span>}
                                            {sale.phone && <span className="block text-xs text-muted-foreground tabular-nums">{sale.phone}</span>}
                                        </td>
                                        <td className="py-2.5 pr-3 text-right font-semibold tabular-nums">{sale.sold}</td>
                                        <td className="py-2.5 text-right tabular-nums">{sale.returned > 0 ? sale.returned : '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </>
            )}

            {lot.other_exits.length > 0 && (
                <div className="border-t border-border/40 px-5 py-3">
                    <h3 className="text-xs text-muted-foreground">Salidas sin venta: bajas, devoluciones al proveedor y ajustes</h3>
                    <ul className="mt-1 divide-y divide-border/40 text-sm">
                        {lot.other_exits.map((exit) => (
                            <li key={exit.id} className="flex items-baseline justify-between gap-3 py-2">
                                <span className="min-w-0">
                                    {exit.label} <span className="text-muted-foreground">· {formatDay(exit.date)}</span>
                                    {exit.detail && <span className="block text-xs text-muted-foreground">{exit.detail}</span>}
                                </span>
                                <span className="font-semibold tabular-nums">{exit.quantity}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}

/**
 * "¿Qué ventas tocaron el lote X?" for a recall (optional "batches" module,
 * option "traceability"): each lot matching the number, with the sales it
 * went into, the client and what came back.
 */
export default function Trace({ search, truncated, lots }: Props) {
    const [query, setQuery] = useState(search);

    const go = (value: string) => router.get('/batches/trace', value.trim() ? { search: value.trim() } : {}, { preserveState: true, replace: true });
    const submit = () => go(query);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Rastrear lote" />
            <div className="flex flex-col gap-6 p-4 sm:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">Rastrear lote</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Escribe el número de lote (o su comienzo) para ver en qué ventas salió y a qué clientes, por ejemplo ante un retiro del
                            mercado.
                        </p>
                    </div>
                    {lots.length > 0 && (
                        <button
                            type="button"
                            onClick={() => window.print()}
                            className="flex h-11 touch-target items-center gap-2 rounded-xl border border-border/60 bg-card px-4 text-sm font-medium hover:bg-muted sm:h-10 print:hidden"
                        >
                            <Printer className="size-4" aria-hidden="true" />
                            Imprimir
                        </button>
                    )}
                </div>

                <div className="max-w-md print:hidden">
                    <SearchField
                        id="trace-search"
                        label="Número de lote"
                        placeholder="Número de lote"
                        value={query}
                        onChange={setQuery}
                        onSubmit={submit}
                        onScan={(code) => {
                            setQuery(code);
                            go(code);
                        }}
                        scanLabel="Buscar un lote con la cámara"
                    />
                </div>

                {search !== '' && lots.length === 0 && (
                    <p className="rounded-2xl border border-dashed border-border p-6 text-center text-sm text-muted-foreground">
                        No hay lotes que empiecen por «{search}».
                    </p>
                )}

                {lots.map((lot) => (
                    <LotCard key={lot.id} lot={lot} />
                ))}

                {truncated && <p className="text-xs text-muted-foreground">Se muestran los primeros 20 lotes; escribe el número más completo.</p>}

                <p className="rounded-2xl border border-dashed border-border p-4 text-[13px] text-muted-foreground print:hidden">
                    Solo aparecen las ventas hechas con el módulo de lotes encendido. Las unidades vendidas desde «sin lote» no quedan asociadas a
                    ningún lote.
                </p>
            </div>
        </AppLayout>
    );
}
