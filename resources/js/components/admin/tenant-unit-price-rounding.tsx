import { OUTLINE_ACTION } from '@/components/admin/styles';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import toast from 'react-hot-toast';

export interface UnitPriceRounding {
    value: number | null;
    options: number[];
}

/**
 * Super-admin-only rounding of the unit price a business derives from a box
 * price (optional "presentations" module). Rounding is always up, so the
 * units never bring in less than the box.
 */
export function TenantUnitPriceRounding({ tenantId, rounding }: { tenantId: number; rounding: UnitPriceRounding }) {
    const save = (value: number | null) =>
        router.put(
            `/admin/tenants/${tenantId}/unit-price-rounding`,
            { rounding: value },
            {
                preserveScroll: true,
                onError: (errors) => toast.error(Object.values(errors)[0] ?? 'No se pudo guardar el cambio.'),
            },
        );

    const choices: { label: string; value: number | null }[] = [
        { label: 'Al peso', value: null },
        ...rounding.options.map((option) => ({ label: `Múltiplos de ${option}`, value: option })),
    ];

    return (
        <div className="flex flex-col gap-3 rounded-2xl border border-border/60 bg-card p-4">
            <p className="text-xs text-muted-foreground">
                Al calcular el precio por unidad desde el precio de una caja, el resultado se redondea hacia arriba a esta cifra. Solo afecta esa
                ayuda del formulario de producto; el total de las ventas no se redondea.
            </p>
            <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Redondeo del precio por unidad">
                {choices.map((choice) => (
                    <button
                        key={choice.label}
                        type="button"
                        role="radio"
                        aria-checked={rounding.value === choice.value}
                        onClick={() => save(choice.value)}
                        className={cn(
                            OUTLINE_ACTION,
                            rounding.value === choice.value && 'border-foreground bg-foreground text-background hover:bg-foreground',
                        )}
                    >
                        {choice.label}
                    </button>
                ))}
            </div>
        </div>
    );
}
