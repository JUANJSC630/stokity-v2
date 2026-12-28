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

/** Codes the app has used for the same method over time; the active list decides which one is current. */
export const EQUIVALENT_CODES: Record<string, string> = {
    transfer: 'bank_transfer',
    bank_transfer: 'transfer',
    efectivo: 'cash',
    cash: 'efectivo',
};

/** The active method that now stands for an old code (transfer and bank_transfer, efectivo and cash), if there is one. */
export const equivalentActiveMethod = (code: string, active: readonly { code: string }[]): string | null =>
    active.find((method) => method.code === EQUIVALENT_CODES[code])?.code ?? null;

/** The method used when none was chosen: cash, else the first active one; null when none is active. */
export const defaultActiveMethod = (active: readonly { code: string }[]): string | null =>
    (active.find((method) => method.code === 'cash') ?? active[0])?.code ?? null;

/** The method to use among the active ones: the same one, its current equivalent or the default; null when none is active. */
export function resolveActiveMethod(code: string, active: readonly { code: string }[]): string | null {
    if (active.some((method) => method.code === code)) return code;

    return equivalentActiveMethod(code, active) ?? defaultActiveMethod(active);
}
