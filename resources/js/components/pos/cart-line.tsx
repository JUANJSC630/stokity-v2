import { BAND, daysLabel, sellableStock } from '@/components/batches/expiry-meta';
import { ControlPills } from '@/components/products/control-flags';
import { formatCurrency } from '@/lib/format';
import type { Product } from '@/types/product';
import { Minus, Package, Plus, Trash2 } from 'lucide-react';

export interface CartLineItem {
    product: Product;
    quantity: number;
    subtotal: number;
}

interface CartLineProps {
    item: CartLineItem;
    onDecrease: () => void;
    onIncrease: () => void;
    /** The raw number typed in the quantity box. */
    onTypeQuantity: (value: number) => void;
    onRemove: () => void;
    /** Optional "presentations" module: the line becomes exactly one box ("better give me the box"). */
    onSellBox?: (units: number) => void;
}

const STEP =
    'flex size-11 shrink-0 items-center justify-center rounded-lg border border-border/60 bg-card transition-colors hover:bg-muted active:bg-muted disabled:opacity-40 md:size-9';

/** One line of the cart: name and unit price, quantity controls, subtotal and a remove button (no swipe: a stray swipe must not drop a sale item). */
export function CartLine({ item, onDecrease, onIncrease, onTypeQuantity, onRemove, onSellBox }: CartLineProps) {
    const { product } = item;
    const isService = product.type === 'servicio';
    const presentations = !isService && onSellBox ? (product.presentations ?? []) : [];

    return (
        <li className="flex flex-col gap-2 px-3 py-3">
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <p className="text-[15px] leading-snug font-medium">{product.name}</p>
                    <p className="text-xs text-muted-foreground tabular-nums">{formatCurrency(product.sale_price)} c/u</p>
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
                    className="-mt-1 -mr-1 flex size-11 shrink-0 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-red-50 hover:text-red-600 md:size-9 dark:hover:bg-red-950/30"
                >
                    <Trash2 className="size-4" aria-hidden="true" />
                </button>
            </div>
            <div className="flex items-center justify-between gap-3">
                <div className="flex items-center gap-1">
                    <button type="button" onClick={onDecrease} aria-label={`Disminuir cantidad de ${product.name}`} className={STEP}>
                        <Minus className="size-4" aria-hidden="true" />
                    </button>
                    <input
                        type="number"
                        inputMode="numeric"
                        min={1}
                        max={isService ? undefined : sellableStock(product)}
                        value={item.quantity}
                        onChange={(event) => {
                            const value = parseInt(event.target.value, 10);
                            if (!isNaN(value) && value >= 1) onTypeQuantity(value);
                        }}
                        onFocus={(event) => event.target.select()}
                        aria-label={`Cantidad de ${product.name}`}
                        className="h-11 w-14 rounded-lg border border-border/60 bg-background text-center text-base font-semibold tabular-nums focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none md:h-9 md:text-sm [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none"
                    />
                    <button
                        type="button"
                        onClick={onIncrease}
                        disabled={!isService && item.quantity >= sellableStock(product)}
                        aria-label={`Aumentar cantidad de ${product.name}`}
                        className={STEP}
                    >
                        <Plus className="size-4" aria-hidden="true" />
                    </button>
                </div>
                <span className="text-lg font-bold tabular-nums">{formatCurrency(item.subtotal)}</span>
            </div>
            {presentations.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                    {presentations.map((presentation) => (
                        <button
                            key={presentation.id}
                            type="button"
                            onClick={() => onSellBox?.(presentation.units)}
                            disabled={item.quantity === presentation.units || presentation.units > sellableStock(product)}
                            aria-label={`Vender ${presentation.name} (${presentation.units} unidades) de ${product.name} por ${formatCurrency(presentation.units * product.sale_price)}`}
                            className="flex h-11 items-center gap-1 rounded-lg border border-border/60 bg-card px-3 text-xs font-medium transition-colors hover:bg-muted disabled:opacity-40 md:h-8"
                        >
                            <Package className="size-3.5" aria-hidden="true" />
                            {presentation.name}
                            <span className="text-muted-foreground tabular-nums">· {formatCurrency(presentation.units * product.sale_price)}</span>
                        </button>
                    ))}
                </div>
            )}
        </li>
    );
}
