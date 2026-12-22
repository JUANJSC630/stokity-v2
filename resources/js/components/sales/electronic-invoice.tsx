import { DocumentActions } from '@/components/einvoicing/document-actions';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format';
import { router } from '@inertiajs/react';
import { FileCheck2, FileWarning, Loader2 } from 'lucide-react';
import { useState } from 'react';

export interface CreditNote {
    id: number | null;
    public_url: string | null;
    sale_return_id: number;
    status: 'queued' | 'sending' | 'validated' | 'rejected' | null;
    number: string | null;
    document_key: string | null;
    qr_url: string | null;
    error: string | null;
    can_issue: boolean;
}

export interface ElectronicInvoice {
    /** The business invoices every new sale by itself, a few minutes after it. */
    automatic?: boolean;
    id: number | null;
    public_url: string | null;
    client_email: string | null;
    can_issue: boolean;
    status: 'queued' | 'sending' | 'validated' | 'rejected' | null;
    number: string | null;
    document_key: string | null;
    qr_url: string | null;
    validated_at: string | null;
    error: string | null;
    credit_notes?: CreditNote[];
}

/** The electronic invoice of a sale (optional "einvoicing" module): its state, and the button to ask for it. */
function BillNotice({ saleId, invoice }: { saleId: number; invoice: ElectronicInvoice }) {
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
                {invoice.id && (
                    <DocumentActions
                        documentId={invoice.id}
                        number={invoice.number}
                        publicUrl={invoice.public_url}
                        defaultEmail={invoice.client_email}
                    />
                )}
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
                    {invoice.status === null &&
                        (invoice.automatic ? 'Esta venta se facturará sola en unos minutos' : 'Esta venta no tiene factura electrónica')}
                    {invoice.status === 'sending' && 'La factura electrónica se está enviando'}
                </p>
                {invoice.error && <p className="text-xs text-muted-foreground">{invoice.error}</p>}
            </div>
            {invoice.can_issue && (
                <Button type="button" size="sm" onClick={send} disabled={sending} className="self-start sm:self-auto">
                    {sending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                    {invoice.status === null ? (invoice.automatic ? 'Emitir ahora' : 'Emitir factura electrónica') : 'Reintentar'}
                </Button>
            )}
        </section>
    );
}

/** One line per return of an invoiced sale: its credit note, or what is missing and a way to ask for it. */
function CreditNotes({ saleId, notes, clientEmail }: { saleId: number; notes: CreditNote[]; clientEmail: string | null }) {
    const [sending, setSending] = useState<number | null>(null);
    if (notes.length === 0) return null;

    const send = (returnId: number) =>
        router.post(
            route('einvoicing.returns.store', { sale: saleId, saleReturn: returnId }),
            {},
            { preserveScroll: true, onStart: () => setSending(returnId), onFinish: () => setSending(null) },
        );

    return (
        <ul aria-label="Notas crédito electrónicas" className="flex flex-col gap-1 rounded-xl border border-border/60 bg-card px-4 py-3 text-sm">
            {notes.map((note, index) => (
                <li key={note.sale_return_id} className="flex flex-col gap-2 border-b border-border/40 py-2 last:border-b-0">
                    <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                        <span className="flex flex-col">
                            <span className={note.status === 'validated' ? 'text-emerald-700 dark:text-emerald-300' : 'font-medium'}>
                                Devolución {index + 1}: {note.status === 'validated' && `nota crédito ${note.number} validada por la DIAN`}
                                {note.status === 'rejected' && 'la nota crédito no pasó'}
                                {note.status === 'queued' && 'la nota crédito quedó pendiente'}
                                {note.status === 'sending' && 'la nota crédito se está enviando'}
                                {note.status === null && 'sin nota crédito electrónica'}
                            </span>
                            {note.error && <span className="text-xs text-muted-foreground">{note.error}</span>}
                        </span>
                        {note.can_issue && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => send(note.sale_return_id)}
                                disabled={sending === note.sale_return_id}
                                className="self-start sm:self-auto"
                            >
                                {sending === note.sale_return_id && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                                {note.status === null ? 'Emitir nota crédito' : 'Reintentar'}
                            </Button>
                        )}
                    </div>
                    {note.status === 'validated' && note.id && (
                        <DocumentActions documentId={note.id} number={note.number} publicUrl={note.public_url} defaultEmail={clientEmail} />
                    )}
                </li>
            ))}
        </ul>
    );
}

/** The electronic invoice of a sale and the credit notes of its returns (optional "einvoicing" module). */
export function ElectronicInvoiceNotice({ saleId, invoice }: { saleId: number; invoice: ElectronicInvoice }) {
    return (
        <>
            <BillNotice saleId={saleId} invoice={invoice} />
            <CreditNotes saleId={saleId} notes={invoice.credit_notes ?? []} clientEmail={invoice.client_email} />
        </>
    );
}
