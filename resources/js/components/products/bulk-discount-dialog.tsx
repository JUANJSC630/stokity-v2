import { BulkProductPicker } from '@/components/products/bulk-product-picker';
import { INPUT_CLASS, LabeledField } from '@/components/sales/form-fields';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { formatDateOnly } from '@/lib/format';
import { cn } from '@/lib/utils';
import { useEffect, useState } from 'react';

/** `picked` is the list inside the dialog; `selected` the products ticked in the catalog; `filtered` all those the catalog shows. */
export type DiscountScope = 'picked' | 'selected' | 'filtered';

export interface BulkDiscountSubmit {
    scope: DiscountScope;
    /** The products chosen in the dialog's list, when the scope is `picked`. */
    productIds?: number[];
    /** null takes the promotion off. */
    percent: number | null;
    endsOn: string | null;
}

interface BulkDiscountDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** How many articles are ticked in the list. */
    selectedCount: number;
    /** How many articles the filter the list is showing matches. */
    filteredTotal: number;
    /** The filter in words, so nobody applies a discount to a list they did not mean. */
    filterLabel: string;
    busy: boolean;
    onSubmit: (submit: BulkDiscountSubmit) => void;
    /** For the category choice of the list inside the dialog. */
    categories?: { id: number; name: string }[];
    /** What is being set: a promotion (with a last day) or the sellers' commission (no date). */
    kind?: 'discount' | 'commission';
}

const plural = (count: number) => `${count} ${count === 1 ? 'artículo' : 'artículos'}`;

