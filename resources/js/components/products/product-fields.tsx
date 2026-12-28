import { INPUT_CLASS, LabeledField } from '@/components/sales/form-fields';
import { CurrencyInput } from '@/components/ui/currency-input';
import { Switch } from '@/components/ui/switch';
import { formatCurrency } from '@/lib/format';
import { vatSplit } from '@/lib/sale-totals';
import { cn } from '@/lib/utils';
import { Package, Wrench } from 'lucide-react';
import { type ReactNode } from 'react';

type ProductKind = 'producto' | 'servicio';

/** Choose between a stocked product and a service (no stock, optional variable price). */
export function TypeSwitch({ value, onChange }: { value: ProductKind; onChange: (type: ProductKind) => void }) {
    const options = [
        { type: 'producto' as const, label: 'Producto', hint: 'Con stock', icon: Package },
        { type: 'servicio' as const, label: 'Servicio', hint: 'Sin stock', icon: Wrench },
    ];

    return (
        <div className="grid grid-cols-2 gap-2 sm:col-span-2">
            {options.map(({ type, label, hint, icon: Icon }) => (
                <button
                    key={type}
                    type="button"
                    aria-pressed={value === type}
                    onClick={() => onChange(type)}
                    className={cn(
                        'flex min-h-14 items-center gap-3 rounded-xl border px-4 text-left transition-colors',
                        value === type
                            ? 'border-[var(--brand-primary)]/50 bg-[var(--brand-primary-soft)] text-[var(--brand-primary)]'
                            : 'border-border/60 bg-card text-muted-foreground hover:bg-muted',
                    )}
                >
                    <Icon className="size-5 shrink-0" aria-hidden="true" />
                    <span className="flex flex-col">
                        <span className="text-sm font-semibold">{label}</span>
                        <span className="text-xs opacity-80">{hint}</span>
                    </span>
                </button>
            ))}
        </div>
    );
}

interface MoneyFieldProps {
    id: string;
    label: string;
    value: number;
    onChange: (value: number) => void;
    hint?: string;
    error?: string;
    required?: boolean;
}

/** Pesos amount with the `$` sign inside the box; typed digits are grouped as they go. */
export function MoneyField({ id, label, value, onChange, hint, error, required }: MoneyFieldProps) {
    return (
        <LabeledField id={id} label={label} required={required} error={error}>
            <div className="relative">
                <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground">$</span>
                <CurrencyInput id={id} className={cn(INPUT_CLASS, 'pl-7')} value={value} onChange={onChange} />
            </div>
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </LabeledField>
    );
}

interface SalePriceCopyInput {
    /** The prices of the business carry their IVA (business_settings.prices_include_vat). */
    includesVat: boolean;
    isService: boolean;
    variablePrice: boolean;
    price: number;
    tax: number | '';
}

/**
 * What the price box says, by how the business prices its catalog: the label names whether the IVA is in the price, and
 * the hint shows what that means for the figure typed (the base and the IVA, or what the customer will pay).
 */
export function salePriceCopy({ includesVat, isService, variablePrice, price, tax }: SalePriceCopyInput): { label: string; hint: string } {
    const head = isService
        ? variablePrice
            ? 'Referencia: el vendedor puede modificarlo en cada venta.'
            : 'Precio fijo aplicado en el POS.'
        : includesVat
          ? 'Lo que paga el cliente: ya incluye el IVA y el POS lo cobra tal cual.'
          : 'No incluye el IVA: el del producto se suma a este precio al cobrar.';
    const rate = tax === '' ? 0 : Number(tax);
    const preview =
        rate > 0 && price > 0
            ? includesVat
                ? ` Base sin IVA ${formatCurrency(vatSplit(price, rate).base)} + IVA ${rate} % ${formatCurrency(vatSplit(price, rate).tax)}.`
                : ` Con IVA ${rate} %, el cliente paga ${formatCurrency(Math.round(price * (1 + rate / 100) * 100) / 100)}.`
            : '';

    return {
        label: `${isService ? 'Precio base' : 'Precio de venta'} (${includesVat ? 'IVA incluido' : 'sin IVA'})`,
        hint: head + preview,
    };
}

interface TaxFieldProps {
    /** Empty until someone chooses it: a new product has no tax by default. */
    value: number | '';
    error?: string;
    onInput: (value: number | '') => void;
    hint: string;
}

