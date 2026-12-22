import { ScanButton } from '@/components/scanner/scan-button';
import { cn } from '@/lib/utils';
import { Loader2, Search } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

export interface PickerProduct {
    id: number;
    name: string;
    code: string;
    category: { id: number; name: string } | null;
    type: 'producto' | 'servicio';
    variable_price: boolean;
    tax: number | string;
    status: boolean;
    discount_percent: number | string | null;
    commission_percent: number | string | null;
}

interface BulkProductPickerProps {
    kind: 'discount' | 'commission';
    categories: { id: number; name: string }[];
    picked: Set<number>;
    onChange: (picked: Set<number>) => void;
}

const SEARCH_DELAY_MS = 250;
const SELECT_CLASS =
    'h-11 rounded-xl border border-border/60 bg-card px-3 text-base focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none sm:h-10 sm:text-sm';

/** The percentage the product has now (a promotion or a commission), or null. */
function currentValue(product: PickerProduct, kind: 'discount' | 'commission'): number | null {
    const value = Number(kind === 'discount' ? product.discount_percent : product.commission_percent);

    return Number.isFinite(value) && value > 0 ? value : null;
}

/** A service priced at each sale takes no promotion: the seller writes the price. */
const isLocked = (product: PickerProduct, kind: 'discount' | 'commission') =>
    kind === 'discount' && product.type === 'servicio' && product.variable_price;

/**
 * A list to pick the products of a bulk change from, instead of depending on the filters of the catalog:
 * search by name or code (or with the camera), narrow to a category, and tick one by one or all the ones in view.
 * What was ticked is kept while the search changes, so several searches can add up to one choice.
 */
