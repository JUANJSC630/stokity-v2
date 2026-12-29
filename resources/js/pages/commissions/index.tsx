import { usePermissions } from '@/hooks/use-permissions';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDateOnly } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { ChevronDown, Printer } from 'lucide-react';
import { Fragment, useState } from 'react';

interface ProductRow {
    product_id: number;
    product: string;
    units: number;
    /** null when the lines of the product were sold with different percentages. */
    percent: number | null;
    base: number;
    gross: number;
    returned: number;
    net: number;
}

interface SellerRow {
    seller_id: number;
    seller: string;
    sales: number;
    base: number;
    gross: number;
    returned: number;
    net: number;
    products: ProductRow[];
}

interface Preset {
    key: string;
    label: string;
    from: string;
    to: string;
}

interface CommissionsProps {
    period: { from: string; to: string };
    presets: Preset[];
    report: {
        sellers: SellerRow[];
        totals: { sales: number; base: number; gross: number; returned: number; net: number };
    };
    canViewAll: boolean;
    earners: { id: number; name: string }[];
    filters: { seller_id: number | null };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inicio', href: '/dashboard' },
    { title: 'Comisiones', href: '/commissions' },
];

const FIELD =
    'h-11 rounded-xl border border-border/60 bg-card px-3 text-base focus:ring-2 focus:ring-[var(--brand-primary)] focus:outline-none sm:h-10 sm:text-sm';

