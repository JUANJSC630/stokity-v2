import { FormPanel, INPUT_CLASS, LabeledField } from '@/components/sales/form-fields';
import { type ProductDrugInfo } from '@/types';

export type DrugInfoData = {
    active_ingredients: string;
    concentration: string;
    dosage_form: string;
    laboratory: string;
    sanitary_registration: string;
};

interface DrugInfoFieldsProps {
    data: DrugInfoData;
    errors: Partial<Record<keyof DrugInfoData, string>>;
    onChange: (key: keyof DrugInfoData, value: string) => void;
}

export const emptyDrugInfo = (source?: Partial<ProductDrugInfo> | null): DrugInfoData => ({
    active_ingredients: source?.active_ingredients ?? '',
    concentration: source?.concentration ?? '',
    dosage_form: source?.dosage_form ?? '',
    laboratory: source?.laboratory ?? '',
    sanitary_registration: source?.sanitary_registration ?? '',
});

/**
 * Optional "drug_info" module (switched on per business by the platform
 * owner). Everything is optional; the sanitary registration is stored as
 * typed and is not checked against INVIMA.
 */
export function DrugInfoFields({ data, errors, onChange }: DrugInfoFieldsProps) {
    const text = (key: keyof DrugInfoData, label: string, placeholder: string, maxLength: number, hint?: string, wide = false) => (
        <LabeledField id={key} label={label} error={errors[key]} className={wide ? 'sm:col-span-2' : undefined}>
            <input
                id={key}
                placeholder={placeholder}
                maxLength={maxLength}
                value={data[key]}
                onChange={(event) => onChange(key, event.target.value)}
                className={INPUT_CLASS}
            />
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </LabeledField>
    );

    return (
        <FormPanel title="Ficha del medicamento" description="Datos para identificar el medicamento y encontrar genéricos. Todo es opcional.">
            {text(
                'active_ingredients',
                'Principio activo',
                'Ej: Ibuprofeno, Cafeína',
                500,
                'Si tiene varios, sepáralos con comas. Sirve para buscar y sugerir genéricos.',
                true,
            )}
            {text('concentration', 'Concentración', 'Ej: 400 mg', 100)}
            {text('dosage_form', 'Forma farmacéutica', 'Ej: Tableta', 100)}
            {text('laboratory', 'Laboratorio', 'Ej: Genfar', 150)}
            {text('sanitary_registration', 'Registro sanitario', 'Ej: 2020M-0014586-R1', 50)}
        </FormPanel>
    );
}
