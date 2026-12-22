import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format';
import { router } from '@inertiajs/react';
import { FileCheck2, FileWarning, Loader2 } from 'lucide-react';
import { useState } from 'react';

export interface ElectronicInvoice {
    can_issue: boolean;
    status: 'queued' | 'sending' | 'validated' | 'rejected' | null;
    number: string | null;
    document_key: string | null;
    qr_url: string | null;
    validated_at: string | null;
    error: string | null;
}

/** The electronic invoice of a sale (optional "einvoicing" module): its state, and the button to ask for it. */
export function ElectronicInvoiceNotice({ saleId, invoice }: { saleId: number; invoice: ElectronicInvoice }) {
    const [sending, setSending] = useState(false);
    const send = () =>
        router.post(
            route('einvoicing.sales.store', saleId),
            {},
            { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false) },
        );

    if (invoice.status === 'validated') {
        return (
            <section
                aria-label="Factura electrónica"
                className="flex flex-col gap-1 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200"
            >
                <p className="flex items-center gap-2 font-medium">
                    <FileCheck2 className="h-4 w-4" aria-hidden="true" />
                    Factura electrónica {invoice.number} validada por la DIAN
                </p>
                <p className="text-xs">
                    {invoice.validated_at && <>{formatDateTime(invoice.validated_at)} · </>}
                    CUFE {invoice.document_key?.slice(0, 16)}…
                    {invoice.qr_url && (
                        <>
                            {' · '}
                            <a href={invoice.qr_url} target="_blank" rel="noreferrer" className="font-medium underline underline-offset-2">
                                Consultar en la DIAN
                            </a>
                        </>
                    )}
                </p>
            </section>
        );
    }

    if (!invoice.can_issue && invoice.status === null) return null;

    const waiting = invoice.status === 'queued';

    return (
        <section
            aria-label="Factura electrónica"
            className="flex flex-col gap-2 rounded-xl border border-border/60 bg-card px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
        >
            <div className="flex flex-col gap-1">
                <p className="flex items-center gap-2 font-medium">
                    {invoice.status && <FileWarning className="h-4 w-4 text-amber-600" aria-hidden="true" />}
                    {invoice.status === 'rejected' && 'La factura electrónica no pasó'}
                    {waiting && 'La factura electrónica quedó pendiente'}
                    {invoice.status === null && 'Esta venta no tiene factura electrónica'}
                    {invoice.status === 'sending' && 'La factura electrónica se está enviando'}
                </p>
                {invoice.error && <p className="text-xs text-muted-foreground">{invoice.error}</p>}
            </div>
            {invoice.can_issue && (
                <Button type="button" size="sm" onClick={send} disabled={sending} className="self-start sm:self-auto">
                    {sending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                    {invoice.status === null ? 'Emitir factura electrónica' : 'Reintentar'}
                </Button>
            )}
        </section>
    );
}
