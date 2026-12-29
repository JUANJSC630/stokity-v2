import PaginationFooter from '@/components/common/PaginationFooter';
import { SearchField } from '@/components/common/search-field';
import { DocumentActions } from '@/components/einvoicing/document-actions';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { FileCheck2, Loader2 } from 'lucide-react';
import { useState } from 'react';

type Status = 'queued' | 'sending' | 'validated' | 'rejected';
type Group = 'validated' | 'pending' | 'rejected';

interface Doc {
    id: number;
    kind: 'bill' | 'credit_note';
    is_annulment: boolean;
    status: Status;
    number: string | null;
    reference_code: string;
    public_url: string | null;
    client_email: string | null;
    /** Who the invoice was made out to: it may not be the client of the sale. */
    buyer: string | null;
    total: string;
    environment: string;
    error: string | null;
    rules: string[];
    attempts: number;
    validated_at: string | null;
    created_at: string | null;
    sale: { id: number; code: string; client: string | null; deleted: boolean } | null;
    retry: { sale_id: number; sale_return_id: number | null; annulment: boolean } | null;
}

interface Props {
    documents: {
        data: Doc[];
        links: { label: string; url: string | null }[];
        current_page: number;
        from: number;
        to: number;
        total: number;
        last_page: number;
    };
    filters: { status: Group | ''; kind: 'bill' | 'credit_note' | ''; search: string };
    counts: Record<Group, number>;
    can_issue: boolean;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Facturas electrónicas', href: '/einvoicing' }];

const GROUPS: { key: Group | ''; label: string }[] = [
    { key: '', label: 'Todas' },
    { key: 'validated', label: 'Validadas' },
    { key: 'pending', label: 'Pendientes' },
    { key: 'rejected', label: 'Rechazadas' },
];

const STATUS_STYLE: Record<Status, { label: string; className: string }> = {
    validated: { label: 'Validada por la DIAN', className: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300' },
    queued: { label: 'Pendiente', className: 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300' },
    sending: { label: 'Enviándose', className: 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300' },
    rejected: { label: 'Rechazada', className: 'bg-red-50 text-red-700 dark:bg-red-950/40 dark:text-red-300' },
};

const kindLabel = (doc: Doc) => (doc.kind === 'bill' ? 'Factura' : doc.is_annulment ? 'Nota crédito (anulación)' : 'Nota crédito (devolución)');

function DocumentCard({ doc, canIssue }: { doc: Doc; canIssue: boolean }) {
    const [sending, setSending] = useState(false);
    const style = STATUS_STYLE[doc.status];

    const retry = () => {
        if (!doc.retry) return;
        const url = doc.retry.sale_return_id
            ? route('einvoicing.returns.store', { sale: doc.retry.sale_id, saleReturn: doc.retry.sale_return_id, from: 'list' })
            : route('einvoicing.sales.store', { sale: doc.retry.sale_id, from: 'list' });
        router.post(url, {}, { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false) });
    };

    return (
        <li className="flex flex-col gap-2 rounded-2xl border border-border/60 bg-card p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="font-semibold break-words">
                        {kindLabel(doc)} {doc.number ?? <span className="font-normal text-muted-foreground">sin número todavía</span>}
                    </p>
                    <p className="text-xs text-muted-foreground">
                        {doc.sale ? (
                            doc.sale.deleted ? (
                                <>Venta {doc.sale.code} (eliminada)</>
                            ) : (
                                <>
                                    Venta{' '}
                                    <Link href={route('sales.show', doc.sale.id)} className="font-medium underline underline-offset-2">
                                        {doc.sale.code}
                                    </Link>
                                </>
                            )
                        ) : (
                            'Venta no disponible'
                        )}
                        {doc.buyer && ` · ${doc.buyer}`}
                        {doc.created_at && ` · ${formatDateTime(doc.created_at)}`}
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    <span className="font-semibold tabular-nums">{formatCurrency(Number(doc.total))}</span>
                    <span className={cn('rounded-full px-2.5 py-1 text-xs font-medium', style.className)}>{style.label}</span>
                </div>
            </div>

            {doc.error && doc.status !== 'validated' && (
                <div className="rounded-lg bg-muted/50 p-3 text-sm">
                    <p>{doc.error}</p>
                    {doc.rules.length > 0 && (
                        <ul className="mt-1 list-disc pl-5 text-xs text-muted-foreground">
                            {doc.rules.map((rule) => (
                                <li key={rule}>{rule}</li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            {doc.status === 'validated' && (
                <DocumentActions documentId={doc.id} number={doc.number} publicUrl={doc.public_url} defaultEmail={doc.client_email} />
            )}

            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                <span>
                    {doc.environment === 'production' ? 'Producción' : 'Pruebas (sandbox)'} · {doc.attempts}{' '}
                    {doc.attempts === 1 ? 'intento' : 'intentos'}
                    {doc.validated_at && ` · validada el ${formatDateTime(doc.validated_at)}`}
                </span>
                {canIssue && doc.retry && !doc.retry.annulment && (
                    <button
                        type="button"
                        onClick={retry}
                        disabled={sending}
                        className="flex h-11 touch-target items-center justify-center gap-1.5 rounded-lg border border-border/60 bg-card px-4 text-sm font-medium text-foreground transition-colors hover:bg-muted disabled:opacity-60 sm:h-9"
                    >
                        {sending && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
                        Reintentar
                    </button>
                )}
                {canIssue && doc.retry?.annulment && doc.sale && (
                    <Link href={route('sales.show', doc.sale.id)} className="font-medium underline underline-offset-2">
                        Se reintenta al eliminar la venta
                    </Link>
                )}
            </div>
        </li>
    );
}

export default function Index({ documents, filters, counts, can_issue }: Props) {
    const [search, setSearch] = useState(filters.search);

    const go = (next: Partial<Props['filters']>) =>
        router.get(route('einvoicing.index'), { ...filters, ...next }, { preserveState: true, preserveScroll: true, replace: true });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Facturas electrónicas" />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 lg:p-6">
                <div>
                    <h1 className="flex items-center gap-2 text-xl font-bold sm:text-2xl">
                        <FileCheck2 className="size-5" aria-hidden="true" />
                        Facturas electrónicas
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Las facturas y notas crédito que se enviaron a la DIAN y lo que respondió cada una.
                    </p>
                </div>

                <div role="group" aria-label="Estado" className="flex flex-wrap gap-2">
                    {GROUPS.map((group) => {
                        const active = filters.status === group.key;
                        const count = group.key === '' ? null : counts[group.key];

                        return (
                            <button
                                key={group.label}
                                type="button"
                                aria-pressed={active}
                                onClick={() => go({ status: group.key })}
                                className={cn(
                                    'flex h-11 touch-target items-center gap-2 rounded-xl border px-4 text-sm font-medium transition-colors sm:h-9',
                                    active
                                        ? 'border-foreground bg-foreground text-background'
                                        : 'border-border/60 bg-card text-muted-foreground hover:bg-muted',
                                )}
                            >
                                {group.label}
                                {count !== null && <span className="tabular-nums opacity-80">{count}</span>}
                            </button>
                        );
                    })}
                    <select
                        aria-label="Tipo de documento"
                        value={filters.kind}
                        onChange={(e) => go({ kind: e.target.value as Props['filters']['kind'] })}
                        className="h-11 touch-target rounded-xl border border-border/60 bg-card px-3 text-base sm:h-9 sm:text-sm"
                    >
                        <option value="">Facturas y notas</option>
                        <option value="bill">Solo facturas</option>
                        <option value="credit_note">Solo notas crédito</option>
                    </select>
                </div>

                <SearchField
                    id="einvoicing-search"
                    label="Buscar facturas electrónicas"
                    placeholder="Número, comprador, NIT o código de venta"
                    value={search}
                    onChange={setSearch}
                    onSubmit={() => go({ search })}
                />

                {documents.data.length === 0 ? (
                    <p className="rounded-2xl border border-dashed border-border/60 p-8 text-center text-sm text-muted-foreground">
                        {filters.status || filters.kind || filters.search
                            ? 'Ninguna coincide con lo que buscas.'
                            : 'Todavía no se ha emitido ninguna factura electrónica.'}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {documents.data.map((doc) => (
                            <DocumentCard key={doc.id} doc={doc} canIssue={can_issue} />
                        ))}
                    </ul>
                )}
                <PaginationFooter data={{ ...documents, resourceLabel: 'documentos' }} />
            </div>
        </AppLayout>
    );
}
