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

/** What the summary calls the two figures that come out of the lines, by how the business prices its catalog. */
export const vatLabels = (includesVat: boolean) => ({
    net: includesVat ? 'Base sin IVA' : 'Subtotal',
    tax: includesVat ? 'IVA incluido' : 'Impuesto',
});

type TaxedLine = { subtotal: number; tax?: number | null };

/**
 * How a price that already carries its IVA splits into base and IVA, as App\Support\VatMath does on the server: in
 * whole cents, the base rounded half up, so base + IVA is the price to the cent.
 */
export function vatSplit(gross: number, rate: number | null | undefined): { base: number; tax: number } {
    const grossCents = Math.round(gross * 100);
    const multiplier = 10_000 + Math.round((rate || 0) * 100);
    const baseCents = Math.floor((grossCents * 10_000 + Math.floor(multiplier / 2)) / multiplier);

    return { base: baseCents / 100, tax: (grossCents - baseCents) / 100 };
}

/**
 * What the lines come to with their IVA, before any discount. With `includesVat` a line's subtotal (price × units)
 * already is that.
 */
export function grossOf(lines: TaxedLine[], includesVat = false): number {
    return includesVat
        ? lines.reduce((sum, line) => sum + line.subtotal, 0)
        : lines.reduce((sum, line) => sum + line.subtotal * (1 + (line.tax || 0) / 100), 0);
}

/** The same spread of a discount over the lines as App\Support\DiscountSpread, for prices that carry their IVA. */
function totalsWithVatIncluded(lines: TaxedLine[], type: DiscountType, value: string | number): SaleTotals {
    const grossCents = lines.map((line) => Math.round(line.subtotal * 100));
    const parts = lines.map((line, index) => vatSplit(grossCents[index] / 100, line.tax));
    const net = parts.reduce((sum, part) => sum + part.base, 0);
    const gross = grossCents.reduce((sum, cents) => sum + cents, 0) / 100;
    const typed = Number(value) || 0;
    const savings =
        type === 'percentage' ? Math.round(gross * (Math.min(typed, 100) / 100) * 100) / 100 : type === 'fixed' ? Math.min(typed, gross) : 0;

    if (savings <= 0) {
        return { net, discount: 0, savings: 0, tax: parts.reduce((sum, part) => sum + part.tax, 0), total: gross };
    }

    const exact = Math.max(0, Math.round((gross - savings) * 100) / 100);
    const total = Math.round(exact) > gross ? Math.floor(exact) : Math.round(exact);
    const allCents = grossCents.reduce((sum, cents) => sum + cents, 0);
    const discountCents = Math.max(0, allCents - Math.round(total * 100));
    let remaining = discountCents;
    let taxCents = 0;

    grossCents.forEach((cents, index) => {
        const proportion = allCents === 0 ? 0 : Number((BigInt(discountCents) * BigInt(cents)) / BigInt(allCents));
        const share = Math.min(cents, index === grossCents.length - 1 ? remaining : proportion);
        remaining -= share;
        taxCents += vatSplit((cents - share) / 100, lines[index].tax).tax * 100;
    });

    const tax = Math.round(taxCents) / 100;

    return { net, discount: Math.round((net + tax - total) * 100) / 100, savings, tax, total };
}

/**
 * What a sale adds up to, as SalePricingService::totals() works it out on the server, which has the last word.
 * A discount lowers the IVA too and leaves the total in whole pesos; without one nothing is rounded. With
 * `includesVat` the subtotal of a line (price × units) is what the customer pays, and net and IVA come out of it.
 */
export function saleTotals(lines: TaxedLine[], type: DiscountType, value: string | number, includesVat = false): SaleTotals {
    if (includesVat) {
        return totalsWithVatIncluded(lines, type, value);
    }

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
