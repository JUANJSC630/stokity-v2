const PREFIX = 'stokity_pos_payment:';

/** Where the payment method a cashier chose is remembered: one per business, user and branch, so a shared computer keeps each cashier's own. */
export const paymentMethodKey = (user: { id: number; tenant_id?: unknown }, branchId: string): string =>
    `${PREFIX}${String(user.tenant_id ?? '')}:${user.id}:${branchId}`;

// Storage can throw (private windows, blocked cookies): the POS then simply starts from the default method on each visit.
export function readPaymentMethod(key: string): string {
    try {
        return localStorage.getItem(key) ?? '';
    } catch {
        return '';
    }
}

export function writePaymentMethod(key: string, code: string): void {
    try {
        if (code === '') localStorage.removeItem(key);
        else localStorage.setItem(key, code);
    } catch {
        // See above.
    }
}

/** The method after the one chosen (or before it, going back), wrapping around; the first one when the current one is not in the list. */
export function cyclePaymentMethod(codes: readonly string[], current: string, step: 1 | -1): string | null {
    if (codes.length === 0) return null;
    const at = codes.indexOf(current);
    if (at === -1) return codes[step === 1 ? 0 : codes.length - 1];

    return codes[(at + step + codes.length) % codes.length];
}
