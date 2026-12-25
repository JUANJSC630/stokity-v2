import { paymentMethodLabel } from '@/components/sales/sale-status';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

/** How to write a payment method: the name this business gave it, never its internal code ("bank_transfer"). */
export function usePaymentMethodLabel(): (code: string | null | undefined) => string {
    const names = usePage<SharedData>().props?.paymentMethodNames;

    return (code) => names?.[code ?? ''] ?? paymentMethodLabel(code);
}
