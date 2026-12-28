import { sellableStock } from '@/components/batches/expiry-meta';
import type { Product } from '@/types/product';

/** Why a scanned product cannot go to the cart, in words for the cashier, or null when it can. Services have no stock. */
export function scanBlockReason(product: Product): string | null {
    if (product.type === 'servicio' || sellableStock(product) > 0) return null;

    return product.stock > 0 ? `${product.name}: todo su stock está vencido o bloqueado` : `${product.name}: sin stock`;
}
