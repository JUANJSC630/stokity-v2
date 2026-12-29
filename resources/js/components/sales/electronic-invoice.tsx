import { IDENTIFICATION_TYPES, looksLikeNit } from '@/components/clients/fiscal-data-fields';
import { DocumentActions } from '@/components/einvoicing/document-actions';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { formatDateTime } from '@/lib/format';
import { router } from '@inertiajs/react';
import { FileCheck2, FileWarning, Loader2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';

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

/** What the invoice of a sale will say about who it goes to: the client of the sale, or what was written last time. */
export type InvoiceCustomer = {
    identification_type: string;
    identification: string;
    name: string;
    email: string;
};

export interface ElectronicInvoice {
    /** Who the invoice will go to, to prefill the form that asks for it. */
    customer?: InvoiceCustomer;
    /** Who the invoice was made out to, when it is not simply the client of the sale. */
    buyer?: { name: string; identification: string } | null;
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

const FIELD = 'h-11 w-full rounded-lg border border-border/60 bg-background px-3 text-base sm:h-9 sm:text-sm aria-[invalid=true]:border-destructive';

/**
 * The only thing a seller may ask for to invoice (DIAN, Res. 165/2023): type and number of the document, name and
 * e-mail. Everything blank invoices to consumidor final.
 */
function CustomerDialog({
    saleId,
    open,
    onOpenChange,
    prefill,
}: {
    saleId: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    prefill: InvoiceCustomer;
}) {
    const [form, setForm] = useState<InvoiceCustomer>({ ...prefill, identification_type: prefill.identification_type || '13' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState(false);
    const set = (key: keyof InvoiceCustomer, value: string) => {
        setForm((current) => ({
            ...current,
            [key]: value,
            // A NIT is told by its check digit: nobody has to change the type by hand.
            ...(key === 'identification' && current.identification_type === '13' && looksLikeNit(value) ? { identification_type: '31' } : {}),
        }));
        // What was wrong with the field no longer applies once it is being corrected.
        setErrors((current) => Object.fromEntries(Object.entries(current).filter(([field]) => field !== `customer.${key}`)));
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        router.post(
            route('einvoicing.sales.store', saleId),
            { customer: form },
            {
                preserveScroll: true,
                onStart: () => {
                    setSending(true);
                    setErrors({});
                },
                onError: (found) => setErrors(found),
                onSuccess: () => onOpenChange(false),
                onFinish: () => setSending(false),
            },
        );
    };

    const field = (key: keyof InvoiceCustomer, label: string, props: { type?: string; autoComplete?: string; inputMode?: 'numeric' } = {}) => (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={`customer-${key}`} className="text-sm font-medium">
                {label}
            </label>
            <input
                id={`customer-${key}`}
                className={FIELD}
                value={form[key]}
                onChange={(e) => set(key, e.target.value)}
                aria-invalid={errors[`customer.${key}`] ? true : undefined}
                autoComplete="off"
                {...props}
            />
            {errors[`customer.${key}`] && (
                <p role="alert" className="text-xs text-destructive">
                    {errors[`customer.${key}`]}
                </p>
            )}
        </div>
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>Factura electrónica</DialogTitle>
                        <DialogDescription>
                            Solo se piden estos datos. Si el cliente no los da, déjalos vacíos y se factura a consumidor final.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-col gap-1.5">
                        <label htmlFor="customer-identification_type" className="text-sm font-medium">
                            Tipo de documento
                        </label>
                        <select
                            id="customer-identification_type"
                            className={FIELD}
                            value={form.identification_type}
                            onChange={(e) => set('identification_type', e.target.value)}
                        >
                            {IDENTIFICATION_TYPES.map(([code, name]) => (
                                <option key={code} value={code}>
                                    {name}
                                </option>
                            ))}
                        </select>
                        {errors['customer.identification_type'] && (
                            <p role="alert" className="text-xs text-destructive">
                                {errors['customer.identification_type']}
                            </p>
                        )}
                    </div>
                    {field('identification', 'Número de documento', { inputMode: 'numeric' })}
                    {field('name', 'Nombre o razón social')}
                    {field('email', 'Correo', { type: 'email' })}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)} className="h-11 touch-target sm:h-9">
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={sending} className="h-11 touch-target sm:h-9">
                            {sending && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
                            Emitir factura
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** The electronic invoice of a sale (optional "einvoicing" module): its state, and the button to ask for it. */
function BillNotice({ saleId, invoice }: { saleId: number; invoice: ElectronicInvoice }) {
    const [sending, setSending] = useState(false);
    const [asking, setAsking] = useState(false);
    // A waiting invoice already carries who it is for: trying again only sends it. A new one, or one the DIAN refused, asks.
    const needsCustomer = invoice.status === null || invoice.status === 'rejected';
    const retry = () =>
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
                    {invoice.status && <FileWarning className="h-4 w-4 text-amber-700" aria-hidden="true" />}
                    {invoice.status === 'rejected' && 'La factura electrónica no pasó'}
                    {waiting && 'La factura electrónica quedó pendiente'}
                    {invoice.status === null &&
                        (invoice.automatic ? 'Esta venta se facturará sola en unos minutos' : 'Esta venta no tiene factura electrónica')}
                    {invoice.status === 'sending' && 'La factura electrónica se está enviando'}
                </p>
                {invoice.error && <p className="text-xs text-muted-foreground">{invoice.error}</p>}
            </div>
            {invoice.can_issue && (
                <Button
                    type="button"
                    size="sm"
                    onClick={needsCustomer ? () => setAsking(true) : retry}
                    disabled={sending}
                    className="self-start sm:self-auto"
                >
                    {sending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                    {invoice.status === null ? (invoice.automatic ? 'Emitir ahora' : 'Emitir factura electrónica') : 'Reintentar'}
                </Button>
            )}
            {invoice.can_issue && needsCustomer && (
                <CustomerDialog
                    key={asking ? 'open' : 'closed'}
                    saleId={saleId}
                    open={asking}
                    onOpenChange={setAsking}
                    prefill={invoice.customer ?? { identification_type: '', identification: '', name: '', email: '' }}
                />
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
