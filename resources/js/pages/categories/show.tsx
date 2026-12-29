import { Can } from '@/components/can';
import { CategoryStatusPill } from '@/components/categories/category-list';
import PaginationFooter from '@/components/common/PaginationFooter';
import { useConfirm } from '@/components/confirm-dialog';
import { Section } from '@/components/sales/form-fields';
import { Button } from '@/components/ui/button';
import { TableScroll } from '@/components/ui/table-scroll';
import { useMediaQuery } from '@/hooks/use-media-query';
import { useOnBrandColor } from '@/hooks/use-on-brand-color';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/format';
import { type BreadcrumbItem, type Category } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Package, Pencil, Trash2 } from 'lucide-react';

interface CategoryProduct {
    id: number;
    name: string;
    code: string;
    stock: number;
    status: boolean;
    type: string;
}

interface PageProps {
    category: Pick<Category, 'id' | 'name' | 'description' | 'status' | 'created_at' | 'updated_at'>;
    /** Null for a user who cannot see the catalog. */
    productsCount: number | null;
    /** Null for a user who cannot see the catalog. */
    products: {
        data: CategoryProduct[];
        links: { label: string; url: string | null }[];
        current_page: number;
        from: number;
        to: number;
        total: number;
        last_page: number;
    } | null;
}

function ProductStatus({ active }: { active: boolean }) {
    return <span className="text-xs text-muted-foreground">{active ? 'Activo' : 'Inactivo'}</span>;
}

const stockLabel = (product: CategoryProduct): string => (product.type === 'servicio' ? 'Servicio' : product.stock.toLocaleString('es-CO'));

export default function ShowCategory({ category, productsCount, products }: PageProps) {
    const { confirm, dialog } = useConfirm();
    const onBrand = useOnBrandColor();
    const isWide = useMediaQuery('(min-width: 768px)');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Inicio', href: '/dashboard' },
        { title: 'Categorías', href: '/categories' },
        { title: category.name, href: `/categories/${category.id}` },
    ];

    const handleDelete = async () => {
        const accepted = await confirm({
            title: `¿Eliminar la categoría "${category.name}"?`,
            description: 'Podrás restaurarla después desde Categorías Eliminadas.',
            confirmLabel: 'Eliminar',
            destructive: true,
        });

        if (accepted) {
            router.delete(`/categories/${category.id}`);
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Categoría: ${category.name}`} />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 lg:p-6">
                <div className="flex items-start gap-3">
                    <Link
                        href="/categories"
                        aria-label="Volver"
                        className="flex size-11 shrink-0 items-center justify-center rounded-xl border border-border/60 bg-card text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-4" aria-hidden="true" />
                    </Link>
                    <div className="min-w-0 flex-1">
                        <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">Detalle de la Categoría</p>
                        <h1 className="text-xl leading-tight font-bold break-words sm:text-2xl">{category.name}</h1>
                        <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
                            <span>Creada {formatDate(category.created_at)}</span>
                            <CategoryStatusPill active={category.status} />
                        </p>
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap [&>*:last-child:nth-child(odd)]:col-span-2 sm:[&>*:last-child:nth-child(odd)]:col-span-1">
                    <Can permission="categories.update">
                        <Link
                            href={`/categories/${category.id}/edit`}
                            className="flex h-11 items-center justify-center gap-2 rounded-xl bg-[var(--brand-primary)] px-4 text-sm font-semibold transition-opacity hover:opacity-90 sm:h-10"
                            style={{ color: onBrand.hex }}
                        >
                            <Pencil className="size-4" aria-hidden="true" />
                            Editar
                        </Link>
                    </Can>
                    <Can permission="categories.delete">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={handleDelete}
                            className="h-11 gap-2 rounded-xl border-red-200 px-4 text-red-600 hover:bg-red-50 hover:text-red-700 sm:h-10 dark:border-red-900 dark:text-red-400 dark:hover:bg-red-950/40"
                        >
                            <Trash2 className="size-4" aria-hidden="true" />
                            Eliminar
                        </Button>
                    </Can>
                </div>

                <Section title="Descripción">
                    <p className="px-5 pb-5 text-sm break-words whitespace-pre-wrap">
                        {category.description || <span className="text-muted-foreground">Esta categoría no tiene descripción.</span>}
                    </p>
                </Section>

                <Section
                    title="Productos de esta categoría"
                    description={
                        productsCount === null
                            ? undefined
                            : `${productsCount.toLocaleString('es-CO')} ${productsCount === 1 ? 'producto' : 'productos'}`
                    }
                >
                    {products === null ? (
                        <p className="px-5 pb-5 text-sm text-muted-foreground">No tienes permiso para ver los productos del catálogo.</p>
                    ) : products.data.length === 0 ? (
                        <div className="flex flex-col items-center justify-center gap-3 px-6 py-12 text-center">
                            <span className="flex size-14 items-center justify-center rounded-2xl bg-muted text-muted-foreground">
                                <Package className="size-7" aria-hidden="true" />
                            </span>
                            <p className="font-semibold">Esta categoría aún no tiene productos</p>
                            <p className="text-sm text-muted-foreground">Asígnala desde la edición de cada producto.</p>
                        </div>
                    ) : isWide ? (
                        <TableScroll>
                            <table className="w-full text-sm" aria-label="Productos de la categoría">
                                <thead>
                                    <tr className="border-y border-border/60 text-left text-[11px] tracking-wide text-muted-foreground uppercase">
                                        <th scope="col" className="px-5 py-3 font-medium">
                                            Producto
                                        </th>
                                        <th scope="col" className="px-3 py-3 font-medium">
                                            Código
                                        </th>
                                        <th scope="col" className="px-3 py-3 text-right font-medium">
                                            Stock
                                        </th>
                                        <th scope="col" className="px-3 py-3 pr-5 font-medium">
                                            Estado
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border/40">
                                    {products.data.map((product) => (
                                        <tr key={product.id} className="hover:bg-muted/40">
                                            <td className="px-5 py-3">
                                                <Link href={`/products/${product.id}`} className="font-medium hover:underline">
                                                    {product.name}
                                                </Link>
                                            </td>
                                            <td className="px-3 py-3 font-mono text-xs text-muted-foreground">{product.code}</td>
                                            <td className="px-3 py-3 text-right tabular-nums">{stockLabel(product)}</td>
                                            <td className="px-3 py-3 pr-5">
                                                <ProductStatus active={product.status} />
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </TableScroll>
                    ) : (
                        <ul className="divide-y divide-border/40 border-t border-border/60" aria-label="Productos de la categoría">
                            {products.data.map((product) => (
                                <li key={product.id} className="flex items-start justify-between gap-3 px-5 py-3">
                                    <div className="min-w-0 flex-1">
                                        <Link href={`/products/${product.id}`} className="font-medium break-words hover:underline">
                                            {product.name}
                                        </Link>
                                        <p className="font-mono text-xs text-muted-foreground">{product.code}</p>
                                    </div>
                                    <div className="flex shrink-0 flex-col items-end gap-1">
                                        <span className="text-xs font-medium tabular-nums">Stock: {stockLabel(product)}</span>
                                        <ProductStatus active={product.status} />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    {products && <PaginationFooter data={{ ...products, resourceLabel: 'productos' }} />}
                </Section>
            </div>
            {dialog}
        </AppLayout>
    );
}
