import { type ProductControlFlags } from '@/types';
import { useEffect, useState } from 'react';

/** A type and not an interface: Inertia only takes payloads with an index signature. */
type Prescription = {
    prescription_number: string;
    prescriber_name: string;
};

const EMPTY: Prescription = { prescription_number: '', prescriber_name: '' };

export const PRESCRIPTION_FIELD_ID = 'dispensing-prescription';

export type ControlledDispensing = Prescription & {
    /** Something in the cart is controlled: the sale needs a client and a prescription. */
    needed: boolean;
    set: (key: keyof Prescription, value: string) => void;
    /** What is still missing to charge or deliver, or null. */
    missing: (identifiedClient: boolean) => string | null;
    /** What the sale sends about it: nothing when nothing is controlled. */
    payload: { dispensing?: Prescription };
    reset: () => void;
};

/**
 * The prescription of the controlled products of the cart (optional "controlled_drugs" module). It belongs to that cart
 * only: once nothing in it is controlled it is forgotten, so it can never end up on the sale of the next patient.
 */
export function useControlledDispensing(cart: { product: { control?: ProductControlFlags | null } }[]): ControlledDispensing {
    const [data, setData] = useState(EMPTY);
    const needed = cart.some((item) => item.product.control?.is_controlled);
    const reset = () => setData(EMPTY);

    useEffect(() => {
        if (!needed) reset();
    }, [needed]);

    return {
        ...data,
        needed,
        set: (key, value) => setData((current) => ({ ...current, [key]: value })),
        missing: (identifiedClient) => {
            if (!needed) return null;
            if (!identifiedClient) return 'Hay un producto de control especial: elige al cliente que lo recibe';

            return data.prescription_number.trim() === '' ? 'Hay un producto de control especial: escribe el número de la fórmula médica' : null;
        },
        payload: needed ? { dispensing: data } : {},
        reset,
    };
}
