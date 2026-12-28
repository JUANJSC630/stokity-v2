import { paymentMethodLabel } from '@/components/sales/sale-status';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { EQUIVALENT_CODES } from '@/lib/pos-payment-method';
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
}

export default function PaymentMethodSelect({
    value,
    onValueChange,
    error,
    required = false,
    label = 'Método de Pago',
    placeholder = 'Seleccione método de pago',
    triggerClassName,
}: PaymentMethodSelectProps) {
    const [paymentMethods, setPaymentMethods] = useState<PaymentMethod[]>([]);
    const [loading, setLoading] = useState(true);
    // The list answers later than the screen draws: what was chosen meanwhile must not be overwritten by the default.
    const valueRef = useRef(value);
    valueRef.current = value;
    const onValueChangeRef = useRef(onValueChange);
    onValueChangeRef.current = onValueChange;

    useEffect(() => {
        const fetchPaymentMethods = async () => {
            try {
                const response = await fetch('/api/payment-methods/active');
                if (response.ok) {
                    const data: PaymentMethod[] = await response.json();
                    setPaymentMethods(data);

                    // Auto-select default when no value is set:
                    // prefer 'cash', otherwise the first available method.
                    const current = valueRef.current;
                    if (!current && data.length > 0) {
                        const defaultMethod = data.find((m) => m.code === 'cash') ?? data[0];
                        onValueChangeRef.current(defaultMethod.code);
                    } else if (current && !data.some((m) => m.code === current)) {
                        // The saved method is no longer in the active list: use its current equivalent when there is one.
                        const equivalent = data.find((m) => m.code === EQUIVALENT_CODES[current]);
                        if (equivalent) onValueChangeRef.current(equivalent.code);
                    }
                } else {
                    console.error('Error fetching payment methods:', response.statusText);
                }
            } catch (error) {
                console.error('Error fetching payment methods:', error);
            } finally {
                setLoading(false);
            }
        };

        fetchPaymentMethods();
    }, []);

    if (loading) {
        return (
            <div className="space-y-2">
                {label && (
                    <Label htmlFor="payment_method">
                        {label} {required && <span className="text-red-500">*</span>}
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
                    {label} {required && <span className="text-red-500">*</span>}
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
            {error && <p className="text-sm text-red-500">{error}</p>}
        </div>
    );
}