/** Tax percentage, typed or chosen with one tap between 19% and 0%. */
export function TaxField({ value, error, onInput, hint }: TaxFieldProps) {
    return (
        <LabeledField id="tax" label="Impuesto (%)" required error={error}>
            <div className="flex flex-wrap items-center gap-2">
                <div className="relative min-w-24 flex-1">
                    <input
                        id="tax"
                        type="number"
                        inputMode="decimal"
                        step="0.01"
                        min="0"
                        max="100"
                        placeholder="Elige"
                        className={cn(INPUT_CLASS, 'pr-8')}
                        value={value}
                        onChange={(event) => onInput(event.target.value === '' ? '' : Number(event.target.value))}
                        onFocus={(event) => event.target.select()}
                    />
                    <span className="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-muted-foreground">%</span>
                </div>
                {[
                    { rate: 19, label: 'IVA 19%' },
                    { rate: 0, label: 'Sin IVA (0%)' },
                ].map(({ rate, label }) => (
                    <button
                        key={rate}
                        type="button"
                        aria-pressed={value === rate}
                        onClick={() => onInput(rate)}
                        className={cn(
                            'h-11 shrink-0 rounded-lg border px-3 text-xs font-medium whitespace-nowrap transition-colors sm:h-9',
                            value === rate
                                ? 'border-amber-300 bg-amber-100 text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200'
                                : 'border-border/60 bg-muted text-muted-foreground hover:bg-muted/70',
                        )}
                    >
                        {label}
                    </button>
                ))}
            </div>
            <p className="text-xs text-muted-foreground">{hint}</p>
        </LabeledField>
    );
}

interface SwitchRowProps {
    id: string;
    title: string;
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    /** What the switch says in each position. */
    label: string;
    hint?: string;
    disabled?: boolean;
    error?: string;
    children?: ReactNode;
}

/** A labeled on/off row with a 44 px touch target; the label states the current meaning. */
export function SwitchRow({ id, title, checked, onCheckedChange, label, hint, disabled, error }: SwitchRowProps) {
    return (
        <div className="space-y-2 sm:col-span-2">
            <p className="text-xs font-medium">{title}</p>
            <div className="flex min-h-11 items-center gap-3 rounded-xl border border-border/60 px-4 py-2">
                <Switch id={id} checked={checked} onCheckedChange={onCheckedChange} disabled={disabled} />
                <label htmlFor={id} className="flex-1 text-sm">
                    {label}
                </label>
            </div>
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
            {error && (
                <p role="alert" className="text-xs text-red-500">
                    {error}
                </p>
            )}
        </div>
    );
}

export function NumberField({
    id,
    label,
    value,
    onChange,
    placeholder,
    hint,
    error,
    required,
}: {
    id: string;
    label: string;
    value: number | '';
    onChange: (value: number | '') => void;
    placeholder?: string;
    hint?: string;
    error?: string;
    required?: boolean;
}) {
    return (
        <LabeledField id={id} label={label} required={required} error={error}>
            <input
                id={id}
                type="number"
                inputMode="numeric"
                step="1"
                min="0"
                placeholder={placeholder}
                value={value}
                onChange={(event) => onChange(event.target.value === '' ? '' : Number(event.target.value))}
                onFocus={(event) => event.target.select()}
                className={INPUT_CLASS}
            />
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
        </LabeledField>
    );
}

interface VatTreatmentFieldProps {
    value: '' | 'exempt' | 'excluded';
    tax: number | '';
    onChange: (value: '' | 'exempt' | 'excluded') => void;
    error?: string;
}

/**
 * How a product at 0 % of IVA goes on an electronic invoice: excluded (outside the tax) or exempt (taxed at 0 %).
 * Empty means what the business decided once for all its products at 0 %. A product that pays IVA has nothing to choose.
 */
export function VatTreatmentField({ value, tax, onChange, error }: VatTreatmentFieldProps) {
    if (tax === '' || tax > 0) return null;

    return (
        <LabeledField id="vat_treatment" label="IVA 0: cómo se factura" error={error}>
            <select
                id="vat_treatment"
                className={INPUT_CLASS}
                value={value}
                onChange={(event) => onChange(event.target.value as VatTreatmentFieldProps['value'])}
            >
                <option value="">Como lo decidió el negocio</option>
                <option value="excluded">Excluido de IVA</option>
                <option value="exempt">Exento de IVA (tarifa 0 %)</option>
            </select>
            <p className="text-xs text-muted-foreground">
                Solo cambia la factura electrónica. Déjalo así si no sabes: el negocio ya tiene un valor para todos.
            </p>
        </LabeledField>
    );
}

