/** Largest price the decimal(10,2) price columns can hold (whole pesos). */
export const MAX_PRODUCT_PRICE = 99_999_999;

export const SALE_PRICE_MAX_MESSAGE = 'El precio de venta no puede superar $99.999.999.';
export const PURCHASE_PRICE_MAX_MESSAGE = 'El precio de compra no puede superar $99.999.999.';

interface SalePriceCheck {
    price: number | string;
    /** A service sold at a price typed on every sale may keep a base price of 0. */
    isVariablePriceService: boolean;
    /** Price already saved for the product; a legacy 0 may stay 0. */
    savedPrice?: number | string | null;
}

/** Mirrors the server rule of ProductRequest for the sale price; null when the price is acceptable. */
export function salePriceError({ price, isVariablePriceService, savedPrice = null }: SalePriceCheck): string | null {
    const value = Number(price);

    if (value > MAX_PRODUCT_PRICE) {
        return SALE_PRICE_MAX_MESSAGE;
    }
    if (isVariablePriceService || value > 0) {
        return null;
    }
    if (savedPrice !== null && Number(savedPrice) === 0 && value === 0) {
        return null;
    }

    return 'El precio de venta debe ser mayor que 0.';
}

/** Error for the purchase price, which may be empty or 0. */
export function purchasePriceError(price: number | string): string | null {
    return Number(price) > MAX_PRODUCT_PRICE ? PURCHASE_PRICE_MAX_MESSAGE : null;
}