/** Puts one promotion on many products at once, or takes it off. It asks once more before changing anything. */
export function BulkDiscountDialog({
    open,
    onOpenChange,
    selectedCount,
    filteredTotal,
    filterLabel,
    busy,
    onSubmit,
    categories = [],
    kind = 'discount',
}: BulkDiscountDialogProps) {
    const commission = kind === 'commission';
    const [scope, setScope] = useState<DiscountScope>(selectedCount > 0 ? 'selected' : 'picked');
    const [picked, setPicked] = useState<Set<number>>(new Set());
    const [percent, setPercent] = useState<number | ''>('');
    const [endsOn, setEndsOn] = useState('');
    const [step, setStep] = useState<'form' | 'confirm'>('form');
    const [removing, setRemoving] = useState(false);
    const [error, setError] = useState('');

    // Every time it opens it starts clean and on the scope that makes sense.
    useEffect(() => {
        if (open) {
            setScope(selectedCount > 0 ? 'selected' : 'picked');
            setPicked(new Set());
            setPercent('');
            setEndsOn('');
            setStep('form');
            setRemoving(false);
            setError('');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const target = scope === 'picked' ? picked.size : scope === 'selected' ? selectedCount : filteredTotal;

    const askToApply = () => {
        if (percent === '' || percent <= 0 || (commission ? percent > 100 : percent >= 100)) {
            setError(commission ? 'Escribe una comisión mayor que 0 y hasta 100.' : 'Escribe un descuento mayor que 0 y menor que 100.');
            return;
        }
        setError('');
        setRemoving(false);
        setStep('confirm');
    };

    const askToRemove = () => {
        setError('');
        setRemoving(true);
        setStep('confirm');
    };

    const confirm = () =>
        onSubmit({
            scope,
            productIds: scope === 'picked' ? Array.from(picked) : undefined,
            percent: removing ? null : (percent as number),
            endsOn: removing || commission || endsOn === '' ? null : endsOn,
        });

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[92vh] grid-cols-[minmax(0,1fr)] overflow-x-hidden overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>
                        {step === 'confirm' ? 'Confirma el cambio' : commission ? 'Comisión a varios productos' : 'Descuento a varios productos'}
                    </DialogTitle>
                    <DialogDescription>
                        {commission
                            ? step === 'confirm'
                                ? 'Revisa antes de aplicar. La comisión se calcula al vender: las ventas que ya hiciste no cambian.'
                                : 'Es lo que gana el vendedor por cada venta, sobre el precio de lista. Solo la genera un producto sin IVA.'
                            : step === 'confirm'
                              ? 'Revisa antes de aplicar. El descuento se aplica solo en el punto de venta y se puede quitar cuando quieras.'
                              : 'El punto de venta aplica el descuento al vender. Los servicios de precio variable no se tocan.'}
                    </DialogDescription>
                </DialogHeader>

                {step === 'form' ? (
                    <div className="flex flex-col gap-4">
                        <fieldset className="flex flex-col gap-2">
                            <legend className="mb-1 text-xs font-medium">¿A cuáles?</legend>
                            {(
                                [
                                    {
                                        value: 'picked',
                                        label:
                                            picked.size > 0
                                                ? `Elegir los productos en una lista (${picked.size} elegidos)`
                                                : 'Elegir los productos en una lista',
                                        disabled: false,
                                    },
                                    { value: 'selected', label: `Los ${plural(selectedCount)} marcados en la lista`, disabled: selectedCount === 0 },
                                    {
                                        value: 'filtered',
                                        label: `Todos los ${plural(filteredTotal)} del filtro actual`,
                                        disabled: filteredTotal === 0,
                                    },
                                ] as const
                            ).map((option) => (
                                <label
                                    key={option.value}
                                    className={cn(
                                        'flex min-h-11 cursor-pointer items-center gap-3 rounded-xl border px-4 py-2 text-sm',
                                        scope === option.value
                                            ? 'border-[var(--brand-primary)]/50 bg-[var(--brand-primary-soft)]'
                                            : 'border-border/60',
                                        option.disabled && 'cursor-not-allowed opacity-50',
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="bulk-scope"
                                        value={option.value}
                                        checked={scope === option.value}
                                        disabled={option.disabled}
                                        onChange={() => setScope(option.value)}
                                    />
                                    {option.label}
                                </label>
                            ))}
                            <p className="text-xs text-muted-foreground">Filtro actual: {filterLabel}.</p>
                        </fieldset>

                        {scope === 'picked' && <BulkProductPicker kind={kind} categories={categories} picked={picked} onChange={setPicked} />}

                        <LabeledField id="bulk_discount_percent" label={commission ? 'Comisión (%)' : 'Descuento (%)'} error={error}>
                            <div className="relative">
                                <input
                                    id="bulk_discount_percent"
                                    type="number"
                                    inputMode="decimal"
                                    step="0.01"
                                    min="0"
                                    max={commission ? '100' : '99.99'}
                                    placeholder="Ej: 10"
                                    className={cn(INPUT_CLASS, 'pr-8')}
                                    value={percent}
                                    onChange={(event) => {
                                        setPercent(event.target.value === '' ? '' : Number(event.target.value));
                                        setError('');
                                    }}
                                    onFocus={(event) => event.target.select()}
                                />
                                <span className="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-muted-foreground">%</span>
                            </div>
                        </LabeledField>

                        {!commission && (
                            <LabeledField id="bulk_discount_ends_on" label="Descuento hasta (opcional)">
                                <input
                                    id="bulk_discount_ends_on"
                                    type="date"
                                    className={INPUT_CLASS}
                                    value={endsOn}
                                    onChange={(event) => setEndsOn(event.target.value)}
                                />
                                <p className="text-xs text-muted-foreground">Último día con descuento. Vacío: sin fecha de fin.</p>
                            </LabeledField>
                        )}
                    </div>
                ) : (
                    <p role="status" className="rounded-xl bg-muted px-4 py-3 text-sm">
                        {commission
                            ? removing
                                ? `Se quitará la comisión de ${plural(target)}.`
                                : `Se pondrá ${percent} % de comisión a ${plural(target)}.`
                            : removing
                              ? `Se quitará el descuento de ${plural(target)}.`
                              : `Se aplicará ${percent} % de descuento${endsOn ? ` hasta el ${formatDateOnly(endsOn)}` : ''} a ${plural(target)}.`}
                        <span className="mt-1 block text-xs text-muted-foreground">
                            {scope === 'picked'
                                ? 'Elegidos en la lista del cuadro.'
                                : `Filtro: ${scope === 'filtered' ? filterLabel : 'los marcados en la lista'}.`}
                        </span>
                    </p>
                )}

                <DialogFooter className="gap-2 sm:gap-2">
                    {step === 'form' ? (
                        <>
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                                Cancelar
                            </Button>
                            <Button type="button" variant="outline" disabled={target === 0} onClick={askToRemove}>
                                {commission ? 'Quitar comisión' : 'Quitar descuento'}
                            </Button>
                            <Button type="button" disabled={target === 0} onClick={askToApply}>
                                {commission ? 'Aplicar comisión' : 'Aplicar descuento'}
                            </Button>
                        </>
                    ) : (
                        <>
                            <Button type="button" variant="outline" disabled={busy} onClick={() => setStep('form')}>
                                Volver
                            </Button>
                            <Button type="button" disabled={busy} onClick={confirm} autoFocus>
                                {busy ? 'Aplicando…' : 'Confirmar'}
                            </Button>
                        </>
                    )}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** The filter the catalog is showing, in words. */
export function describeFilters(
    filters: { search?: string; status?: string; category?: string; branch?: string; type?: string },
    categories: { id: number; name: string }[],
    branches: { id: number; name: string }[],
): string {
    const parts: string[] = [];
    if (filters.search) parts.push(`búsqueda «${filters.search}»`);
    if (filters.category && filters.category !== 'all')
        parts.push(`categoría ${categories.find((c) => String(c.id) === String(filters.category))?.name ?? filters.category}`);
    if (filters.branch && filters.branch !== 'all')
        parts.push(`sucursal ${branches.find((b) => String(b.id) === String(filters.branch))?.name ?? filters.branch}`);
    if (filters.type && filters.type !== 'all') parts.push(filters.type === 'servicio' ? 'solo servicios' : 'solo productos');
    if (filters.status === '1') parts.push('solo activos');
    if (filters.status === '0') parts.push('solo inactivos');

    return parts.length > 0 ? parts.join(' · ') : 'sin filtros (todo el catálogo)';
}
