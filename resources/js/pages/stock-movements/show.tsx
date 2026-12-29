import { Section } from '@/components/sales/form-fields';
import { MovementMarker, MovementTypePill, signedMovement, typeStyle } from '@/components/stock/stock-meta';
import { TableScroll } from '@/components/ui/table-scroll';
import { usePermissions } from '@/hooks/use-permissions';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDateOnly, formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, History, MoveRight } from 'lucide-react';
import { type ReactNode } from 'react';

interface Named {
    id: number;
    name: string;
}

interface MovementDetail {
    id: number;
    type: string;
    quantity: number;
    previous_stock: number;
    new_stock: number;
    reference: string | null;
    notes: string | null;
    movement_date: string;
    created_at: string;
    product: (Named & { code: string; deleted_at: string | null }) | null;
    user: Named | null;
    branch: Named | null;
    supplier: Named | null;
    /** Null for a user who may not see purchase prices. */
    cost: { unit_cost: string | null; total: string | null } | null;
    /** Null while the business does not use lots. */
    lots: { id: number; batch_number: string | null; expires_at: string | null; quantity: number }[] | null;
}

interface PageProps {
    movement: MovementDetail;
}

const signedLot = (quantity: number): string => {
    const amount = Math.abs(quantity).toLocaleString('es-CO');
    return quantity > 0 ? `+${amount}` : quantity < 0 ? `−${amount}` : amount;
};

const quantityTone = (movement: MovementDetail): string => {
    const direction = typeStyle(movement.type).sign || Math.sign(movement.new_stock - movement.previous_stock);
    return direction > 0 ? 'text-emerald-600 dark:text-emerald-400' : direction < 0 ? 'text-red-600 dark:text-red-400' : 'text-foreground';
};

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 text-sm font-medium break-words">{children}</dd>
        </div>
    );
}

const EMPTY = <span className="font-normal text-muted-foreground">—</span>;

