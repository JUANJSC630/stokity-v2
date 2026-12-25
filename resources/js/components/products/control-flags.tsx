import { SwitchRow } from '@/components/products/product-fields';
import { FormPanel } from '@/components/sales/form-fields';
import { cn } from '@/lib/utils';
import { type ProductControlFlags } from '@/types';

export type ControlFlagsData = ProductControlFlags;

export const emptyControlFlags = (source?: Partial<ProductControlFlags> | null): ControlFlagsData => ({
    requires_prescription: source?.requires_prescription ?? false,
    is_controlled: source?.is_controlled ?? false,
});

const PILL = 'inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-[11px] font-semibold';

/**
 * "Fórmula médica" / "Control especial" tags (optional "controlled_drugs"
 * module). Renders nothing for a product without flags.
 */
export function ControlPills({ control, className }: { control?: ProductControlFlags | null; className?: string }) {
    if (!control?.requires_prescription && !control?.is_controlled) return null;

    return (
        <span className={cn('inline-flex flex-wrap gap-1', className)}>
            {control.requires_prescription && (
                <span className={cn(PILL, 'bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300')}>Fórmula médica</span>
            )}
            {control.is_controlled && (
                <span className={cn(PILL, 'bg-red-100 text-red-700 dark:bg-red-950/50 dark:text-red-300')}>Control especial</span>
            )}
        </span>
    );
}

interface ControlFlagsFieldsProps {
    data: ControlFlagsData;
    errors: Partial<Record<keyof ControlFlagsData, string>>;
    onChange: (key: keyof ControlFlagsData, value: boolean) => void;
}

/** Form panel with the two flags. A prescription only warns in the POS; a controlled product also asks for the client and the prescription. */
export function ControlFlagsFields({ data, errors, onChange }: ControlFlagsFieldsProps) {
    return (
        <FormPanel
            title="Control especial y fórmula médica"
            description="Fórmula médica solo muestra un aviso al vender. Control especial exige un cliente identificado y el número de la fórmula, y deja la entrega en un registro."
        >
            <SwitchRow
                id="requires_prescription"
                title="Fórmula médica"
                label="Este producto requiere fórmula médica"
                checked={data.requires_prescription}
                onCheckedChange={(value) => onChange('requires_prescription', value)}
                error={errors.requires_prescription}
            />
            <SwitchRow
                id="is_controlled"
                title="Control especial"
                label="Este producto es de control especial"
                checked={data.is_controlled}
                onCheckedChange={(value) => onChange('is_controlled', value)}
                error={errors.is_controlled}
            />
        </FormPanel>
    );
}