interface CommissionFieldProps {
    value: number | '';
    tax: number;
    onChange: (value: number | '') => void;
    error?: string;
}

/** What the seller earns for selling the product, as a percentage of the list price. Only products without tax earn it. */
export function CommissionField({ value, tax, onChange, error }: CommissionFieldProps) {
    const carriesTax = tax > 0;

    return (
        <LabeledField id="commission_percent" label="Comisión del vendedor (%)" error={error}>
            <div className="relative">
                <input
                    id="commission_percent"
                    type="number"
                    inputMode="decimal"
                    step="0.01"
                    min="0"
                    max="100"
                    placeholder="Sin comisión"
                    className={cn(INPUT_CLASS, 'pr-8')}
                    value={value}
                    onChange={(event) => onChange(event.target.value === '' ? '' : Number(event.target.value))}
                    onFocus={(event) => event.target.select()}
                />
                <span className="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-muted-foreground">%</span>
            </div>
            <p className={cn('text-xs', carriesTax && value !== '' && value > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-muted-foreground')}>
                {carriesTax
                    ? 'Este producto lleva IVA, así que no genera comisión aunque tenga porcentaje. Ponle «Sin IVA» para que la genere.'
                    : 'Se calcula sobre el precio de lista de cada venta. Déjalo vacío si el producto no paga comisión.'}
            </p>
        </LabeledField>
    );
}

/** Today as `YYYY-MM-DD` in Bogotá, the day the server counts a promotion's last day against. */
export function todayInBogota(): string {
    return new Date().toLocaleDateString('en-CA', { timeZone: 'America/Bogota' });
}

/** What a list price costs with the promotion's percentage off, to the cent, as the server computes it. */
export function priceWithDiscount(listPrice: number, percent: number): number {
    return Math.round(listPrice * (1 - percent / 100) * 100) / 100;
}

interface PromotionFieldsProps {
    listPrice: number;
    percent: number | '';
    endsOn: string;
    onPercent: (value: number | '') => void;
    onEndsOn: (value: string) => void;
    percentError?: string;
    endsOnError?: string;
}

/** A promotion of the product: a percentage off the list price, optionally until a last day. The POS applies it on its own. */
export function PromotionFields({ listPrice, percent, endsOn, onPercent, onEndsOn, percentError, endsOnError }: PromotionFieldsProps) {
    const active = percent !== '' && percent > 0;
    const over = active && endsOn !== '' && endsOn < todayInBogota();
    const final = active ? priceWithDiscount(listPrice, percent) : listPrice;

    return (
        <>
            <LabeledField id="discount_percent" label="Descuento (%)" error={percentError}>
                <div className="relative">
                    <input
                        id="discount_percent"
                        type="number"
                        inputMode="decimal"
                        step="0.01"
                        min="0"
                        max="99.99"
                        placeholder="Sin descuento"
                        className={cn(INPUT_CLASS, 'pr-8')}
                        value={percent}
                        onChange={(event) => onPercent(event.target.value === '' ? '' : Number(event.target.value))}
                        onFocus={(event) => event.target.select()}
                    />
                    <span className="pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-muted-foreground">%</span>
                </div>
                <p className="text-xs text-muted-foreground">El punto de venta lo aplica solo al vender. Déjalo vacío si no hay promoción.</p>
            </LabeledField>
            <LabeledField id="discount_ends_on" label="Descuento hasta (opcional)" error={endsOnError}>
                <input
                    id="discount_ends_on"
                    type="date"
                    className={INPUT_CLASS}
                    value={endsOn}
                    disabled={!active}
                    onChange={(event) => onEndsOn(event.target.value)}
                />
                <p className="text-xs text-muted-foreground">Último día con descuento. Vacío: sin fecha de fin.</p>
            </LabeledField>
            {active && (
                <p
                    role="status"
                    className={cn(
                        'rounded-lg px-3 py-2 text-sm sm:col-span-2',
                        over
                            ? 'bg-amber-100 text-amber-900 dark:bg-amber-950/40 dark:text-amber-200'
                            : 'bg-green-100 text-green-800 dark:bg-green-950/40 dark:text-green-300',
                    )}
                >
                    {over
                        ? 'Esta promoción ya terminó: se vende al precio de lista.'
                        : `Precio con descuento: ${formatCurrency(final)} (ahorra ${formatCurrency(listPrice - final)}).`}
                </p>
            )}
        </>
    );
}
