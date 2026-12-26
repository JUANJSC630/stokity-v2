import { forgetSavedCarts, readSavedCart, writeSavedCart, type SavedCart } from '@/lib/pos-saved-cart';
import { useEffect, useRef, useState } from 'react';

interface SavedCartOptions {
    storageKey: string;
    user: { id: number; tenant_id?: unknown };
    /** The sale on screen. */
    current: SavedCart;
    /** Another cart is about to be loaded (a quote opened from the dashboard): the saved one must not come back over it. */
    skip: boolean;
    /** Puts the saved sale back on screen. It rejects when it could not be read from the server. */
    restore: (saved: SavedCart) => Promise<void>;
}

/** Keeps the sale of the POS in the tab while it is unfinished, and brings it back when the page opens again. */
export function useSavedCart({ storageKey, user, current, skip, restore }: SavedCartOptions): void {
    // Nothing is written until the saved cart is back, or the empty cart of a page that just opened would erase it.
    const [state, setState] = useState<'restoring' | 'ready' | 'failed'>('restoring');
    const started = useRef(false);

    useEffect(() => {
        if (started.current) return;
        started.current = true;
        forgetSavedCarts(user);
        const saved = skip ? null : readSavedCart(storageKey);
        if (!saved) {
            setState('ready');
            return;
        }
        restore(saved)
            .then(() => setState('ready'))
            .catch(() => setState('failed'));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const written = JSON.stringify(current);
    useEffect(() => {
        const cart = JSON.parse(written) as SavedCart;
        // After a failure the saved cart stays for the next reload, until a new sale takes its place.
        if (state === 'ready' || (state === 'failed' && cart.lines.length > 0)) {
            writeSavedCart(storageKey, cart);
            if (state === 'failed') setState('ready');
        }
    }, [written, state, storageKey]);
}