export function BulkProductPicker({ kind, categories, picked, onChange }: BulkProductPickerProps) {
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('');
    const [products, setProducts] = useState<PickerProduct[]>([]);
    const [truncated, setTruncated] = useState(false);
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        const timer = setTimeout(async () => {
            setLoading(true);
            setFailed(false);
            try {
                const params = new URLSearchParams();
                if (query.trim() !== '') params.set('search', query.trim());
                if (category !== '') params.set('category', category);
                const response = await fetch(`/products/picker?${params}`, { signal: controller.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('picker');
                const data = (await response.json()) as { products: PickerProduct[]; truncated: boolean };
                // A slower answer to an earlier search must not replace the answer to the one the person is looking at.
                if (controller.signal.aborted) return;
                setProducts(data.products);
                setTruncated(data.truncated);
            } catch (error) {
                if ((error as Error).name !== 'AbortError') setFailed(true);
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, SEARCH_DELAY_MS);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [query, category, attempt]);

    const selectable = useMemo(() => products.filter((product) => !isLocked(product, kind)), [products, kind]);
    const allInViewPicked = selectable.length > 0 && selectable.every((product) => picked.has(product.id));

    const toggle = (id: number) => {
        const next = new Set(picked);
        if (next.has(id)) next.delete(id);
        else next.add(id);
        onChange(next);
    };

    const toggleView = () => {
        const next = new Set(picked);
        for (const product of selectable) {
            if (allInViewPicked) next.delete(product.id);
            else next.add(product.id);
        }
        onChange(next);
    };

    return (
        <div className="flex min-w-0 flex-col gap-3 rounded-xl border border-border/60 p-3">
            <div className="flex min-w-0 flex-col gap-2 sm:flex-row">
                <div className="flex min-w-0 flex-1 gap-2">
                    <div className="relative min-w-0 flex-1">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <input
                            type="search"
                            aria-label="Buscar productos para elegir"
                            placeholder="Buscar por nombre o código…"
                            autoComplete="off"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            className={cn(SELECT_CLASS, 'w-full pl-9')}
                        />
                    </div>
                    <ScanButton
                        mode="single"
                        title="Buscar un producto con la cámara"
                        label="Buscar un producto para elegir con la cámara"
                        className="sm:h-10"
                        onDetect={(code) => {
                            setQuery(code);
                            return { kind: 'ok', text: code };
                        }}
                    />
                </div>
                {categories.length > 0 && (
                    <select
                        aria-label="Categoría"
                        value={category}
                        onChange={(event) => setCategory(event.target.value)}
                        className={cn(SELECT_CLASS, 'w-full min-w-0 sm:w-48 sm:shrink-0')}
                    >
                        <option value="">Todas las categorías</option>
                        {categories.map((item) => (
                            <option key={item.id} value={item.id}>
                                {item.name}
                            </option>
                        ))}
                    </select>
                )}
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                <label className="flex min-h-9 items-center gap-2">
                    <input type="checkbox" checked={allInViewPicked} disabled={selectable.length === 0} onChange={toggleView} />
                    {allInViewPicked ? 'Quitar los que se ven' : `Marcar los ${selectable.length} que se ven`}
                </label>
                <span className="flex items-center gap-3">
                    <span className="font-medium tabular-nums" aria-live="polite">
                        {picked.size} {picked.size === 1 ? 'elegido' : 'elegidos'}
                    </span>
                    {picked.size > 0 && (
                        <button
                            type="button"
                            onClick={() => onChange(new Set())}
                            className="text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground"
                        >
                            Limpiar
                        </button>
                    )}
                </span>
            </div>

            <div className="max-h-56 overflow-x-hidden overflow-y-auto rounded-lg border border-border/40 sm:max-h-64" aria-busy={loading}>
                {failed ? (
                    <div role="alert" className="flex flex-col items-center gap-2 px-4 py-6 text-center text-sm">
                        <p>No se pudo cargar la lista de productos.</p>
                        <button
                            type="button"
                            onClick={() => setAttempt((n) => n + 1)}
                            className="rounded-lg border border-border/60 px-3 py-1.5 font-medium hover:bg-muted"
                        >
                            Reintentar
                        </button>
                    </div>
                ) : loading && products.length === 0 ? (
                    <p role="status" className="flex items-center justify-center gap-2 px-4 py-6 text-sm text-muted-foreground">
                        <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                        Cargando productos…
                    </p>
                ) : products.length === 0 ? (
                    <p className="px-4 py-6 text-center text-sm text-muted-foreground">No hay productos con esa búsqueda.</p>
                ) : (
                    <ul className={cn('divide-y divide-border/40', loading && 'opacity-60')}>
                        {products.map((product) => {
                            const locked = isLocked(product, kind);
                            const value = currentValue(product, kind);
                            const carriesTax = kind === 'commission' && Number(product.tax) > 0;

                            return (
                                <li key={product.id}>
                                    <label
                                        className={cn(
                                            'flex min-h-11 cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-muted/40',
                                            locked && 'cursor-not-allowed opacity-50',
                                        )}
                                    >
                                        <input
                                            type="checkbox"
                                            checked={picked.has(product.id)}
                                            disabled={locked}
                                            onChange={() => toggle(product.id)}
                                        />
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate font-medium" title={product.name}>
                                                {product.name}
                                            </span>
                                            <span className="block truncate text-xs text-muted-foreground">
                                                <span className="font-mono">{product.code}</span>
                                                {product.category && ` · ${product.category.name}`}
                                                {!product.status && ' · Inactivo'}
                                                {locked && ' · Precio variable: no lleva descuento'}
                                                {carriesTax && ' · Lleva IVA: no genera comisión'}
                                            </span>
                                        </span>
                                        <span
                                            className={cn(
                                                'shrink-0 rounded-full px-2 py-0.5 text-xs tabular-nums',
                                                value !== null
                                                    ? 'bg-green-100 text-green-800 dark:bg-green-950/40 dark:text-green-300'
                                                    : 'text-muted-foreground',
                                            )}
                                        >
                                            {value !== null ? `${value} %` : '—'}
                                        </span>
                                    </label>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>

            {truncated && (
                <p role="note" className="text-xs text-amber-700 dark:text-amber-300">
                    Hay más de 1.000 productos con esta búsqueda y se muestran los primeros. Afina la búsqueda o elige una categoría.
                </p>
            )}
        </div>
    );
}
