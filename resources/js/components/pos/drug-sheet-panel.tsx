import { DrugInfoList } from '@/components/products/drug-info-summary';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { formatCurrency } from '@/lib/format';
import { type ProductDrugInfo } from '@/types';
import { Pill, Search } from 'lucide-react';
import { useEffect, useState } from 'react';

export interface DrugSheetProduct {
    id: number;
    name: string;
}

interface DrugSheet {
    product: { id: number; name: string; code: string };
    sheet: ProductDrugInfo;
    same_ingredient: Array<{
        id: number;
        name: string;
        code: string;
        sale_price: number;
        active_ingredients: string | null;
        concentration: string | null;
    }>;
}

type Outcome = { status: 'ready'; data: DrugSheet } | { status: 'error'; message: string; retry: boolean } | { status: 'expired' };

/** What the panel holds: the outcome belongs to one product, so one that is not the current product is never shown. */
type Held = { forId: number; outcome: Outcome };

interface DrugSheetPanelProps {
    /** The product whose sheet is shown; it stays set while the panel slides out so the content does not vanish first. */
    product: DrugSheetProduct | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Looks a name up in the POS search, to see what is in stock of a product with the same ingredient. */
    onSearch: (name: string) => void;
    /** Where the focus goes when the panel closes; the panel's own return to the button that opened it unless prevented. */
    onCloseAutoFocus?: (event: Event) => void;
}

const FAILURES: Record<number, string> = {
    403: 'No tienes acceso a la ficha de este producto.',
    404: 'Este producto no tiene ficha del medicamento.',
};

const isJson = (response: Response): boolean => (response.headers?.get('content-type') ?? 'application/json').includes('json');

async function loadSheet(id: number, signal: AbortSignal): Promise<Outcome> {
    try {
        const response = await fetch(route('pos.drug-sheet', id), {
            signal,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (response.status === 401 || response.status === 419) {
            return { status: 'expired' };
        }

        if (response.ok) {
            // A session that ended redirects to the login page, which answers 200 with HTML.
            return response.redirected || !isJson(response) ? { status: 'expired' } : { status: 'ready', data: (await response.json()) as DrugSheet };
        }

        return {
            status: 'error',
            message: FAILURES[response.status] ?? 'No se pudo cargar la ficha. Inténtalo de nuevo.',
            retry: !FAILURES[response.status],
        };
    } catch {
        return { status: 'error', message: 'No se pudo cargar la ficha. Revisa tu conexión e inténtalo de nuevo.', retry: true };
    }
}

function SheetSkeleton() {
    return (
        <div role="status" aria-live="polite" className="flex flex-col gap-4 px-5 py-4">
            <span className="sr-only">Cargando la ficha...</span>
            {[0, 1, 2, 3, 4].map((row) => (
                <div key={row} aria-hidden="true" className="flex items-center justify-between gap-6">
                    <Skeleton className="h-4 w-1/3" />
                    <Skeleton className="h-4 w-1/2" />
                </div>
            ))}
        </div>
    );
}

/** Slide-over with the medicine sheet of a product, so the cashier reads it without leaving the sale or losing the cart. */
export function DrugSheetPanel({ product, open, onOpenChange, onSearch, onCloseAutoFocus }: DrugSheetPanelProps) {
    const [held, setHeld] = useState<Held | null>(null);
    const [attempt, setAttempt] = useState(0);
    const productId = product?.id ?? null;

    useEffect(() => {
        if (!open || productId === null) {
            return;
        }

        const controller = new AbortController();
        loadSheet(productId, controller.signal).then((outcome) => {
            if (!controller.signal.aborted) {
                setHeld({ forId: productId, outcome });
            }
        });

        return () => controller.abort();
    }, [open, productId, attempt]);

    const outcome = held !== null && held.forId === productId ? held.outcome : null;
    const retry = () => {
        setHeld(null);
        setAttempt((current) => current + 1);
    };
    const data = outcome?.status === 'ready' ? outcome.data : null;

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full gap-0 p-0 sm:max-w-sm" onCloseAutoFocus={onCloseAutoFocus}>
                <SheetHeader className="border-b border-border/60 p-4 pr-12">
                    <SheetTitle className="flex items-center gap-2 text-base">
                        <Pill className="size-4 text-muted-foreground" aria-hidden="true" />
                        Ficha del medicamento
                    </SheetTitle>
                    <SheetDescription>{product?.name}</SheetDescription>
                </SheetHeader>

                <div className="min-h-0 flex-1 overflow-y-auto">
                    {outcome === null && <SheetSkeleton />}

                    {outcome?.status === 'expired' && (
                        <div role="alert" className="flex flex-col items-start gap-3 px-5 py-6 text-sm">
                            <p className="text-destructive">Tu sesión venció, vuelve a iniciar sesión.</p>
                            <a
                                href={route('login')}
                                className="inline-flex h-11 items-center rounded-xl border border-border px-4 font-medium hover:bg-muted"
                            >
                                Iniciar sesión
                            </a>
                        </div>
                    )}

                    {outcome?.status === 'error' && (
                        <div role="alert" className="flex flex-col items-start gap-3 px-5 py-6 text-sm">
                            <p className="text-destructive">{outcome.message}</p>
                            {outcome.retry && (
                                <button
                                    type="button"
                                    onClick={retry}
                                    className="h-11 rounded-xl border border-border px-4 font-medium hover:bg-muted"
                                >
                                    Reintentar
                                </button>
                            )}
                        </div>
                    )}

                    {data && (
                        <>
                            {Object.values(data.sheet).some(Boolean) ? (
                                <DrugInfoList drugInfo={data.sheet} className="px-5 pt-1 pb-2" />
                            ) : (
                                <p className="px-5 py-6 text-sm text-muted-foreground">Este producto no tiene datos del medicamento.</p>
                            )}
                            {data.same_ingredient.length > 0 && (
                                <div className="border-t border-border/50 px-5 py-4">
                                    <p className="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                                        Con el mismo principio activo
                                    </p>
                                    <ul className="flex flex-col gap-1">
                                        {data.same_ingredient.map((other) => (
                                            <li key={other.id}>
                                                <button
                                                    type="button"
                                                    onClick={() => onSearch(other.name)}
                                                    aria-label={`Buscar ${other.name} en el POS`}
                                                    className="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg px-2 py-1.5 text-left text-sm hover:bg-muted"
                                                >
                                                    <span className="min-w-0">
                                                        <span className="block truncate font-medium">{other.name}</span>
                                                        <span className="block truncate text-xs text-muted-foreground">
                                                            {[other.active_ingredients, other.concentration].filter(Boolean).join(' · ')}
                                                        </span>
                                                    </span>
                                                    <span className="flex shrink-0 items-center gap-2 text-xs text-muted-foreground tabular-nums">
                                                        {formatCurrency(other.sale_price)}
                                                        <Search className="size-4" aria-hidden="true" />
                                                    </span>
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
