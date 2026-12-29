import { INPUT_CLASS } from '@/components/sales/form-fields';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

export interface WriteOffLot {
    id: number;
    batch_number: string;
    remaining: number;
    expired: boolean;
}

const EMPTY = { quantity: '', reason: '', destination: '', notes: '' };

const REASONS = [
    { value: 'expired', label: 'Vencido' },
    { value: 'damaged', label: 'Dañado' },
    { value: 'other', label: 'Otro' },
];

const DESTINATIONS = [
    { value: 'supplier_return', label: 'Devolución al proveedor' },
    { value: 'write_off', label: 'Desecho' },
];

function Choice({
    name,
    label,
    options,
    value,
    onChange,
    error,
}: {
    name: string;
    label: string;
    options: { value: string; label: string }[];
    value: string;
    onChange: (value: string) => void;
    error?: string;
}) {
    return (
        <fieldset className="flex flex-col gap-1.5">
            <legend className="mb-1.5 text-xs font-medium">{label}</legend>
            <div className="flex flex-wrap gap-2" role="radiogroup" aria-label={label}>
                {options.map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        role="radio"
                        aria-checked={value === option.value}
                        name={name}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            'h-11 touch-target rounded-lg border px-3 text-sm font-medium transition-colors sm:h-9',
                            value === option.value ? 'border-foreground bg-foreground text-background' : 'border-border/60 bg-card hover:bg-muted',
                        )}
                    >
                        {option.label}
                    </button>
                ))}
            </div>
            {error && <p className="text-xs text-red-600 dark:text-red-400">{error}</p>}
        </fieldset>
    );
}

/**
 * "Dar de baja" one lot (optional "batches" module, option "write_off"):
 * how many units, why and where they go. The lot and the product's stock
 * go down together on the server.
 */
export function WriteOffDialog({ lot, onClose }: { lot: WriteOffLot | null; onClose: () => void }) {
    const form = useForm({ ...EMPTY });

    const open = lot !== null;

    const close = () => {
        // Explicit values: after a successful submit Inertia makes the sent data the form's defaults.
        form.setData({ ...EMPTY });
        form.clearErrors();
        onClose();
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (!lot) return;
        // An expired lot shows "Vencido" pre-selected: send it unless the user picked another reason.
        form.transform((data) => ({ ...data, reason: data.reason || (lot.expired ? 'expired' : '') }));
        form.post(`/batches/${lot.id}/write-off`, {
            preserveScroll: true,
            onSuccess: close,
        });
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && !form.processing && close()}>
            <DialogContent className="max-w-md">
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>Dar de baja · lote {lot?.batch_number}</DialogTitle>
                        <DialogDescription>
                            Quedan {lot?.remaining} unidades en este lote. Las que des de baja salen del lote y del stock del producto.
                        </DialogDescription>
                    </DialogHeader>

                    <label htmlFor="write-off-quantity" className="flex flex-col gap-1.5 text-xs font-medium">
                        Unidades
                        <input
                            id="write-off-quantity"
                            type="number"
                            inputMode="numeric"
                            min={1}
                            max={lot?.remaining}
                            value={form.data.quantity}
                            onChange={(event) => form.setData('quantity', event.target.value)}
                            className={INPUT_CLASS}
                            autoFocus
                        />
                        {form.errors.quantity && <span className="text-xs font-normal text-red-600 dark:text-red-400">{form.errors.quantity}</span>}
                    </label>
                    {lot && (
                        <button
                            type="button"
                            onClick={() => form.setData('quantity', String(lot.remaining))}
                            className="-mt-2 self-start text-xs font-medium text-muted-foreground underline underline-offset-2 hover:text-foreground"
                        >
                            Todo el lote ({lot.remaining})
                        </button>
                    )}

                    <Choice
                        name="reason"
                        label="Motivo"
                        options={REASONS}
                        value={form.data.reason || (lot?.expired ? 'expired' : '')}
                        onChange={(value) => form.setData('reason', value)}
                        error={form.errors.reason}
                    />
                    <Choice
                        name="destination"
                        label="Destino"
                        options={DESTINATIONS}
                        value={form.data.destination}
                        onChange={(value) => form.setData('destination', value)}
                        error={form.errors.destination}
                    />

                    <label htmlFor="write-off-notes" className="flex flex-col gap-1.5 text-xs font-medium">
                        <span>
                            Nota <span className="font-normal text-muted-foreground">(opcional)</span>
                        </span>
                        <input
                            id="write-off-notes"
                            type="text"
                            maxLength={255}
                            value={form.data.notes}
                            onChange={(event) => form.setData('notes', event.target.value)}
                            placeholder="Ej.: acta de devolución 123"
                            className={INPUT_CLASS}
                        />
                    </label>

                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button type="button" variant="outline" onClick={close} disabled={form.processing} className="h-11 touch-target sm:h-10">
                            Cancelar
                        </Button>
                        <Button type="submit" variant="destructive" disabled={form.processing} className="h-11 touch-target sm:h-10">
                            {form.processing ? 'Guardando…' : 'Dar de baja'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
