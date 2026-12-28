import { sellableStock } from '@/components/batches/expiry-meta';
import type { Product } from '@/types/product';

/** Why a scanned product cannot go to the cart, in words for the cashier, or null when it can. Services have no stock. */
export function scanBlockReason(product: Product): string | null {
    if (product.type === 'servicio' || sellableStock(product) > 0) return null;

    return product.stock > 0 ? `Vencido o bloqueado: ${product.name}` : `Sin stock: ${product.name}`;
}

/** The product whose code (or a box's barcode) is exactly the text, if any: a code that was read wins over a name that happens to match. */
export function exactScanMatch(products: Product[], text: string): Product | null {
    const wanted = text.trim().toLowerCase();

    return products.find((product) => product.code?.toLowerCase() === wanted) ?? products.find((product) => product.scanned_presentation) ?? null;
}
