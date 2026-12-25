import { FormPanel, INPUT_CLASS, LabeledField } from '@/components/sales/form-fields';
import { cn } from '@/lib/utils';
import axios from 'axios';
import { ChevronRight } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';

/**
 * DIAN codes of the kinds of identification document (same list as ClientController::IDENTIFICATION_TYPES), the usual
 * ones first. A list and not an object: numeric keys would come out sorted by code.
 */
export const IDENTIFICATION_TYPES: [code: string, name: string][] = [
    ['13', 'Cédula de ciudadanía'],
    ['31', 'NIT'],
    ['22', 'Cédula de extranjería'],
    ['12', 'Tarjeta de identidad'],
    ['41', 'Pasaporte'],
    ['11', 'Registro civil'],
    ['21', 'Tarjeta de extranjería'],
    ['42', 'Documento de identificación extranjero'],
    ['47', 'PEP (Permiso especial de permanencia)'],
    ['50', 'NIT de otro país'],
    ['91', 'NUIP'],
];

/** A number written as a NIT with its check digit ("900.123.456-8"): a cédula never carries one. */
export const looksLikeNit = (document: string): boolean => /^\s*[\d.]{6,14}\s*-\s*\d\s*$/.test(document);

export interface FiscalData {
    identification_type: string;
    legal_organization: string;
    tribute_code: string;
    municipality_code: string;
}

export const FISCAL_KEYS: (keyof FiscalData)[] = ['identification_type', 'legal_organization', 'tribute_code', 'municipality_code'];

interface Municipality {
    code: string;
    name: string;
    department: string;
}

const SELECT_CLASS = cn(INPUT_CLASS, 'appearance-auto');
const label = (municipality: Municipality) => (municipality.department ? `${municipality.name} · ${municipality.department}` : municipality.name);

