import { grossOf, saleTotals, type DiscountType } from '@/lib/sale-totals';

const formatPesos = (amount: number) => `$${Math.floor(amount).toLocaleString('es-CO')}`;

interface DiscountCheck {
    lines: { subtotal: number; tax?: number | null }[];
    type: DiscountType;
    value: string | number;
    /** Largest percentage the user may give on his own, shared by the server (App\Support\DiscountCap); 0 when he may not discount. */
    cap: number;
    /** The discount is not the user's to decide: the wholesale rate of the client, or the one a quote already carried. */
    exempt?: boolean;
    /** The prices of the lines carry their IVA (business_settings.prices_include_vat). */
    includesVat?: boolean;
}

/** A cap as people read it, without a trailing ".0": 10 → "10%". */
export const percentLabel = (percent: number) => `${String(Number(percent.toFixed(2))).replace('.', ',')}%`;

/**
 * Mirrors SalePricingService::discountErrors, which has the last word: why this discount cannot be given, or null.
 */
export function discountProblem({ lines, type, value, cap, exempt = false, includesVat = false }: DiscountCheck): string | null {
    const typed = Number(value) || 0;

    if (type === 'none' || typed <= 0 || lines.length === 0) {
        return null;
    }
    if (type === 'percentage' && typed > 100) {
        return 'El descuento no puede ser mayor al 100%.';
    }

    const gross = grossOf(lines, includesVat);

    if (type === 'fixed' && Math.round(typed * 100) > Math.round(gross * 100)) {
        return `El descuento (${formatPesos(typed)}) no puede ser mayor al total de la venta (${formatPesos(gross)}).`;
    }

    const allowedPesos = Math.floor(Math.round(gross * cap * 10_000) / 1_000_000);

    if (!exempt && (type === 'fixed' ? Math.round(typed * 100) / 100 > allowedPesos : Math.round(typed * 1_000_000) / 1_000_000 > cap)) {
        const inThisSale = type === 'fixed' ? ` (${formatPesos(allowedPesos)} en esta venta)` : '';

        return `Tu rol permite descuentos de hasta ${percentLabel(cap)}${inThisSale}. Para uno mayor, pide que haga la venta alguien con un tope más alto.`;
    }

    return saleTotals(lines, type, typed, includesVat).total <= 0
        ? 'El descuento deja la venta en $0. Baja el descuento: una venta con descuento siempre debe cobrar algo.'
        : null;
}

export interface SavedQuoteDiscount {
    type: string;
    value: number;
    /** What the lines of the quote came to, with IVA, when it was saved. */
    gross: number;
}

interface ExemptionCheck {
    lines: { subtotal: number; tax?: number | null }[];
    type: DiscountType;
    value: string | number;
    /** Percentage of the wholesale client of the sale, when it has one. */
    wholesaleRate?: number | null;
    quote?: SavedQuoteDiscount | null;
    /** The prices of the lines carry their IVA (business_settings.prices_include_vat). */
    includesVat?: boolean;
}

const toCents = (amount: number) => Math.round(amount * 100);

/**
 * Mirrors SalePricingService: a discount that is not the user's to decide, so neither the permission nor the cap
 * applies. Up to the rate of the wholesale client; or the one a quote was saved with, while the sale takes off no more
 * than then (a percentage while the sale is not worth more, a fixed amount while it is not worth less), compared in
 * cents as the server does.
 */
export function isDiscountExempt({ lines, type, value, wholesaleRate = null, quote = null, includesVat = false }: ExemptionCheck): boolean {
    const typed = Number(value) || 0;

    if (type === 'percentage' && wholesaleRate && wholesaleRate > 0 && Math.round(typed * 1_000_000) <= Math.round(wholesaleRate * 1_000_000)) {
        return true;
    }
    if (!quote || quote.type !== type || toCents(quote.value) !== toCents(typed)) {
        return false;
    }

    const gross = toCents(grossOf(lines, includesVat));

    return type === 'percentage' ? gross <= toCents(quote.gross) : gross >= toCents(quote.gross);
}
