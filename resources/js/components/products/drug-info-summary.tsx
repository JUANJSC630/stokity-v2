import { Section } from '@/components/sales/form-fields';
import { formatCurrency } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type Product, type ProductDrugInfo } from '@/types';
import { Link } from '@inertiajs/react';

export type SameIngredientProduct = Pick<Product, 'id' | 'name' | 'code' | 'sale_price' | 'stock'> & {
    drug_info?: Pick<ProductDrugInfo, 'active_ingredients' | 'concentration'> | null;
};

const FIELDS: { key: keyof ProductDrugInfo; label: string }[] = [
    { key: 'active_ingredients', label: 'Principio activo' },
    { key: 'concentration', label: 'Concentración' },
    { key: 'dosage_form', label: 'Forma farmacéutica' },
    { key: 'laboratory', label: 'Laboratorio' },
    { key: 'sanitary_registration', label: 'Registro sanitario' },
];

/** The filled fields of a medicine, one per row. Shared by the product page and the sheet the POS opens. */
export function DrugInfoList({ drugInfo, className = 'px-5 pb-2' }: { drugInfo?: ProductDrugInfo | null; className?: string }) {
    const filled = FIELDS.filter(({ key }) => drugInfo?.[key]);

    if (filled.length === 0) {
        return null;
    }

    return (
        <dl className={cn('divide-y divide-border/50', className)}>
            {filled.map(({ key, label }) => (
                <div key={key} className="flex items-center justify-between gap-4 py-3">
                    <dt className="text-sm text-muted-foreground">{label}</dt>
                    <dd className="text-right text-sm font-medium break-words">{drugInfo?.[key]}</dd>
                </div>
            ))}
        </dl>
    );
}

/** Medicine data and same-ingredient alternatives (optional "drug_info" module). */
export function DrugInfoSummary({ drugInfo, sameIngredient }: { drugInfo?: ProductDrugInfo | null; sameIngredient: SameIngredientProduct[] }) {
    const hasData = FIELDS.some(({ key }) => drugInfo?.[key]);

    return (
        <Section title="Ficha del medicamento">
            {hasData ? (
                <DrugInfoList drugInfo={drugInfo} />
            ) : (
                <p className="px-5 pb-5 text-sm text-muted-foreground">Sin datos del medicamento. Puedes agregarlos al editar el producto.</p>
            )}
            {sameIngredient.length > 0 && (
                <div className="border-t border-border/50 px-5 py-4">
                    <p className="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase">Con el mismo principio activo</p>
                    <ul className="flex flex-col gap-1">
                        {sameIngredient.map((other) => (
                            <li key={other.id}>
                                <Link
                                    href={`/products/${other.id}`}
                                    className="flex min-h-11 items-center justify-between gap-3 rounded-lg px-2 py-1.5 text-sm hover:bg-muted"
                                >
                                    <span className="min-w-0">
                                        <span className="block truncate font-medium">{other.name}</span>
                                        <span className="block truncate text-xs text-muted-foreground">
                                            {[other.drug_info?.active_ingredients, other.drug_info?.concentration].filter(Boolean).join(' · ')}
                                        </span>
                                    </span>
                                    <span className="shrink-0 text-right text-xs text-muted-foreground tabular-nums">
                                        {formatCurrency(Number(other.sale_price))}
                                        <span className="block">Stock {other.stock}</span>
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </Section>
    );
}
