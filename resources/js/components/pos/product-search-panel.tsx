import { BAND, daysLabel, sellableStock } from '@/components/batches/expiry-meta';
import { CategoryChips } from '@/components/pos/category-chips';
import { ControlPills } from '@/components/products/control-flags';
import { useOnBrandColor } from '@/hooks/use-on-brand-color';
import { formatCurrency } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { Product } from '@/types/product';
import { ImageOff, Info, Keyboard, Plus, Search, ShoppingCart, X } from 'lucide-react';
import { type ReactNode, type RefObject, useEffect, useId, useRef } from 'react';

interface Category {
    id: number;
    name: string;
}

interface ProductSearchPanelProps {
    query: string;
    onQueryChange: (value: string) => void;
    searching: boolean;
    searchRef: RefObject<HTMLInputElement | null>;
    categories: Category[];
    selectedCategory: string;
    selectedType: 'servicio' | '';
    onSelectAll: () => void;
    onSelectServices: () => void;
    onSelectCategory: (id: string) => void;
    results: Product[];
    /** The result Enter adds, moved with the up and down arrows. */
    activeIndex: number;
    onActiveIndexChange: (index: number) => void;
    onAdd: (product: Product) => void;
    /** Opens the medicine sheet of a result; given only while the "drug_info" module is on. */
    onOpenDrugSheet?: (product: Product, opener: HTMLElement) => void;
    /** Nothing in the cart yet: the empty state invites to search. */
    cartIsEmpty: boolean;
    showShortcuts: boolean;
    onShowShortcuts: (show: boolean) => void;
    /** The camera button, drawn beside the search box when the device has a camera. */
    scanner?: ReactNode;
}

const SHORTCUTS: [string, string][] = [
    ['Buscar producto', '/'],
    ['Moverse entre productos', '↑ ↓'],
    ['Agregar producto resaltado', 'Enter'],
    ['Ver la ficha del producto resaltado', 'Alt + I'],
    ['Limpiar búsqueda', 'Esc'],
    ['Elegir cliente', 'F2'],
    ['Cambiar método de pago', 'F4'],
    ['Método de pago anterior', 'Shift + F4'],
    ['Cobrar venta', 'F9'],
    ['Ver/ocultar atajos', '?'],
];

const formatPrice = (value: number): string => formatCurrency(value);