export default function ShowStockMovement({ movement }: PageProps) {
    const { can } = usePermissions();
    const product = movement.product;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Inicio', href: '/dashboard' },
        { title: 'Movimientos de Stock', href: '/stock-movements' },
        { title: `Movimiento #${movement.id}`, href: `/stock-movements/${movement.id}` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Movimiento de stock #${movement.id}`} />
            <div className="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 lg:p-6">
                <div className="flex items-start gap-3">
                    <Link
                        href="/stock-movements"
                        aria-label="Volver"
                        className="flex size-11 shrink-0 items-center justify-center rounded-xl border border-border/60 bg-card text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-4" aria-hidden="true" />
                    </Link>
                    <MovementMarker type={movement.type} />
                    <div className="min-w-0 flex-1">
                        <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">Detalle del Movimiento</p>
                        <h1 className="text-xl leading-tight font-bold break-words sm:text-2xl">Movimiento de stock #{movement.id}</h1>
                        <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
                            <MovementTypePill type={movement.type} className="px-2 py-0.5" />
                            <span>{formatDateTime(movement.movement_date)}</span>
                        </p>
                    </div>
                </div>

                <section aria-label="Resumen" className="grid grid-cols-2 gap-3">
                    <div className="rounded-2xl border border-border/60 bg-card p-4">
                        <p className="text-xs text-muted-foreground">Cantidad</p>
                        <p className={cn('mt-1 text-2xl font-bold tabular-nums sm:text-3xl', quantityTone(movement))}>{signedMovement(movement)}</p>
                    </div>
                    <div className="rounded-2xl border border-border/60 bg-card p-4">
                        <p className="text-xs text-muted-foreground">Stock antes y después</p>
                        <p className="mt-1 flex flex-wrap items-center gap-x-2 text-2xl font-bold tabular-nums sm:text-3xl">
                            <span className="text-muted-foreground">{movement.previous_stock.toLocaleString('es-CO')}</span>
                            <MoveRight className="size-5 text-muted-foreground" aria-hidden="true" />
                            <span>{movement.new_stock.toLocaleString('es-CO')}</span>
                        </p>
                    </div>
                </section>

                <Section title="Información">
                    <dl className="grid gap-4 px-5 pb-5 sm:grid-cols-2">
                        <Fact label="Producto">
                            {!product ? (
                                <span className="font-normal text-muted-foreground italic">Producto eliminado</span>
                            ) : product.deleted_at ? (
                                <span className="font-normal text-muted-foreground italic">
                                    {product.code} - {product.name} (eliminado)
                                </span>
                            ) : can('products.view') ? (
                                <Link href={`/products/${product.id}`} className="hover:underline">
                                    {product.code} - {product.name}
                                </Link>
                            ) : (
                                `${product.code} - ${product.name}`
                            )}
                        </Fact>
                        <Fact label="Tipo">{typeStyle(movement.type).longLabel}</Fact>
                        <Fact label="Fecha del movimiento">{formatDateTime(movement.movement_date)}</Fact>
                        <Fact label="Registrado por">{movement.user?.name ?? EMPTY}</Fact>
                        <Fact label="Sucursal">{movement.branch?.name ?? EMPTY}</Fact>
                        <Fact label="Proveedor">
                            {!movement.supplier ? (
                                EMPTY
                            ) : can('suppliers.view') ? (
                                <Link href={`/suppliers/${movement.supplier.id}`} className="hover:underline">
                                    {movement.supplier.name}
                                </Link>
                            ) : (
                                movement.supplier.name
                            )}
                        </Fact>
                        <Fact label="Referencia">{movement.reference || EMPTY}</Fact>
                        {movement.cost && (
                            <Fact label="Costo unitario">
                                {movement.cost.unit_cost === null ? (
                                    EMPTY
                                ) : (
                                    <>
                                        {formatCurrency(Number(movement.cost.unit_cost))}
                                        {movement.cost.total !== null && (
                                            <span className="font-normal text-muted-foreground">
                                                {' '}
                                                · total {formatCurrency(Number(movement.cost.total))}
                                            </span>
                                        )}
                                    </>
                                )}
                            </Fact>
                        )}
                    </dl>
                </Section>

                <Section title="Notas">
                    <p className="px-5 pb-5 text-sm break-words whitespace-pre-wrap">
                        {movement.notes || <span className="text-muted-foreground">Este movimiento no tiene notas.</span>}
                    </p>
                </Section>

                {movement.lots && movement.lots.length > 0 && (
                    <Section title="Lotes" description="Lotes que este movimiento sumó o descontó.">
                        <TableScroll>
                            <table className="w-full text-sm" aria-label="Lotes del movimiento">
                                <thead>
                                    <tr className="border-y border-border/60 text-left text-[11px] tracking-wide text-muted-foreground uppercase">
                                        <th scope="col" className="px-5 py-3 font-medium">
                                            Lote
                                        </th>
                                        <th scope="col" className="px-3 py-3 font-medium">
                                            Vence
                                        </th>
                                        <th scope="col" className="px-3 py-3 pr-5 text-right font-medium">
                                            Cantidad
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border/40">
                                    {movement.lots.map((lot) => (
                                        <tr key={lot.id}>
                                            <td className="px-5 py-3 font-mono text-xs">{lot.batch_number ?? '—'}</td>
                                            <td className="px-3 py-3 whitespace-nowrap">
                                                {lot.expires_at ? formatDateOnly(lot.expires_at) : 'Sin vencimiento'}
                                            </td>
                                            <td className="px-3 py-3 pr-5 text-right font-semibold tabular-nums">{signedLot(lot.quantity)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </TableScroll>
                    </Section>
                )}

                {product && !product.deleted_at && (
                    <div>
                        <Link
                            href={`/products/${product.id}/movements`}
                            className="inline-flex h-11 items-center justify-center gap-2 rounded-xl border border-border/60 bg-card px-4 text-sm font-medium text-foreground transition-colors hover:bg-muted sm:h-10"
                        >
                            <History className="size-4" aria-hidden="true" />
                            Ver historial del producto
                        </Link>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
