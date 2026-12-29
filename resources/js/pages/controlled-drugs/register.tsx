import PaginationFooter from '@/components/common/PaginationFooter';
import { SearchField } from '@/components/common/search-field';
import { DateField } from '@/components/reports/report-parts';
import { usePermissions } from '@/hooks/use-permissions';
import AppLayout from '@/layouts/app-layout';
import { formatDateOnly, formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useState } from 'react';

interface Entry {
    id: number;
    dispensed_at: string;
    product: string;
    lots: { batch_number: string; expires_at: string | null; quantity: number }[];
    quantity: number;
    returned: number;
    annulled_at: string | null;
    patient: string;
    document: string;
    prescription: string;
    prescriber: string | null;
    sale: { id: number | null; code: string; deleted: boolean };
    user: string | null;
    branch: string | null;
}

interface Filters {
    search: string | null;
    date_from: string | null;
    date_to: string | null;
}

interface Props {
    entries: {
        data: Entry[];
        links: { label: string; url: string | null }[];
        current_page: number;
        from: number;
        to: number;
        total: number;
        last_page: number;
    };
    filters: Filters;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Control especial', href: '/controlled-drugs/register' }];

/** Only what is set, so the address stays short. */
const query = (filters: Filters) => Object.fromEntries(Object.entries(filters).filter(([, value]) => value)) as Record<string, string>;

function EntryCard({ entry }: { entry: Entry }) {
    const { can } = usePermissions();

    return (
        <li className="flex flex-col gap-3 rounded-2xl border border-border/60 bg-card p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="font-semibold break-words">
                        {entry.product} <span className="font-normal text-muted-foreground">× {entry.quantity}</span>
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {formatDateTime(entry.dispensed_at)}
                        {entry.branch && ` · ${entry.branch}`}
                    </p>
                </div>
                <div className="flex flex-wrap gap-1.5">
                    {entry.returned > 0 && (
                        <span className="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                            Devuelto: {entry.returned}
                        </span>
                    )}
                    {entry.annulled_at && (
                        <span className="rounded-full bg-red-50 px-2.5 py-1 text-xs font-medium text-red-700 dark:bg-red-950/40 dark:text-red-300">
                            Venta eliminada
                        </span>
                    )}
                </div>
            </div>
            <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2 lg:grid-cols-4">
                <div className="min-w-0">
                    <dt className="text-xs text-muted-foreground">Cliente</dt>
                    <dd className="break-words">
                        {entry.patient} · {entry.document}
                    </dd>
                </div>
                <div className="min-w-0">
                    <dt className="text-xs text-muted-foreground">Fórmula</dt>
                    <dd className="break-words">
                        {entry.prescription}
                        {entry.prescriber && ` · ${entry.prescriber}`}
                    </dd>
                </div>
                <div className="min-w-0">
                    <dt className="text-xs text-muted-foreground">Venta</dt>
                    <dd className="break-words">
                        {entry.sale.id && !entry.sale.deleted && can('sales.view') ? (
                            <Link href={route('sales.show', entry.sale.id)} className="font-mono underline underline-offset-2">
                                {entry.sale.code}
                            </Link>
                        ) : (
                            <span className="font-mono">{entry.sale.code}</span>
                        )}
                        {entry.user && ` · ${entry.user}`}
                    </dd>
                </div>
                {entry.lots.length > 0 && (
                    <div className="min-w-0">
                        <dt className="text-xs text-muted-foreground">Lotes</dt>
                        <dd className="break-words">
                            {entry.lots
                                .map(
                                    (lot) =>
                                        `${lot.batch_number} × ${lot.quantity}${lot.expires_at ? ` (vence ${formatDateOnly(lot.expires_at)})` : ''}`,
                                )
                                .join(', ')}
                        </dd>
                    </div>
                )}
            </dl>
        </li>
    );
}

/** Register of the controlled products that were handed over (optional "controlled_drugs" module). Read only. */
export default function ControlledDrugsRegister({ entries, filters }: Props) {
    const [search, setSearch] = useState(filters.search ?? '');
    const go = (change: Partial<Filters>) =>
        router.get(route('controlled-drugs.register'), query({ ...filters, search, ...change }), { preserveState: true, preserveScroll: true });
    const filtered = Object.keys(query(filters)).length > 0;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Registro de control especial" />
            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight">Registro de control especial</h1>
                        <p className="mt-1 max-w-prose text-sm text-muted-foreground">
                            Cada entrega de un producto de control especial, con quien lo recibió y su fórmula. Contiene datos de salud: compártelo
                            solo con quien deba verlo.
                        </p>
                    </div>
                    <a
                        href={route('controlled-drugs.register.export', query(filters))}
                        className="inline-flex h-11 touch-target items-center gap-2 rounded-xl border border-border/60 bg-card px-4 text-sm font-medium hover:bg-muted sm:h-10"
                    >
                        <Download className="size-4" aria-hidden="true" />
                        Exportar CSV
                    </a>
                </header>

                <div className="grid items-end gap-3 sm:grid-cols-[1fr_10rem_10rem]">
                    <SearchField
                        id="register-search"
                        label="Buscar en el registro"
                        placeholder="Cliente, documento, fórmula, producto o venta"
                        value={search}
                        onChange={setSearch}
                        onSubmit={() => go({ search })}
                    />
                    <DateField id="register-from" label="Desde" value={filters.date_from ?? ''} onChange={(value) => go({ date_from: value })} />
                    <DateField id="register-to" label="Hasta" value={filters.date_to ?? ''} onChange={(value) => go({ date_to: value })} />
                </div>

                {entries.data.length === 0 ? (
                    <p className="rounded-2xl border border-dashed border-border/60 p-8 text-center text-sm text-muted-foreground">
                        {filtered ? 'Ninguna entrega coincide con lo que buscas.' : 'Todavía no se ha vendido ningún producto de control especial.'}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {entries.data.map((entry) => (
                            <EntryCard key={entry.id} entry={entry} />
                        ))}
                    </ul>
                )}
                <PaginationFooter data={{ ...entries, resourceLabel: 'entregas' }} />
            </div>
        </AppLayout>
    );
}
