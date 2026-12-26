import { actionLabel, BAND, daysLabel, formatDay, type ExpiryAction, type ExpiryBand } from '@/components/batches/expiry-meta';
import { TableScroll } from '@/components/ui/table-scroll';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';

interface ShelfRow {
    id: number;
    product: string;
    batch_number: string;
    supplier: string | null;
    expires_at: string | null;
    days: number | null;
    remaining: number;
    action: ExpiryAction;
}

interface Props {
    groups: { band: Exclude<ExpiryBand, 'none' | 'green'>; rows: ShelfRow[] }[];
    today: string;
}

const TITLES: Record<string, string> = {
    expired: 'Retirar ya (vencidos)',
    red: 'Rótulo rojo',
    yellow: 'Rótulo amarillo',
};

/**
 * Printable list for the monthly shelf review of the expiry traffic light
 * (optional "batches" module): what to withdraw and which lots to label red
 * or yellow, with a box to tick while going through the shelves.
 */
export default function ShelfList({ groups, today }: Props) {
    const empty = groups.every((group) => group.rows.length === 0);

    return (
        <>
            <Head title="Lista para revisar estantería" />
            <div className="mx-auto flex max-w-4xl flex-col gap-6 bg-white p-6 text-zinc-900 print:max-w-none print:p-0">
                <div className="flex flex-wrap items-center justify-between gap-3 print:hidden">
                    <Link
                        href="/batches/expiring"
                        className="flex h-11 items-center gap-2 rounded-xl border border-zinc-200 px-4 text-sm font-medium hover:bg-zinc-50"
                    >
                        <ArrowLeft className="size-4" aria-hidden="true" />
                        Volver a Vencimientos
                    </Link>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="flex h-11 items-center gap-2 rounded-xl bg-zinc-900 px-4 text-sm font-medium text-white hover:bg-zinc-800"
                    >
                        <Printer className="size-4" aria-hidden="true" />
                        Imprimir
                    </button>
                </div>

                <header>
                    <h1 className="text-2xl font-bold">Revisión de vencimientos en estantería</h1>
                    <p className="text-sm text-zinc-600">
                        {formatDay(today)} · Marca cada casilla al retirar el producto o pegar el rótulo de color.
                    </p>
                </header>

                {empty && <p className="text-sm text-zinc-600">No hay lotes vencidos, en rojo ni en amarillo.</p>}

                {groups
                    .filter((group) => group.rows.length > 0)
                    .map((group) => (
                        <section key={group.band} className="break-inside-avoid">
                            <h2 className="mb-2 flex items-center gap-2 text-base font-bold">
                                <span
                                    className={cn('size-3 rounded-full print:border print:border-zinc-900', BAND[group.band].dot)}
                                    aria-hidden="true"
                                />
                                {TITLES[group.band]} · {group.rows.length}
                            </h2>
                            <TableScroll className="print:overflow-visible">
                                <table className="w-full border-collapse text-sm">
                                    <thead>
                                        <tr className="border-b-2 border-zinc-900 text-left text-xs uppercase">
                                            <th className="w-8 py-1.5" aria-label="Revisado"></th>
                                            <th className="py-1.5">Producto</th>
                                            <th className="py-1.5">Lote</th>
                                            <th className="py-1.5">Vence</th>
                                            <th className="py-1.5 text-right">Quedan</th>
                                            <th className="py-1.5 pl-4">Qué hacer</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {group.rows.map((row) => (
                                            <tr key={row.id} className="border-b border-zinc-200">
                                                <td className="py-2">
                                                    <span className="inline-block size-4 rounded-sm border-2 border-zinc-900" aria-hidden="true" />
                                                </td>
                                                <td className="py-2 font-medium">{row.product}</td>
                                                <td className="py-2 font-mono">{row.batch_number}</td>
                                                <td className="py-2 whitespace-nowrap">
                                                    {row.expires_at ? formatDay(row.expires_at) : '—'}{' '}
                                                    <span className="text-zinc-500">({daysLabel(row.days)})</span>
                                                </td>
                                                <td className="py-2 text-right tabular-nums">{row.remaining}</td>
                                                <td className="py-2 pl-4">{actionLabel(row.action).title}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </TableScroll>
                        </section>
                    ))}
            </div>
        </>
    );
}
