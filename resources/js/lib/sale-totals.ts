export type DiscountType = 'none' | 'percentage' | 'fixed';

export interface SaleTotals {
    /** The lines before IVA and before the discount. */
    net: number;
    /** What the discount takes off before IVA: net − discount + tax = total. */
    discount: number;
    /** What the customer saves on the price with IVA: the discount as it was typed. */
    savings: number;
    tax: number;
    total: number;
}

/** What the lines come to with their IVA, before any discount. */
export function grossOf(lines: { subtotal: number; tax?: number | null }[]): number {
    return lines.reduce((sum, line) => sum + line.subtotal * (1 + (line.tax || 0) / 100), 0);
}

/**
 * What a sale adds up to, as SalePricingService::totals() works it out on the server, which has the last word.
 * A discount lowers the IVA too and leaves the total in whole pesos; without one nothing is rounded.
 */
export function saleTotals(lines: { subtotal: number; tax?: number | null }[], type: DiscountType, value: string | number): SaleTotals {
    const net = lines.reduce((sum, line) => sum + line.subtotal, 0);
    const fullTax = lines.reduce((sum, line) => sum + line.subtotal * ((line.tax || 0) / 100), 0);
    const gross = net + fullTax;
    const typed = Number(value) || 0;
    // The server refuses more than 100%; the screen never shows a saving bigger than the sale while it explains why.
    const savings =
        type === 'percentage' ? Math.round(gross * (Math.min(typed, 100) / 100) * 100) / 100 : type === 'fixed' ? Math.min(typed, gross) : 0;

    if (savings <= 0) {
        return { net, discount: 0, savings: 0, tax: fullTax, total: gross };
    }

    const exact = Math.max(0, Math.round((gross - savings) * 100) / 100);
    const total = Math.round(exact) > gross ? Math.floor(exact) : Math.round(exact);
    // Every line takes the same proportion of the discount, so its IVA goes down by that proportion.
    const tax = gross > 0 ? fullTax * (total / gross) : 0;

    return { net, discount: net + tax - total, savings, tax, total };
}
