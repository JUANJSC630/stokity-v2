const PREFIX = 'stokity_pos_cart:';

/**
 * The unfinished sale of a tab, so a reload, "Atrás" or an expired session does not lose it. It holds ids and quantities
 * only: prices and stock come from the server again, and nothing personal about the client is written (the notes are not
 * kept either, since people write names and phones in them).
 */
export interface SavedCart {
    lines: { id: number; quantity: number; /** Only for services whose price the cashier types. */ price?: number }[];
    clientId: string;
    discountType: 'none' | 'percentage' | 'fixed';
    discountValue: string;
    /** The quote being completed, if any. */
    pendingId: number | null;
    /** It was being sent to the server when it was written: a reload then cannot tell whether the sale went through. */
    sending: boolean;
    /** The last sale the page knew about when it was written, to recognise a newer one after a reload. */
    lastSaleId: number | null;
}

const userPrefix = (user: { id: number; tenant_id?: unknown }): string => `${PREFIX}${String(user.tenant_id ?? '')}:${user.id}:`;

export const savedCartKey = (user: { id: number; tenant_id?: unknown }, branchId: string): string => `${userPrefix(user)}${branchId}`;

// Storage can throw (private windows, blocked cookies): the POS then simply forgets the cart on a reload.
export function readSavedCart(key: string): SavedCart | null {
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) ?? 'null') as SavedCart | null;
        return Array.isArray(saved?.lines) && saved.lines.length > 0 ? saved : null;
    } catch {
        return null;
    }
}

export function writeSavedCart(key: string, cart: SavedCart): void {
    try {
        if (cart.lines.length === 0) sessionStorage.removeItem(key);
        else sessionStorage.setItem(key, JSON.stringify(cart));
    } catch {
        // See above.
    }
}

/** Forgets the saved carts: all of them when someone logs out, or those of everybody else when a user opens the POS. */
export function forgetSavedCarts(keepUser?: { id: number; tenant_id?: unknown }): void {
    try {
        Object.keys(sessionStorage)
            .filter((key) => key.startsWith(PREFIX) && !(keepUser && key.startsWith(userPrefix(keepUser))))
            .forEach((key) => sessionStorage.removeItem(key));
    } catch {
        // See above.
    }
}