/** Picks a municipality by typing part of its name; the form keeps its DANE code. */
export function MunicipalityField({
    value,
    onChange,
    error,
    label: fieldLabel = 'Municipio',
    routeName = 'einvoicing.municipalities',
}: {
    value: string;
    onChange: (code: string) => void;
    error?: string;
    label?: string;
    /** The route that searches: the business one, or the super admin one that needs no business. */
    routeName?: string;
}) {
    const [selected, setSelected] = useState<Municipality | null>(null);
    const [term, setTerm] = useState('');
    const [results, setResults] = useState<Municipality[]>([]);
    const [searching, setSearching] = useState(false);
    const latest = useRef(0);
    const fieldId = useId();
    const resultsId = `${fieldId}-results`;

    // Shows the name of a municipality that was already saved.
    useEffect(() => {
        if (!value) {
            setSelected(null);
            return;
        }
        if (selected?.code === value) return;
        const controller = new AbortController();
        axios
            .get<{ data: Municipality[] }>(route(routeName, { code: value }), { signal: controller.signal })
            .then((response) => setSelected(response.data.data[0] ?? { code: value, name: value, department: '' }))
            .catch(() => {
                // Keep the saved code visible, with its way to change it, instead of an empty box hiding a value that would be sent.
                if (!controller.signal.aborted) setSelected({ code: value, name: `Municipio con código ${value}`, department: '' });
            });

        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [value]);

    useEffect(() => {
        if (term.trim().length < 2) {
            setResults([]);
            return;
        }
        const request = ++latest.current;
        const timer = setTimeout(() => {
            setSearching(true);
            axios
                .get<{ data: Municipality[] }>(route(routeName, { q: term }))
                .then((response) => {
                    // A slower answer to an earlier search must not replace the one the person is looking at.
                    if (request === latest.current) setResults(response.data.data);
                })
                .catch(() => request === latest.current && setResults([]))
                .finally(() => request === latest.current && setSearching(false));
        }, 250);

        return () => clearTimeout(timer);
    }, [term, routeName]);

    const pick = (municipality: Municipality) => {
        setSelected(municipality);
        setTerm('');
        setResults([]);
        onChange(municipality.code);
    };

    return (
        <LabeledField id={fieldId} label={fieldLabel} error={error}>
            {selected ? (
                <div className="flex items-center justify-between gap-2 rounded-lg border border-border/60 bg-background px-3 py-2 text-sm">
                    <span className="min-w-0 truncate">{label(selected)}</span>
                    <button
                        type="button"
                        className="shrink-0 text-xs font-medium text-[var(--brand-primary)] underline underline-offset-2"
                        onClick={() => {
                            setSelected(null);
                            onChange('');
                        }}
                    >
                        Cambiar
                    </button>
                </div>
            ) : (
                <div className="relative">
                    <input
                        id={fieldId}
                        type="text"
                        autoComplete="off"
                        className={INPUT_CLASS}
                        placeholder="Escribe el nombre del municipio"
                        value={term}
                        onChange={(e) => setTerm(e.target.value)}
                        role="combobox"
                        aria-expanded={results.length > 0}
                        aria-controls={resultsId}
                        aria-invalid={error ? true : undefined}
                    />
                    {(results.length > 0 || (searching && term.trim().length >= 2)) && (
                        <ul
                            id={resultsId}
                            role="listbox"
                            className="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-lg border border-border/60 bg-card shadow-md"
                        >
                            {searching && results.length === 0 && <li className="px-3 py-2 text-sm text-muted-foreground">Buscando…</li>}
                            {results.map((municipality) => (
                                <li key={municipality.code} role="option" aria-selected={false}>
                                    <button
                                        type="button"
                                        className="w-full px-3 py-2 text-left text-sm hover:bg-muted"
                                        onClick={() => pick(municipality)}
                                    >
                                        {label(municipality)}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </LabeledField>
    );
}

/**
 * What the DIAN asks of a customer on an electronic invoice (optional "einvoicing" module). Collapsed until
 * needed, so the counter does not have to read it for every client.
 */
export function FiscalDataFields({
    data,
    errors,
    setData,
}: {
    data: FiscalData;
    errors: Partial<Record<keyof FiscalData, string>>;
    setData: <K extends keyof FiscalData>(key: K, value: FiscalData[K]) => void;
}) {
    const filled = FISCAL_KEYS.some((key) => data[key] !== '' && data[key] != null);
    const failed = FISCAL_KEYS.some((key) => errors[key]);

    return (
        <details open={filled || failed} className="group flex flex-col gap-3">
            <summary className="flex cursor-pointer list-none items-center gap-2 rounded-xl border border-border/60 bg-card px-5 py-4 text-sm font-medium group-open:border-transparent group-open:bg-transparent group-open:px-1 group-open:pb-0">
                <ChevronRight className="size-4 shrink-0 transition-transform group-open:rotate-90" aria-hidden="true" />
                <span>
                    Datos para la factura electrónica <span className="font-normal text-muted-foreground">(solo si el cliente la pide)</span>
                </span>
            </summary>
            <FormPanel title="" description="Sin estos datos se factura como persona natural con cédula. Para una empresa elige NIT.">
                <LabeledField id="identification_type" label="Tipo de documento" error={errors.identification_type}>
                    <select
                        id="identification_type"
                        className={SELECT_CLASS}
                        value={data.identification_type}
                        onChange={(e) => setData('identification_type', e.target.value)}
                    >
                        <option value="">Cédula de ciudadanía (por defecto)</option>
                        {IDENTIFICATION_TYPES.map(([code, name]) => (
                            <option key={code} value={code}>
                                {name}
                            </option>
                        ))}
                    </select>
                </LabeledField>
                <LabeledField id="legal_organization" label="Tipo de persona" error={errors.legal_organization}>
                    <select
                        id="legal_organization"
                        className={SELECT_CLASS}
                        value={data.legal_organization}
                        onChange={(e) => setData('legal_organization', e.target.value)}
                    >
                        <option value="">Según el documento</option>
                        <option value="2">Persona natural</option>
                        <option value="1">Persona jurídica (empresa)</option>
                    </select>
                </LabeledField>
                <LabeledField id="tribute_code" label="Responsabilidad de IVA" error={errors.tribute_code}>
                    <select
                        id="tribute_code"
                        className={SELECT_CLASS}
                        value={data.tribute_code}
                        onChange={(e) => setData('tribute_code', e.target.value)}
                    >
                        <option value="">No responsable (por defecto)</option>
                        <option value="ZZ">No responsable de IVA</option>
                        <option value="01">Responsable de IVA</option>
                    </select>
                </LabeledField>
                <MunicipalityField
                    value={data.municipality_code}
                    onChange={(code) => setData('municipality_code', code)}
                    error={errors.municipality_code}
                />
            </FormPanel>
        </details>
    );
}
