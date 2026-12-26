const KEY = 'stokity_last_printed_sale';

/** The last sale this tab printed: going "Atrás" to the POS brings back its message, and must not print it again. */
export function readLastPrintedSale(): number | null {
    try {
        return Number(sessionStorage.getItem(KEY)) || null;
    } catch {
        return null;
    }
}

export function writeLastPrintedSale(saleId: number): void {
    try {
        sessionStorage.setItem(KEY, String(saleId));
    } catch {
        // Storage unavailable: the page still remembers it while it stays open.
    }
}
