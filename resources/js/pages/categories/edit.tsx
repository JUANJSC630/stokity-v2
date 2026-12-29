import { StickyActions } from '@/components/admin/sticky-actions';
import { SwitchRow } from '@/components/products/product-fields';
import { FormPanel, INPUT_CLASS, LabeledField } from '@/components/sales/form-fields';
import { Button } from '@/components/ui/button';
import { useOnBrandColor } from '@/hooks/use-on-brand-color';
import { useScrollToError } from '@/hooks/use-scroll-to-error';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem, type Category } from '@/types';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Loader2 } from 'lucide-react';

interface PageProps {
    category: Pick<Category, 'id' | 'name' | 'description' | 'status'>;
}

const TEXTAREA_CLASS = cn(INPUT_CLASS, 'h-auto min-h-24 py-2 sm:h-auto');

export default function EditCategory({ category }: PageProps) {
    const onBrand = useOnBrandColor();
    const form = useForm({
        name: category.name,
        description: category.description ?? '',
        status: category.status,
    });

    useScrollToError(form.errors);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Inicio', href: '/dashboard' },
        { title: 'Categorías', href: '/categories' },
        { title: category.name, href: `/categories/${category.id}` },
        { title: 'Editar', href: `/categories/${category.id}/edit` },
    ];

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put(`/categories/${category.id}?return_to=show`);
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Editar Categoría: ${category.name}`} />
            <div className="mx-auto flex w-full max-w-2xl flex-col gap-5 p-4 lg:p-6">
                <div className="flex items-start gap-3">
                    <Link
                        href={`/categories/${category.id}`}
                        aria-label="Volver"
                        className="flex size-11 shrink-0 items-center justify-center rounded-xl border border-border/60 bg-card text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-4" aria-hidden="true" />
                    </Link>
                    <div className="min-w-0">
                        <h1 className="text-xl font-bold tracking-tight sm:text-2xl">Editar Categoría</h1>
                        <p className="truncate text-sm text-muted-foreground">{category.name}</p>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="flex flex-col gap-5">
                    <FormPanel title="Categoría">
                        <LabeledField id="name" label="Nombre" required error={form.errors.name} className="sm:col-span-2">
                            <input
                                id="name"
                                placeholder="Nombre de la categoría"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                maxLength={100}
                                aria-invalid={Boolean(form.errors.name)}
                                aria-describedby={form.errors.name ? 'name-error' : undefined}
                                className={INPUT_CLASS}
                                autoFocus
                            />
                        </LabeledField>
                        <LabeledField id="description" label="Descripción" error={form.errors.description} className="sm:col-span-2">
                            <textarea
                                id="description"
                                placeholder="Opcional"
                                value={form.data.description}
                                onChange={(e) => form.setData('description', e.target.value)}
                                maxLength={500}
                                aria-invalid={Boolean(form.errors.description)}
                                aria-describedby={form.errors.description ? 'description-error' : undefined}
                                className={TEXTAREA_CLASS}
                            />
                        </LabeledField>
                        <SwitchRow
                            id="status"
                            title="Estado"
                            checked={form.data.status}
                            onCheckedChange={(checked) => form.setData('status', checked)}
                            label={form.data.status ? 'Categoría activa' : 'Categoría inactiva'}
                            hint="Una categoría inactiva ya no se ofrece al crear o editar productos."
                            error={form.errors.status}
                        />
                    </FormPanel>

                    <StickyActions>
                        <Link href={`/categories/${category.id}`}>
                            <Button type="button" variant="outline" className="h-11 sm:h-10">
                                Cancelar
                            </Button>
                        </Link>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className="flex h-11 items-center justify-center gap-2 rounded-xl bg-[var(--brand-primary)] px-5 text-sm font-semibold transition-opacity hover:opacity-90 disabled:opacity-60 sm:h-10"
                            style={{ color: onBrand.hex }}
                        >
                            {form.processing && <Loader2 className="size-4 animate-spin" aria-hidden="true" />}
                            Guardar Cambios
                        </button>
                    </StickyActions>
                </form>
            </div>
        </AppLayout>
    );
}
