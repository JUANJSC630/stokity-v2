import { BAND, daysLabel, sellableStock } from '@/components/batches/expiry-meta';
import { ControlPills } from '@/components/products/control-flags';
import { formatCurrency } from '@/lib/format';
import { exceedsStock } from '@/lib/pos-products';
import type { Product } from '@/types/product';
import { Minus, Package, Plus, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

export interface CartLineItem {
    product: Product;
    quantity: number;
    subtotal: number;
}

interface CartLineProps {
    item: CartLineItem;
    onDecrease: () => void;
    onIncrease: () => void;
    /** A valid quantity typed in the quantity box (from 1 up to the sellable stock). */
    onTypeQuantity: (value: number) => void;
    onRemove: () => void;
    /** Optional "presentations" module: the line becomes exactly one box ("better give me the box"). */
    onSellBox?: (units: number) => void;
    /** Whether the quantity box holds a number the cart can take; false while it shows an error. */
    onValidityChange?: (valid: boolean) => void;
}

const STEP =
    'flex size-11 shrink-0 items-center justify-center rounded-lg border border-border/60 bg-card transition-colors hover:bg-muted active:bg-muted disabled:opacity-40 lg:size-9 touch-target';

const MAX_DIGITS = 6;

/**
 * What a box takes from typing or pasting: only digits, points, commas and a leading minus sign survive, a run of separators
 * counts as one, a whole number written with thousands separators ("1,000", "1.000.000") is read as that number, and no more
 * than MAX_DIGITS digits are kept.
 */
export function cleanQuantityDraft(raw: string): string {
    let text = raw.replace(/[^\d.,-]/g, '');
    text = (text.startsWith('-') ? '-' : '') + text.replace(/-/g, '');
    text = text.replace(/([.,])[.,]+/g, '$1');
    if (/^\d{1,3}([.,]\d{3})+$/.test(text)) text = text.replace(/[.,]/g, '');
    let digits = 0;

    return [...text].filter((char) => (/\d/.test(char) ? ++digits <= MAX_DIGITS : true)).join('');
}

/** Why a typed quantity cannot go to the cart, or null when it can. `max` is null for services, which have no stock. */
export function quantityError(draft: string, max: number | null): string | null {
    if (draft === '') return 'Escribe la cantidad';
    if (/[.,]/.test(draft)) return 'La cantidad debe ser un número entero, sin decimales';
    if (draft.includes('-')) return 'La cantidad no puede ser negativa';
    const quantity = Number(draft);
    if (quantity < 1) return 'La cantidad mínima es 1';
    if (max === 0) return 'Sin stock';
    if (max !== null && quantity > max) return max === 1 ? 'Solo hay 1 disponible' : `Solo hay ${max} disponibles`;
    return null;
}

/** One line of the cart: name and unit price, quantity controls, subtotal and a remove button (no swipe: a stray swipe must not drop a sale item). */
export function CartLine({ item, onDecrease, onIncrease, onTypeQuantity, onRemove, onSellBox, onValidityChange }: CartLineProps) {
    const { product } = item;
    const isService = product.type === 'servicio';
    const presentations = !isService && onSellBox ? (product.presentations ?? []) : [];
    const maxQuantity = isService ? null : sellableStock(product);
    const tooBig = presentations.filter(({ units }) => units > sellableStock(product));

    // What is typed in the box, even an empty or invalid number, while the cart keeps the last valid one. An invalid number
    // stays on screen in red after leaving the box, so a click on "Cobrar" never charges something other than what is shown.
    const [draft, setDraft] = useState<string | null>(null);
    // The stock may also have dropped under the cart, sold by somebody else meanwhile.
    const error = draft !== null ? quantityError(draft, maxQuantity) : exceedsStock(item) ? quantityError(String(item.quantity), maxQuantity) : null;
    const errorId = `cart-qty-error-${product.id}`;

    const reportValidity = useRef(onValidityChange);
    reportValidity.current = onValidityChange;
    useEffect(() => () => reportValidity.current?.(true), []);

    const typeQuantity = (value: string) => {
        const typed = cleanQuantityDraft(value);
        setDraft(typed);
        const nextError = quantityError(typed, maxQuantity);
        onValidityChange?.(nextError === null);
        if (nextError === null) onTypeQuantity(Number(typed));
    };

    /** Back to the quantity in the cart: Escape, or a button that sets the quantity itself. */
    const discardTyping = () => {
        setDraft(null);
        onValidityChange?.(true);
    };

    const finishTyping = () => {
        if (error === null) setDraft(null);
    };

    const fromButton = (action: () => void) => () => {
        discardTyping();
        action();
    };

    return (
        <li className="flex flex-col gap-2 px-3 py-3">
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-[15px] leading-snug font-medium">{product.name}</p>
                    <p className="text-xs text-muted-foreground tabular-nums">
                        {product.list_price != null && <s className="mr-1">{formatCurrency(product.list_price)}</s>}
                        {formatCurrency(product.sale_price)} c/u
                        {product.list_price != null && (
                            <span className="ml-1 font-semibold text-green-700 dark:text-green-400">−{Number(product.discount_percent)} %</span>
                        )}
                    </p>
                    <ControlPills control={product.control} className="mt-1" />
                    {product.expiry?.next_batch && (product.expiry.next_band === 'red' || product.expiry.next_band === 'expired') && (
                        <p className={`mt-1 text-xs font-medium ${BAND[product.expiry.next_band].text}`}>
                            Sale del lote {product.expiry.next_batch}, que {daysLabel(product.expiry.next_days).toLowerCase()}.
                        </p>
                    )}
                </div>
                <button
                    type="button"
                    onClick={onRemove}
                    aria-label={`Eliminar ${product.name} del carrito`}
                    className="-mt-1 -mr-1 flex size-11 touch-target shrink-0 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-red-50 hover:text-red-600 lg:size-9 dark:hover:bg-red-950/30"
                >
                    <Trash2 className="size-4" aria-hidden="true" />
                </button>
            </div>
            <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-1">
                    <button type="button" onClick={fromButton(onDecrease)} aria-label={`Disminuir cantidad de ${product.name}`} className={STEP}>
                        <Minus className="size-4" aria-hidden="true" />
                    </button>
                    <input
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        value={draft ?? String(item.quantity)}
                        onChange={(event) => typeQuantity(event.target.value)}
                        onFocus={(event) => {
                            setDraft((current) => current ?? String(item.quantity));
                            event.target.select();
                        }}
                        onBlur={finishTyping}
                        onKeyDown={(event) => {
                            if (event.key === 'Escape') {
                                event.preventDefault();
                                discardTyping();
                                event.currentTarget.blur();
                            } else if (event.key === 'Enter') {
                                event.preventDefault();
                                if (error === null) event.currentTarget.blur();
                            }
                        }}
                        aria-label={`Cantidad de ${product.name}`}
                        aria-invalid={error !== null}
                        aria-describedby={error !== null ? errorId : undefined}
                        className={`h-11 w-16 rounded-lg border bg-background text-center text-base font-semibold tabular-nums focus:ring-2 focus:outline-none lg:h-9 lg:text-sm ${
                            error !== null
                                ? 'border-red-500 text-red-600 focus:ring-red-500 dark:text-red-400'
                                : 'border-border/60 focus:ring-[var(--brand-primary)]'
                        }`}
                    />
                    <button
                        type="button"
                        onClick={fromButton(onIncrease)}
                        disabled={maxQuantity !== null && item.quantity >= maxQuantity}
                        aria-label={`Aumentar cantidad de ${product.name}`}
                        className={STEP}
                    >
                        <Plus className="size-4" aria-hidden="true" />
                    </button>
                </div>
                <span className="text-lg font-bold tabular-nums">{formatCurrency(item.subtotal)}</span>
            </div>
            {error !== null && (
                <p id={errorId} role="alert" className="text-xs font-medium text-red-600 dark:text-red-400">
                    {error}.{' '}
                    {draft !== null
                        ? `Corrígela para poder cobrar, o pulsa Esc para dejar ${item.quantity}.`
                        : maxQuantity === 0
                          ? 'Quita el producto para poder cobrar.'
                          : 'Corrígela o quita el producto para poder cobrar.'}
                </p>
            )}
            {presentations.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                    {presentations.map((presentation) => (
                        <button
                            key={presentation.id}
                            type="button"
                            onClick={fromButton(() => onSellBox?.(presentation.units))}
                            disabled={item.quantity === presentation.units || presentation.units > sellableStock(product)}
                            aria-describedby={presentation.units > sellableStock(product) ? `cart-box-hint-${product.id}` : undefined}
                            aria-label={`Vender ${presentation.name} (${presentation.units} unidades) de ${product.name} por ${formatCurrency(presentation.units * product.sale_price)}`}
                            className="flex h-11 touch-target items-center gap-1 rounded-lg border border-border/60 bg-card px-3 text-xs font-medium transition-colors hover:bg-muted disabled:opacity-40 md:h-8"
                        >
                            <Package className="size-3.5" aria-hidden="true" />
                            {presentation.name}
                            <span className="text-muted-foreground tabular-nums">· {formatCurrency(presentation.units * product.sale_price)}</span>
                        </button>
                    ))}
                </div>
            )}
            {tooBig.length > 0 && (
                <p id={`cart-box-hint-${product.id}`} className="text-xs text-muted-foreground">
                    {maxQuantity === 1 ? 'Solo hay 1 unidad' : `Solo hay ${maxQuantity} unidades`}: no alcanza para{' '}
                    {tooBig.map(({ name }) => name).join(' ni ')}.
                </p>
            )}
        </li>
    );
}
