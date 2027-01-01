import { Branch, Category, ProductControlFlags, ProductDrugInfo, ProductPresentation } from './index.d';

export interface Product {
    id: number;
    name: string;
    code: string;
    description: string | null;
    purchase_price: number;
    sale_price: number;
    tax: number;
    stock: number;
    /** Units a sale may take now: the stock minus expired lots and minus what credits in "Reservado" hold. */
    available_stock?: number | null;
    /** Units that credits in "Reservado" hold, counted by the server (the POS search only). */
    held_stock?: number | null;
    min_stock: number;
    image: string | null;
    image_url: string;
    /** null = not checked yet; false = the file was gone at the last nightly check. */
    image_ok?: boolean | null;
    category_id: number;
    branch_id: number;
    status: boolean;
    type: 'producto' | 'servicio';
    variable_price: boolean;
    /** The promotion of the product (percentage off `sale_price`, last day as `YYYY-MM-DD`). */
    discount_percent?: number | null;
    discount_ends_on?: string | null;
    /** Percentage of the list price the seller earns (optional commissions module). */
    commission_percent?: number | null;
    /** POS only: the list price when `sale_price` already carries the promotion. */
    list_price?: number | null;
    created_at: string;
    updated_at: string;
    deleted_at: string | null;
    // Relations
    category?: Category;
    branch?: Branch;
    /** Only present while the optional "drug_info" module is on. */
    drug_info?: Pick<ProductDrugInfo, 'active_ingredients' | 'concentration'> | null;
    /** Only present while the optional "controlled_drugs" module is on. */
    control?: ProductControlFlags | null;
    /** Only present while the optional "batches" module's expiry traffic light is on. */
    expiry?: import('@/components/batches/expiry-meta').ProductExpiry | null;
    /** Only present while the optional "presentations" module is on. */
    presentations?: ProductPresentation[];
    /** Search result found by a presentation's barcode (a scanned box): add its units. */
    scanned_presentation?: Pick<ProductPresentation, 'id' | 'name' | 'units'> | null;
}
