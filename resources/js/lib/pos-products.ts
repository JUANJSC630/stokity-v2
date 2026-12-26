import { sellableStock } from '@/components/batches/expiry-meta';
import type { Product } from '@/types/product';

/** The products as they are now in the catalog; one that was deleted, turned off or moved to another branch does not come back. */
export async function fetchProductsById(ids: number[]): Promise<Map<number, Product>> {
    if (ids.length === 0) return new Map();
    const params = new URLSearchParams();
    ids.forEach((id) => params.append('ids[]', String(id)));
    const response = await fetch(`${route('api.products.search')}?${params}`);
    if (!response.ok) throw new Error('products');
    const products: Product[] = await response.json();
    return new Map(products.map((product) => [product.id, product]));
}

export const hasTypedPrice = (product: Product): boolean => product.type === 'servicio' && Boolean(product.variable_price);

/** More units in the cart than can be sold now. A product whose type is not known yet (a quote just loaded) is not judged. */
export const exceedsStock = (item: { product: Product; quantity: number }): boolean =>
    item.product.type === 'producto' && item.quantity > sellableStock(item.product);
