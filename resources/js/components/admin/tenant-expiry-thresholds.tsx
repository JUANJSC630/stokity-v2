import { INPUT, OUTLINE_ACTION, PRIMARY_BUTTON } from '@/components/admin/styles';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import toast from 'react-hot-toast';

interface Rule {
    red_days: number | null;
    yellow_days: number | null;
    return_days?: number | null;
}

export interface ExpiryThresholds {
    defaults: { red_days: number; yellow_days: number };
    business: Rule | null;
    suppliers: { id: number; name: string; rule: Rule | null }[];
}

const PRESETS = [
    { label: 'Droguería comercial', red: 60, yellow: 120 },
    { label: 'Guía 3 / 6 meses', red: 90, yellow: 180 },
    { label: 'Hospitalaria', red: 120, yellow: 240 },
];

const visitOptions = {
    preserveScroll: true,
    onError: (errors: Record<string, string>) => toast.error(Object.values(errors)[0] ?? 'No se pudo guardar el cambio.'),
};

const toNumber = (value: string): number | null => (value.trim() === '' ? null : Number(value));

function DaysInput({
    id,
    label,
    value,
    onChange,
    placeholder,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
}) {
    return (
        <label htmlFor={id} className="flex flex-col gap-1 text-xs font-medium">
            {label}
            <input
                id={id}
                type="number"
                min={0}
                inputMode="numeric"
                value={value}
                placeholder={placeholder}
                onChange={(event) => onChange(event.target.value)}
                className={INPUT}
            />
        </label>
    );
}

function SupplierRow({ tenantId, supplier, fallback }: { tenantId: number; supplier: ExpiryThresholds['suppliers'][number]; fallback: Rule }) {
    const [red, setRed] = useState(supplier.rule?.red_days?.toString() ?? '');
    const [yellow, setYellow] = useState(supplier.rule?.yellow_days?.toString() ?? '');
    const [returns, setReturns] = useState(supplier.rule?.return_days?.toString() ?? '');
    const url = `/admin/tenants/${tenantId}/expiry-thresholds/suppliers/${supplier.id}`;

    return (
        <li className="grid grid-cols-2 items-end gap-3 border-b border-border/40 px-4 py-3 last:border-b-0 sm:grid-cols-[minmax(0,1.4fr)_repeat(3,minmax(0,1fr))_9.5rem]">
            <span className="col-span-2 text-sm font-semibold sm:col-span-1 sm:self-center">{supplier.name}</span>
            <DaysInput
                id={`red-${supplier.id}`}
                label="Rojo hasta (días)"
                value={red}
                onChange={setRed}
                placeholder={`${fallback.red_days} (negocio)`}
            />
            <DaysInput
                id={`yellow-${supplier.id}`}
                label="Amarillo hasta (días)"
                value={yellow}
                onChange={setYellow}
                placeholder={`${fallback.yellow_days} (negocio)`}
            />
            <DaysInput
                id={`return-${supplier.id}`}
                label="Acepta devoluciones hasta (días antes)"
                value={returns}
                onChange={setReturns}
                placeholder="No registrado"
            />
            <span className="col-span-2 flex gap-2 sm:col-span-1">
                <button
                    type="button"
                    className={PRIMARY_BUTTON}
                    onClick={() =>
                        router.put(url, { red_days: toNumber(red), yellow_days: toNumber(yellow), return_days: toNumber(returns) }, visitOptions)
                    }
                >
                    Guardar
                </button>
                {supplier.rule && (
                    <button
                        type="button"
                        className={OUTLINE_ACTION}
                        onClick={() =>
                            router.delete(url, {
                                ...visitOptions,
                                onSuccess: () => {
                                    setRed('');
                                    setYellow('');
                                    setReturns('');
                                },
                            })
                        }
                    >
                        Quitar
                    </button>
                )}
            </span>
        </li>
    );
}

/**
 * Super-admin-only rules of a tenant's expiry traffic light (optional
 * "batches" module): the business rule, with shortcuts, and per-supplier
 * rules with the supplier's return window. The business never sees them.
 */
export function TenantExpiryThresholds({ tenantId, thresholds }: { tenantId: number; thresholds: ExpiryThresholds }) {
    const current = thresholds.business ?? thresholds.defaults;
    const [red, setRed] = useState(String(current.red_days ?? thresholds.defaults.red_days));
    const [yellow, setYellow] = useState(String(current.yellow_days ?? thresholds.defaults.yellow_days));
    const businessRule: Rule = { red_days: Number(red), yellow_days: Number(yellow) };

    const saveBusiness = (nextRed: number, nextYellow: number) =>
        router.put(`/admin/tenants/${tenantId}/expiry-thresholds`, { red_days: nextRed, yellow_days: nextYellow }, visitOptions);

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-col gap-3 rounded-2xl border border-border/60 bg-card p-4">
                <p className="text-xs text-muted-foreground">
                    Regla del negocio (se usa si el proveedor no tiene una propia). Vencido: la fecha ya pasó. Verde: más de {yellow} días.
                </p>
                <div className="grid grid-cols-2 items-end gap-3 sm:flex sm:flex-wrap">
                    <DaysInput id="business-red" label="Rojo hasta (días)" value={red} onChange={setRed} />
                    <DaysInput id="business-yellow" label="Amarillo hasta (días)" value={yellow} onChange={setYellow} />
                    <button
                        type="button"
                        className={`${PRIMARY_BUTTON} col-span-2 sm:col-span-1`}
                        onClick={() => saveBusiness(Number(red), Number(yellow))}
                    >
                        Guardar regla
                    </button>
                </div>
                <div className="flex flex-wrap items-center gap-2 text-xs">
                    <span className="text-muted-foreground">Atajos:</span>
                    {PRESETS.map((preset) => (
                        <button
                            key={preset.label}
                            type="button"
                            className={OUTLINE_ACTION}
                            onClick={() => {
                                setRed(String(preset.red));
                                setYellow(String(preset.yellow));
                                saveBusiness(preset.red, preset.yellow);
                            }}
                        >
                            {preset.label} · {preset.red} / {preset.yellow}
                        </button>
                    ))}
                </div>
            </div>

            {thresholds.suppliers.length > 0 && (
                <div className="overflow-hidden rounded-2xl border border-border/60 bg-card">
                    <p className="border-b border-border/40 px-4 py-3 text-xs text-muted-foreground">
                        Por proveedor o laboratorio. «Acepta devoluciones hasta» convierte el semáforo en una fecha límite: «Devolver antes del…».
                        Campos vacíos usan la regla del negocio.
                    </p>
                    <ul>
                        {thresholds.suppliers.map((supplier) => (
                            <SupplierRow key={supplier.id} tenantId={tenantId} supplier={supplier} fallback={businessRule} />
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