export default function Commissions({ period, presets, report, canViewAll, earners, filters }: CommissionsProps) {
    const { can } = usePermissions();
    const [from, setFrom] = useState(period.from);
    const [to, setTo] = useState(period.to);
    const [open, setOpen] = useState<Set<number>>(new Set());

    const go = (next: { from?: string; to?: string; seller_id?: number | null }) => {
        const query = { from: next.from ?? from, to: next.to ?? to, seller_id: next.seller_id === undefined ? filters.seller_id : next.seller_id };
        router.get('/commissions', Object.fromEntries(Object.entries(query).filter(([, value]) => value !== null && value !== '')), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const toggle = (id: number) =>
        setOpen((current) => {
            const next = new Set(current);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });

    const activePreset = presets.find((preset) => preset.from === period.from && preset.to === period.to)?.key;
    const invalidRange = from === '' || to === '' || to < from;
    const { totals, sellers } = report;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Comisiones" />
            <div className="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 lg:p-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight sm:text-2xl">Comisiones</h1>
                        <p className="text-sm text-muted-foreground">
                            {canViewAll ? 'Lo que ganó cada vendedor en el período.' : 'Lo que has ganado en el período.'} Del{' '}
                            <span className="font-medium text-foreground">{formatDateOnly(period.from)}</span> al{' '}
                            <span className="font-medium text-foreground">{formatDateOnly(period.to)}</span>.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="flex h-11 touch-target items-center gap-2 rounded-xl border border-border/60 bg-card px-4 text-sm font-medium hover:bg-muted sm:h-10 print:hidden"
                    >
                        <Printer className="size-4" aria-hidden="true" />
                        Imprimir
                    </button>
                </div>

                <section aria-label="Período" className="flex flex-col gap-3 rounded-2xl border border-border/60 bg-card p-4 print:hidden">
                    <div role="group" aria-label="Períodos" className="flex flex-wrap gap-2">
                        {presets.map((preset) => (
                            <button
                                key={preset.key}
                                type="button"
                                aria-pressed={activePreset === preset.key}
                                onClick={() => {
                                    setFrom(preset.from);
                                    setTo(preset.to);
                                    go({ from: preset.from, to: preset.to });
                                }}
                                className={cn(
                                    'h-11 touch-target rounded-xl border px-4 text-sm font-medium transition-colors sm:h-9',
                                    activePreset === preset.key
                                        ? 'border-[var(--brand-primary)]/50 bg-[var(--brand-primary-soft)] text-[var(--brand-primary)]'
                                        : 'border-border/60 text-muted-foreground hover:bg-muted',
                                )}
                            >
                                {preset.label}
                            </button>
                        ))}
                    </div>
                    <form
                        className="flex flex-wrap items-end gap-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (!invalidRange) go({ from, to });
                        }}
                    >
                        <label className="flex flex-col gap-1 text-xs font-medium">
                            Desde
                            <input type="date" value={from} onChange={(event) => setFrom(event.target.value)} className={FIELD} />
                        </label>
                        <label className="flex flex-col gap-1 text-xs font-medium">
                            Hasta
                            <input type="date" value={to} min={from} onChange={(event) => setTo(event.target.value)} className={FIELD} />
                        </label>
                        {canViewAll && earners.length > 0 && (
                            <label className="flex flex-col gap-1 text-xs font-medium">
                                Vendedor
                                <select
                                    value={filters.seller_id ?? ''}
                                    onChange={(event) => go({ seller_id: event.target.value === '' ? null : Number(event.target.value) })}
                                    className={FIELD}
                                >
                                    <option value="">Todos</option>
                                    {earners.map((earner) => (
                                        <option key={earner.id} value={earner.id}>
                                            {earner.name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        )}
                        <button
                            type="submit"
                            disabled={invalidRange}
                            className="h-11 touch-target rounded-xl bg-[var(--brand-primary)] px-4 text-sm font-semibold text-white disabled:opacity-50 sm:h-10"
                        >
                            Ver
                        </button>
                        {invalidRange && (
                            <p role="alert" className="text-xs text-red-600">
                                La fecha final no puede ser anterior a la inicial.
                            </p>
                        )}
                    </form>
                </section>

                <section aria-label="Resumen" className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    {[
                        { label: 'Comisión neta', value: formatCurrency(totals.net), strong: true },
                        { label: 'Ventas con comisión', value: String(totals.sales) },
                        { label: 'Base (precio de lista)', value: formatCurrency(totals.base) },
                        { label: 'Descontado por devoluciones', value: formatCurrency(totals.returned) },
                    ].map((card) => (
                        <div key={card.label} className="rounded-2xl border border-border/60 bg-card p-4">
                            <p className="text-xs text-muted-foreground">{card.label}</p>
                            <p className={cn('mt-1 tabular-nums', card.strong ? 'text-2xl font-bold' : 'text-lg font-semibold')}>{card.value}</p>
                        </div>
                    ))}
                </section>

                {sellers.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-border p-8 text-center">
                        <p className="font-semibold">No hay ventas con comisión en este período</p>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {can('products.update') || canViewAll
                                ? 'Una venta genera comisión si el vendedor tiene «Gana comisión» activado y el producto tiene un porcentaje y no lleva IVA.'
                                : 'Cuando vendas productos con comisión, aparecerán aquí.'}
                        </p>
                    </div>
                ) : (
                    <div className="overflow-x-auto rounded-2xl border border-border/60 bg-card">
                        <table className="w-full text-sm">
                            <caption className="sr-only">Comisiones por vendedor</caption>
                            <thead>
                                <tr className="border-b border-border/60 text-left text-xs text-muted-foreground">
                                    <th scope="col" className="px-4 py-3 font-medium">
                                        Vendedor
                                    </th>
                                    <th scope="col" className="px-4 py-3 text-right font-medium">
                                        Ventas
                                    </th>
                                    <th scope="col" className="px-4 py-3 text-right font-medium">
                                        Base
                                    </th>
                                    <th scope="col" className="px-4 py-3 text-right font-medium">
                                        Comisión
                                    </th>
                                    <th scope="col" className="px-4 py-3 text-right font-medium">
                                        Devoluciones
                                    </th>
                                    <th scope="col" className="px-4 py-3 text-right font-medium">
                                        Neta
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {sellers.map((seller) => {
                                    const expanded = open.has(seller.seller_id);
                                    return (
                                        <Fragment key={seller.seller_id}>
                                            <tr className="border-b border-border/40">
                                                <th scope="row" className="px-4 py-3 text-left font-medium">
                                                    <button
                                                        type="button"
                                                        aria-expanded={expanded}
                                                        aria-label={`${expanded ? 'Ocultar' : 'Ver'} el detalle de ${seller.seller}`}
                                                        onClick={() => toggle(seller.seller_id)}
                                                        className="flex items-center gap-2 text-left"
                                                    >
                                                        <ChevronDown
                                                            className={cn('size-4 transition-transform', !expanded && '-rotate-90')}
                                                            aria-hidden="true"
                                                        />
                                                        {seller.seller}
                                                    </button>
                                                </th>
                                                <td className="px-4 py-3 text-right tabular-nums">{seller.sales}</td>
                                                <td className="px-4 py-3 text-right tabular-nums">{formatCurrency(seller.base)}</td>
                                                <td className="px-4 py-3 text-right tabular-nums">{formatCurrency(seller.gross)}</td>
                                                <td className="px-4 py-3 text-right text-muted-foreground tabular-nums">
                                                    {seller.returned > 0 ? `− ${formatCurrency(seller.returned)}` : '—'}
                                                </td>
                                                <td className="px-4 py-3 text-right font-semibold tabular-nums">{formatCurrency(seller.net)}</td>
                                            </tr>
                                            {expanded &&
                                                seller.products.map((product) => (
                                                    <tr
                                                        key={`${seller.seller_id}-${product.product_id}`}
                                                        className="border-b border-border/30 bg-muted/30 text-xs"
                                                    >
                                                        <td className="py-2 pr-4 pl-10">
                                                            {product.product}
                                                            <span className="ml-2 text-muted-foreground">
                                                                {product.units} {product.units === 1 ? 'unidad' : 'unidades'} ·{' '}
                                                                {product.percent === null ? 'varios %' : `${product.percent} %`}
                                                            </span>
                                                        </td>
                                                        <td />
                                                        <td className="px-4 py-2 text-right tabular-nums">{formatCurrency(product.base)}</td>
                                                        <td className="px-4 py-2 text-right tabular-nums">{formatCurrency(product.gross)}</td>
                                                        <td className="px-4 py-2 text-right text-muted-foreground tabular-nums">
                                                            {product.returned > 0 ? `− ${formatCurrency(product.returned)}` : '—'}
                                                        </td>
                                                        <td className="px-4 py-2 text-right tabular-nums">{formatCurrency(product.net)}</td>
                                                    </tr>
                                                ))}
                                        </Fragment>
                                    );
                                })}
                            </tbody>
                            {sellers.length > 1 && (
                                <tfoot>
                                    <tr className="font-semibold">
                                        <th scope="row" className="px-4 py-3 text-left">
                                            Total
                                        </th>
                                        <td className="px-4 py-3 text-right tabular-nums">{totals.sales}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">{formatCurrency(totals.base)}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">{formatCurrency(totals.gross)}</td>
                                        <td className="px-4 py-3 text-right tabular-nums">
                                            {totals.returned > 0 ? `− ${formatCurrency(totals.returned)}` : '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right tabular-nums">{formatCurrency(totals.net)}</td>
                                    </tr>
                                </tfoot>
                            )}
                        </table>
                    </div>
                )}

                <p className="text-xs text-muted-foreground print:hidden">
                    La comisión se calcula sobre el precio de lista y solo para productos sin IVA. Una devolución baja la comisión de la quincena en
                    que se vendió.
                </p>
            </div>
        </AppLayout>
    );
}
