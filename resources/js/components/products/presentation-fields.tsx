import { INPUT_CLASS } from '@/components/sales/form-fields';
import { CurrencyInput } from '@/components/ui/currency-input';
import { formatCurrency } from '@/lib/format';
import { type ProductPresentation } from '@/types';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

export type PresentationRow = { id: number | null; name: string; units: number | ''; barcode: string };

export type PresentationData = { presentations: PresentationRow[]; sync_presentations: boolean };

const MAX_PRESENTATIONS = 10;

export const emptyPresentations = (source?: ProductPresentation[] | null): PresentationData => ({
    presentations: (source ?? []).map((presentation) => ({
        id: presentation.id,
        name: presentation.name,
        units: presentation.units,
        barcode: presentation.barcode ?? '',
    })),
    sync_presentations: true,
});

/**
 * Unit price for a box price: rounded up to the business multiple (set by
 * the platform owner), or up to the whole peso without one, so selling the
 * units never brings in less than the box.
 */
export function unitPriceFor(boxPrice: number, units: number, rounding: number | null): number {
    if (boxPrice <= 0 || units < 1) return 0;
    const step = rounding ?? 1;
    // The epsilon keeps 45000 / 30 = 1500 from becoming 1501 through float error.
    return Math.ceil(boxPrice / units / step - 1e-9) * step;
}

interface PresentationFieldsProps {
    rows: PresentationRow[];
    errors: Record<string, string | undefined>;
    rounding: number | null;
    onChange: (rows: PresentationRow[]) => void;
    onUseUnitPrice: (price: number) => void;
}

/**
 * Optional "presentations" module: the boxes and blisters of a product and
 * how many units each holds. Stock and prices stay in units; the helper
 * only derives the unit price from a box price.
 */
