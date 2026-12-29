import { INPUT_CLASS, SELECT_TRIGGER } from '@/components/sales/form-fields';
import { Button } from '@/components/ui/button';
import { CurrencyInput } from '@/components/ui/currency-input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { cn } from '@/lib/utils';
import { type Supplier } from '@/types';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

/** One supplier of a product, as the server expects it. */
export type SupplierLink = {
    supplier_id: number;
    purchase_price: string;
    supplier_code: string;
    is_default: boolean;
};

/** The first error of any supplier row: the server names them "suppliers.0.supplier_id" and so on. */
export const supplierError = (errors: object): string | undefined =>
    Object.entries(errors as Record<string, string>).find(([key]) => key.startsWith('suppliers'))?.[1];

interface SupplierLinksProps {
    suppliers: Pick<Supplier, 'id' | 'name' | 'nit'>[];
    links: SupplierLink[];
    onChange: (links: SupplierLink[]) => void;
    /** Names of linked suppliers that are no longer offered (inactive). */
    names?: Record<number, string>;
    error?: string;
}

/** The suppliers of a product, with the agreed price, their catalog code and which one is the default. Saved with the product. */
export function SupplierLinks({ suppliers, links, onChange, names = {}, error }: SupplierLinksProps) {
    const [toAdd, setToAdd] = useState('');
    const nameOf = (id: number) => suppliers.find((supplier) => supplier.id === id)?.name ?? names[id] ?? `#${id}`;

    const update = (id: number, changes: Partial<SupplierLink>) =>
        onChange(links.map((link) => (link.supplier_id === id ? { ...link, ...changes } : link)));

    const add = () => {
        const id = Number(toAdd);
        if (!id || links.some((link) => link.supplier_id === id)) return;
        onChange([...links, { supplier_id: id, purchase_price: '', supplier_code: '', is_default: false }]);
        setToAdd('');
    };

    return (
        <div className="flex flex-col gap-4 sm:col-span-2">
            {links.length > 0 && (
                <ul className="flex flex-col gap-3">
                    {links.map((link) => (
                        <li key={link.supplier_id} className="flex flex-col gap-3 rounded-xl border border-border/60 p-3">
                            <div className="flex items-center justify-between gap-2">
                                <span className="min-w-0 truncate text-sm font-semibold">{nameOf(link.supplier_id)}</span>
                                <Button
                                    aria-label={`Quitar proveedor ${nameOf(link.supplier_id)}`}
                                    type="button"
                                    variant="ghost"
                                    className="size-11 touch-target shrink-0 text-destructive hover:text-destructive sm:size-9"
                                    onClick={() => onChange(links.filter((other) => other.supplier_id !== link.supplier_id))}
                                >
                                    <Trash2 className="size-4" aria-hidden="true" />
                                </Button>
                            </div>
                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="relative">
                                    <span className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground">$</span>
                                    <CurrencyInput
                                        placeholder="Precio"
                                        aria-label={`Precio de ${nameOf(link.supplier_id)}`}
                                        className={cn(INPUT_CLASS, 'pl-7')}
                                        value={link.purchase_price ? Number(link.purchase_price) : 0}
                                        onChange={(value) => update(link.supplier_id, { purchase_price: value > 0 ? String(value) : '' })}
                                    />
                                </div>
                                <input
                                    placeholder="Cód. proveedor"
                                    aria-label={`Código de ${nameOf(link.supplier_id)}`}
                                    maxLength={100}
                                    className={INPUT_CLASS}
                                    value={link.supplier_code}
                                    onChange={(event) => update(link.supplier_id, { supplier_code: event.target.value })}
                                />
                                <div className="flex min-h-11 items-center gap-2.5 rounded-lg border border-border/60 px-3 sm:min-h-9">
                                    <Switch
                                        checked={link.is_default}
                                        onCheckedChange={() =>
                                            onChange(links.map((other) => ({ ...other, is_default: other.supplier_id === link.supplier_id })))
                                        }
                                        id={`default-${link.supplier_id}`}
                                    />
                                    <label htmlFor={`default-${link.supplier_id}`} className="text-sm whitespace-nowrap">
                                        Predeterminado
                                    </label>
                                </div>
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            <div className="flex items-center gap-2">
                <div className="min-w-0 flex-1">
                    <Select value={toAdd} onValueChange={setToAdd}>
                        <SelectTrigger aria-label="Proveedor" className={SELECT_TRIGGER}>
                            <SelectValue placeholder="Agregar proveedor..." />
                        </SelectTrigger>
                        <SelectContent>
                            {suppliers
                                .filter((supplier) => !links.some((link) => link.supplier_id === supplier.id))
                                .map((supplier) => (
                                    <SelectItem key={supplier.id} value={String(supplier.id)}>
                                        {supplier.name}
                                        {supplier.nit ? ` — ${supplier.nit}` : ''}
                                    </SelectItem>
                                ))}
                        </SelectContent>
                    </Select>
                </div>
                <Button type="button" variant="outline" className="h-11 touch-target shrink-0 gap-1.5 sm:h-9" onClick={add} disabled={!toAdd}>
                    <Plus className="size-4" aria-hidden="true" />
                    Agregar
                </Button>
            </div>

            {error && (
                <p role="alert" className="text-xs text-destructive-foreground">
                    {error}
                </p>
            )}
        </div>
    );
}
