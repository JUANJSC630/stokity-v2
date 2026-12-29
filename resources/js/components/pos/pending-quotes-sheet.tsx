import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useOnBrandColor } from '@/hooks/use-on-brand-color';
import { formatCurrency, formatDateTime } from '@/lib/format';
import { ClipboardList, Trash2 } from 'lucide-react';
import { useState } from 'react';

export interface PendingQuote {
    id: number;
    code: string;
    client_name: string;
    /** Who wrote it: quotes are shared by the whole branch. */
    created_by?: string | null;
    is_own?: boolean;
    can_delete?: boolean;
    product_count: number;
    total: number;
    created_at: string;
}

interface PendingQuotesSheetProps {
    open: boolean;
    loading: boolean;
    quotes: PendingQuote[];
    /** Starts showing only the quotes of the user: what a seller wants to see; the rest can switch to the whole branch. */
    ownOnlyByDefault?: boolean;
    onClose: () => void;
    onLoad: (quote: PendingQuote) => void;
    /** Asking for confirmation is the page's job: this only reports the intent. */
    onDelete: (quote: PendingQuote) => void;
}

/** Slide-over with the saved quotes (pending sales) of the branch, to load one into the cart or discard it. */
export function PendingQuotesSheet({ open, loading, quotes, ownOnlyByDefault = false, onClose, onLoad, onDelete }: PendingQuotesSheetProps) {
    const onBrand = useOnBrandColor();
    const [ownOnly, setOwnOnly] = useState(ownOnlyByDefault);
    const hasOthers = quotes.some((quote) => quote.is_own === false);
    const visible = ownOnly && hasOthers ? quotes.filter((quote) => quote.is_own !== false) : quotes;

    return (
        <Sheet open={open} onOpenChange={(next) => !next && onClose()}>
            <SheetContent side="right" className="w-full gap-0 p-0 sm:max-w-sm">
                <SheetHeader className="border-b border-border/60 p-4 pr-12">
                    <SheetTitle className="text-base">Cotizaciones pendientes</SheetTitle>
                    <SheetDescription>Carga una en el carrito para completarla o descártala.</SheetDescription>
                </SheetHeader>

                {hasOthers && (
                    <div className="flex items-center justify-between gap-3 border-b border-border/60 px-4 py-2">
                        <span className="text-xs text-muted-foreground" aria-live="polite">
                            {ownOnly ? `${visible.length} de ${quotes.length} cotizaciones` : `${quotes.length} de la sucursal`}
                        </span>
                        <button
                            type="button"
                            aria-pressed={ownOnly}
                            onClick={() => setOwnOnly((current) => !current)}
                            className={`h-11 rounded-lg border px-3 text-xs font-medium transition-colors ${
                                ownOnly
                                    ? 'border-[var(--brand-primary)] bg-[var(--brand-primary-soft)] text-foreground'
                                    : 'border-border/60 hover:bg-muted'
                            }`}
                        >
                            Solo las mías
                        </button>
                    </div>
                )}

                <div className="min-h-0 flex-1 overflow-y-auto">
                    {loading && <p className="px-4 py-8 text-center text-sm text-muted-foreground">Cargando...</p>}
                    {!loading && visible.length === 0 && (
                        <div className="flex h-full min-h-48 flex-col items-center justify-center gap-2 text-muted-foreground">
                            <ClipboardList className="size-10 opacity-20" aria-hidden="true" />
                            <p className="text-sm">{ownOnly && hasOthers ? 'No tienes cotizaciones pendientes' : 'No hay cotizaciones pendientes'}</p>
                        </div>
                    )}
                    {!loading && (
                        <ul className="divide-y divide-border/50">
                            {visible.map((quote) => (
                                <li key={quote.id} className="flex flex-col gap-3 p-4">
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="truncate text-[15px] font-semibold">{quote.client_name}</p>
                                            <p className="font-mono text-xs text-muted-foreground">#{quote.code.slice(-8)}</p>
                                        </div>
                                        <span className="shrink-0 text-lg font-bold tabular-nums">{formatCurrency(quote.total)}</span>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {quote.created_by && <>{quote.is_own ? 'Tuya' : `De ${quote.created_by}`} · </>}
                                        {quote.product_count} producto{quote.product_count !== 1 ? 's' : ''}
                                        {' · '}
                                        {formatDateTime(quote.created_at)}
                                    </p>
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            onClick={() => onLoad(quote)}
                                            className="h-11 flex-1 rounded-xl bg-[var(--brand-primary)] text-sm font-semibold transition-opacity hover:opacity-90"
                                            style={{ color: onBrand.hex }}
                                        >
                                            Cargar
                                        </button>
                                        {quote.can_delete !== false && (
                                            <button
                                                type="button"
                                                onClick={() => onDelete(quote)}
                                                aria-label={`Eliminar cotización ${quote.code.slice(-8)}`}
                                                className="flex size-11 items-center justify-center rounded-xl border border-red-200 text-destructive-foreground transition-colors hover:bg-red-50 dark:border-red-900 dark:hover:bg-red-950/30"
                                            >
                                                <Trash2 className="size-4" aria-hidden="true" />
                                            </button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
