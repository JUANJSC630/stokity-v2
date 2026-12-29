import { paymentMethodLabel } from '@/components/sales/sale-status';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { defaultActiveMethod, equivalentActiveMethod } from '@/lib/pos-payment-method';
import { cn } from '@/lib/utils';
import { useEffect, useRef, useState } from 'react';

export interface PaymentMethod {
    id: number;
    name: string;
    code: string;
    description: string | null;
    is_active: boolean;
    sort_order: number;
}

interface PaymentMethodSelectProps {
    value: string | undefined;
    onValueChange: (value: string) => void;
    error?: string;
    required?: boolean;
    label?: string;
    placeholder?: string;
    /** Extra classes for the trigger, e.g. a taller touch target. */
    triggerClassName?: string;
    /** The active methods when the screen already has them (null while it loads them): the select then does not ask for them again. */
    methods?: PaymentMethod[] | null;
}

export default function PaymentMethodSelect({
    value,
    onValueChange,
    error,
    required = false,
    label = 'Método de Pago',
    placeholder = 'Seleccione método de pago',
    triggerClassName,
    methods,
}: PaymentMethodSelectProps) {
    const provided = methods !== undefined;
    const [fetched, setFetched] = useState<PaymentMethod[] | null>(null);
    const [failed, setFailed] = useState(false);
    const paymentMethods = (provided ? methods : fetched) ?? [];
    const loading = !failed && (provided ? methods : fetched) === null;
    // The list answers later than the screen draws: what was chosen meanwhile must not be overwritten by the default.
    const valueRef = useRef(value);
    valueRef.current = value;
    const onValueChangeRef = useRef(onValueChange);
    onValueChangeRef.current = onValueChange;

    useEffect(() => {
        if (provided) return;
        fetch(route('api.payment-methods.active'))
            .then((response) => (response.ok ? (response.json() as Promise<PaymentMethod[]>) : Promise.reject(new Error(response.statusText))))
            .then(setFetched)
            .catch((error) => {
                console.error('Error fetching payment methods:', error);
                setFailed(true);
            });
    }, [provided]);

    const list = provided ? methods : fetched;
    useEffect(() => {
        if (list === null || list.length === 0) return;
        const current = valueRef.current;
        if (!current) {
            const fallback = defaultActiveMethod(list);
            if (fallback) onValueChangeRef.current(fallback);
        } else if (!list.some((method) => method.code === current)) {
            // The saved method is no longer in the active list: use its current equivalent when there is one.
            const equivalent = equivalentActiveMethod(current, list);
            if (equivalent) onValueChangeRef.current(equivalent);
        }
    }, [list]);

    if (loading) {
        return (
            <div className="space-y-2">
                {label && (
                    <Label htmlFor="payment_method">
                        {label} {required && <span className="text-destructive-foreground">*</span>}
                    </Label>
                )}
                {/* Its own key: reusing this instance for the loaded list makes Radix clear the saved value inside a form. */}
                <Select key="loading" disabled>
                    <SelectTrigger
                        id="payment_method"
                        aria-label={label ? undefined : 'Método de pago'}
                        className={cn('w-full bg-white text-black dark:bg-neutral-800 dark:text-neutral-100', triggerClassName)}
                    >
                        <SelectValue placeholder="Cargando métodos de pago..." />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="loading">Cargando...</SelectItem>
                    </SelectContent>
                </Select>
            </div>
        );
    }

    // Asegurar que el valor nunca sea una cadena vacía y que esté en la lista de métodos disponibles
    const isListed = Boolean(value) && paymentMethods.some((method) => method.code === value);
    // A saved method that is not active any more stays visible (instead of an empty select) so the sale reads as it was recorded.
    const retiredValue = value && !isListed && value !== 'no-methods' ? value : undefined;
    const safeValue = isListed ? value : retiredValue;

    return (
        <div className="space-y-2">
            {label && (
                <Label htmlFor="payment_method">
                    {label} {required && <span className="text-destructive-foreground">*</span>}
                </Label>
            )}
            {/* Radix reports '' when its hidden native select loses the option; no method has an empty code. */}
            <Select key="ready" value={safeValue} onValueChange={(next) => next && onValueChange(next)}>
                <SelectTrigger
                    id="payment_method"
                    aria-label={label ? undefined : 'Método de pago'}
                    className={cn('w-full bg-white text-black dark:bg-neutral-800 dark:text-neutral-100', triggerClassName)}
                >
                    <SelectValue placeholder={placeholder} />
                </SelectTrigger>
                <SelectContent>
                    {retiredValue && (
                        <SelectItem value={retiredValue} disabled>
                            {paymentMethodLabel(retiredValue)} (ya no disponible)
                        </SelectItem>
                    )}
                    {paymentMethods.length > 0 ? (
                        paymentMethods.map((method) => (
                            <SelectItem key={method.id} value={method.code}>
                                {method.name}
                            </SelectItem>
                        ))
                    ) : (
                        <SelectItem value="no-methods" disabled>
                            No hay métodos de pago disponibles
                        </SelectItem>
                    )}
                </SelectContent>
            </Select>
            {error && <p className="text-sm text-destructive-foreground">{error}</p>}
        </div>
    );
}