/** Left side of the POS: search box, category chips, keyboard hints and the list of matching products. */
export function ProductSearchPanel({
    query,
    onQueryChange,
    searching,
    searchRef,
    categories,
    selectedCategory,
    selectedType,
    onSelectAll,
    onSelectServices,
    onSelectCategory,
    results,
    activeIndex,
    onActiveIndexChange,
    onAdd,
    onOpenDrugSheet,
    cartIsEmpty,
    showShortcuts,
    onShowShortcuts,
    scanner,
}: ProductSearchPanelProps) {
    const onBrand = useOnBrandColor();
    const hasFilter = selectedType !== '' || selectedCategory !== '';
    const trimmed = query.trim();
    const listRef = useRef<HTMLDivElement>(null);
    const listId = useId();
    const optionId = (index: number) => `${listId}-option-${index}`;
    const hasOptions = results.length > 0;

    // Keeps the highlighted product in view while moving with the arrows.
    useEffect(() => {
        listRef.current?.querySelector<HTMLElement>(`[data-result-index="${activeIndex}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [activeIndex, results]);

    return (
        <>
            <div className="border-b border-border/60 p-3">
                <div className="flex items-center gap-2">
                    <div className="relative min-w-0 flex-1">
                        <Search className="absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                        <input
                            ref={searchRef}
                            type="search"
                            inputMode="search"
                            enterKeyHint="search"
                            autoComplete="off"
                            role="combobox"
                            aria-label="Buscar producto"
                            aria-autocomplete="list"
                            aria-expanded={hasOptions}
                            aria-controls={hasOptions ? listId : undefined}
                            aria-activedescendant={hasOptions && activeIndex >= 0 && activeIndex < results.length ? optionId(activeIndex) : undefined}
                            placeholder="Nombre o código"
                            value={query}
                            onChange={(event) => onQueryChange(event.target.value)}
                            className={cn(
                                'h-12 w-full rounded-xl border border-border/60 bg-card pl-10 text-base focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none md:h-11 [&::-webkit-search-cancel-button]:hidden',
                                // Room for the "Buscando..." text only while it shows: it cut the placeholder on a tablet.
                                searching ? 'pr-24' : 'pr-12',
                            )}
                        />
                        {searching && (
                            <span className="absolute top-1/2 right-3 -translate-y-1/2 text-xs text-[var(--brand-primary)]">Buscando...</span>
                        )}
                        {!searching && query && (
                            <button
                                type="button"
                                aria-label="Borrar búsqueda"
                                onClick={() => onQueryChange('')}
                                className="absolute top-1/2 right-1 flex size-11 -translate-y-1/2 items-center justify-center rounded-lg text-muted-foreground hover:text-foreground"
                            >
                                <X className="size-4" aria-hidden="true" />
                            </button>
                        )}
                    </div>
                    {scanner}
                </div>

                {categories.length > 0 && (
                    <CategoryChips
                        chips={[
                            { key: 'all', label: 'Todas', selected: selectedCategory === '' && selectedType === '', onSelect: onSelectAll },
                            { key: 'services', label: 'Servicios', selected: selectedType === 'servicio', onSelect: onSelectServices },
                            ...categories
                                .filter((category) => !/^servicios?$/i.test(category.name.trim()))
                                .map((category) => ({
                                    key: String(category.id),
                                    label: category.name,
                                    selected: selectedCategory === String(category.id),
                                    onSelect: () => onSelectCategory(String(category.id)),
                                })),
                        ]}
                    />
                )}

                <div className="mt-2 hidden flex-wrap items-center gap-x-3 gap-y-1 text-[11px] whitespace-nowrap text-muted-foreground md:flex">
                    <span className="flex items-center gap-1">
                        <Keyboard className="size-3" aria-hidden="true" />
                        <kbd className="rounded border px-1">/</kbd> buscar
                    </span>
                    <span>
                        <kbd className="rounded border px-1">↑ ↓</kbd> elegir
                    </span>
                    <span>
                        <kbd className="rounded border px-1">Enter</kbd> agregar
                    </span>
                    <span>
                        <kbd className="rounded border px-1">Esc</kbd> limpiar
                    </span>
                    <span>
                        <kbd className="rounded border px-1">F2</kbd> cliente
                    </span>
                    <span>
                        <kbd className="rounded border px-1">F4</kbd> pago
                    </span>
                    <span>
                        <kbd className="rounded border px-1">F9</kbd> cobrar
                    </span>
                    <button
                        type="button"
                        onClick={() => onShowShortcuts(true)}
                        aria-label="Mostrar atajos de teclado"
                        aria-expanded={showShortcuts}
                        className="ml-auto flex size-11 touch-target items-center justify-center rounded border border-border text-[10px] font-bold text-muted-foreground hover:bg-muted lg:size-8"
                        title="Ver todos los atajos (?)"
                    >
                        <span aria-hidden="true">?</span>
                    </button>
                </div>

                {showShortcuts && (
                    <div className="mt-2 rounded-xl border border-border bg-popover p-3 shadow-lg">
                        <div className="mb-2 flex items-center justify-between">
                            <h2 className="text-xs font-bold tracking-wide text-muted-foreground uppercase">Atajos de teclado</h2>
                            <button
                                type="button"
                                aria-label="Cerrar atajos"
                                onClick={() => onShowShortcuts(false)}
                                className="text-muted-foreground hover:text-foreground"
                            >
                                <X className="size-3.5" aria-hidden="true" />
                            </button>
                        </div>
                        <div className="grid grid-cols-2 gap-x-6 gap-y-1 text-xs">
                            {SHORTCUTS.filter(([, key]) => key !== 'Alt + I' || onOpenDrugSheet !== undefined).map(([label, key]) => (
                                <div key={key} className="flex justify-between">
                                    <span className="text-muted-foreground">{label}</span>
                                    <kbd className="rounded border px-1.5 font-mono">{key}</kbd>
                                </div>
                            ))}
                        </div>
                    </div>
                )}
            </div>

            <div className="min-h-0 flex-1 overflow-y-auto">
                {results.length === 0 && !searching && (selectedType !== '' || trimmed.length >= 2) && (
                    <p className="px-4 py-8 text-center text-sm text-muted-foreground">No se encontraron productos</p>
                )}
                {trimmed.length < 2 && !hasFilter && cartIsEmpty && (
                    <div className="flex h-full flex-col items-center justify-center gap-2 text-muted-foreground">
                        <ShoppingCart className="size-12 opacity-20" aria-hidden="true" />
                        <p className="text-sm">Escribe para buscar productos</p>
                    </div>
                )}
                {hasOptions && (
                    <div
                        ref={listRef}
                        id={listId}
                        role="listbox"
                        data-pos-results=""
                        aria-label="Resultados de la búsqueda"
                        className="divide-y divide-border/50"
                    >
                        {results.map((product, index) => {
                            const isService = product.type === 'servicio';
                            const sellable = sellableStock(product);
                            const outOfStock = !isService && sellable <= 0;
                            const hasSheet = onOpenDrugSheet !== undefined && Boolean(product.drug_info);
                            return (
                                <div
                                    key={product.id}
                                    role="presentation"
                                    onMouseMove={() => index !== activeIndex && onActiveIndexChange(index)}
                                    className={cn('flex items-stretch', index === activeIndex && 'bg-[var(--brand-primary-soft)]/60')}
                                >
                                    <div
                                        id={optionId(index)}
                                        role="option"
                                        aria-selected={index === activeIndex}
                                        aria-disabled={outOfStock || undefined}
                                        onClick={() => !outOfStock && onAdd(product)}
                                        data-result-index={index}
                                        aria-label={`Agregar ${product.name} al carrito, ${formatPrice(product.sale_price)}${product.list_price ? `, con ${Number(product.discount_percent)} % de descuento` : ''}`}
                                        className={cn(
                                            'flex min-h-[4.5rem] min-w-0 flex-1 items-center gap-3 px-4 py-3 text-left transition-colors',
                                            outOfStock ? 'opacity-50' : 'cursor-pointer hover:bg-muted/60 active:bg-muted',
                                        )}
                                    >
                                        {product.image_url ? (
                                            <img
                                                src={product.image_url}
                                                alt=""
                                                className="size-12 shrink-0 rounded-xl border border-border/60 object-cover lg:max-xl:size-10"
                                            />
                                        ) : (
                                            <span className="flex size-12 shrink-0 items-center justify-center rounded-xl bg-muted text-sm font-bold text-muted-foreground lg:max-xl:hidden">
                                                {product.name ? (
                                                    product.name.charAt(0).toUpperCase()
                                                ) : (
                                                    <ImageOff className="size-5" aria-hidden="true" />
                                                )}
                                            </span>
                                        )}
                                        <span className="min-w-0 flex-1">
                                            <span title={product.name} className="line-clamp-3 text-[15px] leading-snug font-medium xl:line-clamp-2">
                                                {product.name}
                                            </span>
                                            <span className="block truncate font-mono text-xs text-muted-foreground">{product.code}</span>
                                            <ControlPills control={product.control} className="mt-0.5" />
                                            {product.expiry?.next_batch && product.expiry.next_band && (
                                                <span className="block text-xs text-muted-foreground">
                                                    Sale del lote {product.expiry.next_batch} ·{' '}
                                                    <span className={`font-semibold ${BAND[product.expiry.next_band].text}`}>
                                                        {daysLabel(product.expiry.next_days).toLowerCase()}
                                                    </span>
                                                </span>
                                            )}
                                            {product.drug_info?.active_ingredients && (
                                                <span className="block truncate text-xs text-muted-foreground">
                                                    {[product.drug_info.active_ingredients, product.drug_info.concentration]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </span>
                                            )}
                                        </span>
                                        <span className="flex shrink-0 flex-col items-end gap-1">
                                            {product.list_price != null && (
                                                <span className="flex items-center gap-1.5">
                                                    <span className="rounded-full bg-green-100 px-1.5 py-0.5 text-[11px] font-semibold text-green-800 dark:bg-green-950/40 dark:text-green-300">
                                                        −{Number(product.discount_percent)} %
                                                    </span>
                                                    <s className="text-xs text-muted-foreground tabular-nums">{formatPrice(product.list_price)}</s>
                                                </span>
                                            )}
                                            <span className="text-base font-bold tabular-nums">
                                                {isService && product.variable_price ? 'A cotizar' : formatPrice(product.sale_price)}
                                            </span>
                                            {isService ? (
                                                <span className="rounded-full bg-violet-50 px-2 py-0.5 text-[11px] font-medium text-violet-700 dark:bg-violet-950/40 dark:text-violet-300">
                                                    Servicio
                                                </span>
                                            ) : (
                                                <span
                                                    className={cn(
                                                        'rounded-full px-2 py-0.5 text-[11px] font-medium',
                                                        sellable > 0
                                                            ? 'bg-muted text-muted-foreground'
                                                            : 'bg-red-50 text-red-700 dark:bg-red-950/40 dark:text-red-400',
                                                    )}
                                                >
                                                    {sellable <= 0 && product.stock > 0 ? 'Sin stock vendible' : `Stock: ${sellable}`}
                                                </span>
                                            )}
                                            {!isService && (product.held_stock ?? 0) > 0 && (
                                                <span className="block text-[11px] font-semibold text-amber-700 dark:text-amber-400">
                                                    {product.held_stock} apartadas en créditos
                                                </span>
                                            )}
                                            {!isService && (product.expiry?.expired_units ?? 0) > 0 && (
                                                <span className={`block text-[11px] font-semibold ${BAND.expired.text}`}>
                                                    {product.expiry?.expired_units} vencidas
                                                </span>
                                            )}
                                        </span>
                                        <span
                                            aria-hidden="true"
                                            className={cn(
                                                'flex size-10 shrink-0 items-center justify-center rounded-xl',
                                                outOfStock ? 'bg-muted text-muted-foreground' : 'bg-[var(--brand-primary)]',
                                            )}
                                            style={outOfStock ? undefined : { color: onBrand.hex }}
                                        >
                                            <Plus className="size-5" />
                                        </span>
                                    </div>
                                    {hasSheet && (
                                        <div className="flex shrink-0 items-center border-l border-border/50 px-1">
                                            <button
                                                type="button"
                                                onClick={(event) => onOpenDrugSheet(product, event.currentTarget)}
                                                aria-label={`Ver ficha de ${product.name}`}
                                                aria-keyshortcuts="Alt+I"
                                                title="Ficha del medicamento (Alt + I con el producto resaltado)"
                                                className="flex size-11 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-[var(--brand-primary)] focus-visible:outline-none active:bg-muted"
                                            >
                                                <Info className="size-5" aria-hidden="true" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                )}
            </div>
        </>
    );
}