export function PresentationFields({ rows, errors, rounding, onChange, onUseUnitPrice }: PresentationFieldsProps) {
    const [helperIndex, setHelperIndex] = useState(0);
    const [boxPrice, setBoxPrice] = useState(0);

    const update = (index: number, changes: Partial<PresentationRow>) => onChange(rows.map((row, i) => (i === index ? { ...row, ...changes } : row)));
    const remove = (index: number) => {
        onChange(rows.filter((_, i) => i !== index));
        setHelperIndex(0);
    };

    const helperRow = rows[helperIndex] ?? rows[0];
    const helperUnits = Number(helperRow?.units) || 0;
    const unitPrice = unitPriceFor(boxPrice, helperUnits, rounding);

    return (
        <section className="rounded-2xl border border-border/60 bg-card">
            <header className="px-5 pt-4 pb-3">
                <h2 className="text-xs font-medium tracking-wide text-muted-foreground uppercase">Presentaciones</h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    Cajas o blísteres y cuántas unidades traen. El stock y el precio de venta siguen siendo por unidad.
                </p>
            </header>
            <div className="flex flex-col gap-3 px-5 pb-5">
                {rows.length > 0 && (
                    <ul className="flex flex-col gap-3">
                        {rows.map((row, index) => (
                            <li
                                key={row.id ?? `new-${index}`}
                                className="grid grid-cols-2 items-start gap-2 sm:grid-cols-[minmax(0,1.4fr)_6rem_minmax(0,1fr)_auto]"
                            >
                                <label className="col-span-2 flex flex-col gap-1 text-xs font-medium sm:col-span-1">
                                    Nombre
                                    <input
                                        value={row.name}
                                        maxLength={60}
                                        placeholder="Ej: Caja x30"
                                        onChange={(event) => update(index, { name: event.target.value })}
                                        className={INPUT_CLASS}
                                    />
                                    {errors[`presentations.${index}.name`] && (
                                        <span role="alert" className="text-xs font-normal text-destructive-foreground">
                                            {errors[`presentations.${index}.name`]}
                                        </span>
                                    )}
                                </label>
                                <label className="flex flex-col gap-1 text-xs font-medium">
                                    Unidades
                                    <input
                                        type="number"
                                        inputMode="numeric"
                                        min={2}
                                        value={row.units}
                                        onChange={(event) => update(index, { units: event.target.value === '' ? '' : Number(event.target.value) })}
                                        className={INPUT_CLASS}
                                    />
                                    {errors[`presentations.${index}.units`] && (
                                        <span role="alert" className="text-xs font-normal text-destructive-foreground">
                                            {errors[`presentations.${index}.units`]}
                                        </span>
                                    )}
                                </label>
                                <label className="flex flex-col gap-1 text-xs font-medium">
                                    <span>
                                        Código de barras <span className="font-normal text-muted-foreground">(opcional)</span>
                                    </span>
                                    <input
                                        value={row.barcode}
                                        maxLength={64}
                                        onChange={(event) => update(index, { barcode: event.target.value })}
                                        className={INPUT_CLASS}
                                    />
                                    {errors[`presentations.${index}.barcode`] && (
                                        <span role="alert" className="text-xs font-normal text-destructive-foreground">
                                            {errors[`presentations.${index}.barcode`]}
                                        </span>
                                    )}
                                </label>
                                <button
                                    type="button"
                                    aria-label={`Quitar ${row.name || 'presentación'}`}
                                    onClick={() => remove(index)}
                                    className="col-span-2 flex h-11 touch-target items-center justify-center rounded-lg border border-border/60 text-muted-foreground hover:bg-muted hover:text-red-600 sm:col-span-1 sm:mt-5 sm:h-9 sm:w-9"
                                >
                                    <Trash2 className="size-4" aria-hidden="true" />
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
                {errors.presentations && (
                    <p role="alert" className="text-xs text-destructive-foreground">
                        {errors.presentations}
                    </p>
                )}
                {rows.length < MAX_PRESENTATIONS && (
                    <button
                        type="button"
                        onClick={() => onChange([...rows, { id: null, name: '', units: '', barcode: '' }])}
                        className="flex h-11 touch-target items-center gap-2 self-start rounded-lg border border-dashed border-border px-3 text-sm font-medium hover:bg-muted sm:h-9"
                    >
                        <Plus className="size-4" aria-hidden="true" />
                        Agregar presentación
                    </button>
                )}

                {rows.some((row) => Number(row.units) >= 2) && (
                    <div className="mt-1 flex flex-col gap-2 rounded-xl bg-muted/50 p-3">
                        <p className="text-xs font-medium">Calcular el precio por unidad</p>
                        <div className="grid grid-cols-2 items-end gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
                            <label className="flex flex-col gap-1 text-xs">
                                Presentación
                                <select value={helperIndex} onChange={(event) => setHelperIndex(Number(event.target.value))} className={INPUT_CLASS}>
                                    {rows.map((row, index) =>
                                        Number(row.units) >= 2 ? (
                                            <option key={row.id ?? `new-${index}`} value={index}>
                                                {row.name || `${row.units} unidades`}
                                            </option>
                                        ) : null,
                                    )}
                                </select>
                            </label>
                            <label className="flex flex-col gap-1 text-xs">
                                Precio de la presentación
                                <CurrencyInput value={boxPrice} onChange={setBoxPrice} className={INPUT_CLASS} />
                            </label>
                            <button
                                type="button"
                                disabled={unitPrice <= 0}
                                onClick={() => onUseUnitPrice(unitPrice)}
                                className="col-span-2 h-11 rounded-lg border border-border/60 bg-card px-3 text-sm font-medium hover:bg-muted disabled:opacity-50 sm:col-span-1 sm:h-9"
                            >
                                Usar {unitPrice > 0 ? formatCurrency(unitPrice) : ''} por unidad
                            </button>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            {rounding ? `Se redondea hacia arriba a múltiplos de ${formatCurrency(rounding)}.` : 'Se redondea hacia arriba al peso.'}{' '}
                            El precio que se guarda es el de una unidad.
                        </p>
                    </div>
                )}
            </div>
        </section>
    );
}
