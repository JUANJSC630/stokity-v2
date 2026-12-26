import { INPUT_CLASS } from '@/components/sales/form-fields';
import { PRESCRIPTION_FIELD_ID, type ControlledDispensing } from '@/hooks/use-controlled-dispensing';
import { ShieldAlert } from 'lucide-react';

/** Asks for the prescription of the controlled products of the cart; draws nothing when there are none. */
export function ControlledDispensingFields({ dispensing, identifiedClient }: { dispensing: ControlledDispensing; identifiedClient: boolean }) {
    if (!dispensing.needed) return null;

    return (
        <section
            aria-label="Control especial"
            className="space-y-2 border-b border-red-200 bg-red-50 px-3 py-2.5 dark:border-red-900/50 dark:bg-red-950/30"
        >
            <p className="flex items-start gap-2 text-sm font-medium text-red-800 dark:text-red-200">
                <ShieldAlert className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                {identifiedClient ? 'Producto de control especial' : 'Producto de control especial: elige al cliente que lo recibe'}
            </p>
            <div className="grid grid-cols-2 gap-2">
                <div className="space-y-1">
                    <label htmlFor={PRESCRIPTION_FIELD_ID} className="text-xs font-medium">
                        N.º de fórmula
                    </label>
                    <input
                        id={PRESCRIPTION_FIELD_ID}
                        value={dispensing.prescription_number}
                        onChange={(event) => dispensing.set('prescription_number', event.target.value)}
                        maxLength={50}
                        autoComplete="off"
                        required
                        className={INPUT_CLASS}
                    />
                </div>
                <div className="space-y-1">
                    <label htmlFor="dispensing-prescriber" className="text-xs font-medium">
                        Formulado por (opcional)
                    </label>
                    <input
                        id="dispensing-prescriber"
                        value={dispensing.prescriber_name}
                        onChange={(event) => dispensing.set('prescriber_name', event.target.value)}
                        maxLength={120}
                        autoComplete="off"
                        className={INPUT_CLASS}
                    />
                </div>
            </div>
        </section>
    );
}
