import { StickyActions } from '@/components/admin/sticky-actions';
import { ImageUpload } from '@/components/image-upload';
import { ControlFlagsFields, emptyControlFlags } from '@/components/products/control-flags';
import { DrugInfoFields, emptyDrugInfo } from '@/components/products/drug-info-fields';
import { GalleryAltText } from '@/components/products/gallery-alt-text';
import { emptyPresentations, PresentationFields } from '@/components/products/presentation-fields';
import {
    CommissionField,
    MoneyField,
    NumberField,
    PromotionFields,
    SwitchRow,
    TaxField,
    VatTreatmentField,
} from '@/components/products/product-fields';
import { emptyStorefrontInfo, StorefrontInfoFields } from '@/components/products/storefront-info-fields';
import { supplierError, SupplierLinks, type SupplierLink } from '@/components/products/supplier-links';
import { TagPicker } from '@/components/products/tag-picker';
import { FormPanel, INPUT_CLASS, LabeledField, OptionSelect, Section } from '@/components/sales/form-fields';
import { ScanButton } from '@/components/scanner/scan-button';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { useModules } from '@/hooks/use-modules';
import { useOnBrandColor } from '@/hooks/use-on-brand-color';
import { usePermissions } from '@/hooks/use-permissions';
import { useScrollToError } from '@/hooks/use-scroll-to-error';
import { useWebStore } from '@/hooks/use-web-store';
import AppLayout from '@/layouts/app-layout';
import { purchasePriceError, salePriceError } from '@/lib/product-price';
import { type Branch, type BreadcrumbItem, type Category, type Product, type ProductTag, type Supplier, type SupplierProduct } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import axios from 'axios';
import { AlertTriangle, ArrowLeft, Loader2, Save, Sparkles, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';

interface EditProductProps {
    product: Product & { suppliers?: SupplierProduct[] };
    categories: Category[];
    branches: Branch[];
    suppliers?: Supplier[];
    tags?: ProductTag[];
    userBranchId?: number | null;
    /** Only sent while the optional "presentations" module is on. */
    unitPriceRounding?: number | null;
}

export default function EditProduct({
    product,
    categories = [],
    branches = [],
    suppliers = [],
    tags = [],
    userBranchId = null,
    unitPriceRounding = null,
}: EditProductProps) {
    const { can } = usePermissions();
    const hasWebStore = useWebStore();
    const { moduleEnabled } = useModules();
    const hasDrugInfo = moduleEnabled('drug_info');
    const hasControls = moduleEnabled('controlled_drugs');
    const hasPresentations = moduleEnabled('presentations');
    const isService = product.type === 'servicio';
    const onBrand = useOnBrandColor();

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Inicio', href: '/dashboard' },
        { title: 'Catálogo', href: '/products' },
        { title: isService ? 'Editar Servicio' : 'Editar Producto', href: `/products/${product.id}/edit` },
    ];

    const { flash } = usePage<{ flash: { error?: string } }>().props;

    const [dialogOpen, setDialogOpen] = useState(false);
    const [dialogMsg, setDialogMsg] = useState('');
    const [showDeleteModal, setShowDeleteModal] = useState(false);
    const [deleteError, setDeleteError] = useState<string | null>(null);

    useEffect(() => {
        if (flash?.error) setDeleteError(flash.error);
    }, [flash?.error]);

    const linkedNames = Object.fromEntries((product.suppliers ?? []).map((supplier) => [supplier.id, supplier.name]));

    const form = useForm({
        name: product.name,
        code: product.code,
        description: product.description || '',
        purchase_price: Number(product.purchase_price),
        sale_price: Number(product.sale_price),
        discount_percent: product.discount_percent != null ? Number(product.discount_percent) : ('' as number | ''),
        discount_ends_on: product.discount_ends_on ? String(product.discount_ends_on).slice(0, 10) : '',
        commission_percent: product.commission_percent != null ? Number(product.commission_percent) : ('' as number | ''),
        vat_treatment: (product.vat_treatment ?? '') as '' | 'exempt' | 'excluded',
        tax: Number(product.tax ?? 0) as number | '',
        min_stock: product.min_stock as number | '',
        category_id: product.category_id,
        branch_id: product.branch_id,
        status: product.status,
        type: product.type as 'producto' | 'servicio',
        variable_price: product.variable_price,
        image: null as File | null,
        tag_ids: (product.tags ?? []).map((tag) => tag.id),
        sync_tags: true,
        ...emptyStorefrontInfo(product),
        // Only sent while the module is on, so the request stays the same otherwise.
        ...(hasDrugInfo ? emptyDrugInfo(product.drug_info) : {}),
        ...(hasControls ? emptyControlFlags(product.control) : {}),
        ...(hasPresentations && !isService ? emptyPresentations(product.presentations) : {}),
        suppliers: (product.suppliers ?? []).map(
            (supplier): SupplierLink => ({
                supplier_id: supplier.id,
                purchase_price: supplier.pivot.purchase_price != null ? String(supplier.pivot.purchase_price) : '',
                supplier_code: supplier.pivot.supplier_code ?? '',
                is_default: supplier.pivot.is_default,
            }),
        ),
        // Only true once the user touches the list, so saving anything else never rewrites the links.
        sync_suppliers: false as boolean,
        _method: 'PUT',
    });

    useScrollToError(form.errors);

    const handleGenerateCode = async () => {
        if (!form.data.name) {
            setDialogMsg('Ingrese el nombre primero');
            setDialogOpen(true);
            return;
        }
        form.setData('code', '');
        try {
            const response = await axios.post('/products/generate-code', { name: form.data.name });
            form.setData('code', response.data.code);
        } catch (error) {
            setDialogMsg(axios.isAxiosError(error) ? error.response?.data?.error || 'No se pudo generar el código' : 'No se pudo generar el código');
            setDialogOpen(true);
        }
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        const saleError = salePriceError({
            price: form.data.sale_price,
            isVariablePriceService: isService && form.data.variable_price,
            savedPrice: product.sale_price,
        });
        const purchaseError = purchasePriceError(form.data.purchase_price);
        if (saleError || purchaseError) {
            if (saleError) form.setError('sale_price', saleError);
            if (purchaseError) form.setError('purchase_price', purchaseError);
            return;
        }
        form.post(`/products/${product.id}`, { forceFormData: true });
    };

    const handleDelete = () => {
        if (product.stock > 0) {
            setDeleteError(
                `Este producto tiene ${product.stock} unidades en inventario. Debes dar de baja el stock desde Movimientos de Stock antes de eliminarlo.`,
            );
            return;
        }
        router.delete(`/products/${product.id}`, {
            preserveState: true,
            onSuccess: () => {
                setShowDeleteModal(false);
                setDeleteError(null);
            },
        });
    };

    const handleCloseDeleteModal = () => {
        setShowDeleteModal(false);
        setDeleteError(null);
    };

    const noun = isService ? 'servicio' : 'producto';

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={isService ? 'Editar Servicio' : 'Editar Producto'} />

            <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Error</DialogTitle>
                        <DialogDescription>{dialogMsg}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button onClick={() => setDialogOpen(false)} autoFocus>
                            Aceptar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 lg:p-6">
                <div className="flex items-start gap-3">
                    <Link
                        href="/products"
                        aria-label="Volver"
                        className="flex size-11 shrink-0 items-center justify-center rounded-xl border border-border/60 bg-card text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <ArrowLeft className="size-4" aria-hidden="true" />
                    </Link>
                    <div className="min-w-0">
                        <h1 className="text-xl font-bold tracking-tight sm:text-2xl">{isService ? 'Editar Servicio' : 'Editar Producto'}</h1>
                        <p className="truncate text-sm text-muted-foreground">
                            {product.name} · <span className="font-mono">{product.code}</span>
                        </p>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
                    <div className="contents lg:col-start-2 lg:row-span-5 lg:row-start-1 lg:flex lg:flex-col lg:gap-5">
                        <FormPanel title="Imagen">
                            <ImageUpload
                                id="image"
                                label="Imagen del producto"
                                layout="canvas"
                                shape="landscape"
                                file={form.data.image}
                                currentUrl={product.image_url || null}
                                error={
                                    form.errors.image ??
                                    (product.image_ok === false && !form.data.image ? 'Esta foto ya no existe. Súbela de nuevo.' : undefined)
                                }
                                onChange={(file) => form.setData('image', file)}
                            />
                        </FormPanel>
                        {hasWebStore && (
                            <FormPanel title="Etiquetas" description="Se muestran en la tienda web, por ejemplo «Artesanal».">
                                <TagPicker
                                    tags={tags}
                                    selectedIds={form.data.tag_ids}
                                    onChange={(ids) => form.setData('tag_ids', ids)}
                                    max={10}
                                    error={form.errors.tag_ids}
                                    canManage={can('products.update')}
                                />
                            </FormPanel>
                        )}
                        <div className="order-last">
                            <FormPanel title="Estado">
                                <SwitchRow
                                    id="status"
                                    title="Visibilidad"
                                    checked={form.data.status}
                                    onCheckedChange={(checked) => form.setData('status', checked)}
                                    disabled={form.processing}
                                    label={form.data.status ? 'Activo' : 'Inactivo'}
                                    hint={`Los ${isService ? 'servicios' : 'productos'} inactivos no se mostrarán en el sistema.`}
                                    error={form.errors.status}
                                />
                            </FormPanel>
                        </div>
                    </div>

                    <div className="lg:col-start-1">
                        <FormPanel title="Información" description="Actualiza los datos. Los campos marcados con * son obligatorios.">
                            <LabeledField id="name" label="Nombre" required error={form.errors.name}>
                                <input
                                    id="name"
                                    placeholder="Nombre"
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    className={INPUT_CLASS}
                                />
                            </LabeledField>

                            <LabeledField id="code" label="Código" required error={form.errors.code}>
                                <div className="flex gap-2">
                                    <input
                                        id="code"
                                        placeholder="Código único"
                                        value={form.data.code}
                                        onChange={(e) => form.setData('code', e.target.value)}
                                        className={INPUT_CLASS}
                                    />
                                    <ScanButton
                                        mode="single"
                                        title="Leer el código del producto"
                                        label="Leer el código de barras con la cámara"
                                        onDetect={(code) => {
                                            form.setData('code', code);
                                            form.clearErrors('code');
                                            return { kind: 'ok', text: code };
                                        }}
                                    />
                                    <Button
                                        aria-label="Generar código"
                                        type="button"
                                        variant="outline"
                                        title="Generar código"
                                        onClick={handleGenerateCode}
                                        className="size-11 touch-target shrink-0 sm:size-9"
                                    >
                                        <Sparkles className="size-4" aria-hidden="true" />
                                    </Button>
                                </div>
                                <p className="text-xs text-muted-foreground">Código o SKU para identificar el {noun}. Máximo 50 caracteres.</p>
                            </LabeledField>

                            <LabeledField id="category_id" label="Categoría" required error={form.errors.category_id}>
                                <OptionSelect
                                    id="category_id"
                                    value={form.data.category_id.toString()}
                                    onValueChange={(value) => form.setData('category_id', parseInt(value))}
                                    options={categories}
                                    placeholder="Seleccionar categoría"
                                />
                            </LabeledField>

                            <LabeledField id="branch_id" label="Sucursal" required error={form.errors.branch_id}>
                                <OptionSelect
                                    id="branch_id"
                                    value={form.data.branch_id.toString()}
                                    onValueChange={(value) => form.setData('branch_id', parseInt(value))}
                                    options={branches}
                                    placeholder="Seleccionar sucursal"
                                    disabled={userBranchId !== null && !branches.some((b) => b.id === userBranchId)}
                                />
                            </LabeledField>

                            <LabeledField id="description" label="Descripción" error={form.errors.description} className="sm:col-span-2">
                                <Textarea
                                    id="description"
                                    placeholder={isService ? 'Descripción detallada del servicio' : 'Descripción detallada del producto'}
                                    rows={4}
                                    value={form.data.description}
                                    onChange={(e: React.ChangeEvent<HTMLTextAreaElement>) => form.setData('description', e.target.value)}
                                    className="text-base sm:text-sm"
                                />
                            </LabeledField>
                        </FormPanel>
                    </div>

                    <div className="lg:col-start-1">
                        <FormPanel title="Precios">
                            <MoneyField
                                id="purchase_price"
                                label={isService ? 'Costo del servicio' : 'Precio de compra'}
                                value={form.data.purchase_price}
                                error={form.errors.purchase_price}
                                hint="Lo que te cuesta comprar o producir el artículo."
                                onChange={(v) => {
                                    form.setData('purchase_price', v);
                                    form.clearErrors('purchase_price');
                                }}
                            />
                            <MoneyField
                                id="sale_price"
                                label={isService ? 'Precio base' : 'Precio de venta'}
                                required
                                value={form.data.sale_price}
                                error={form.errors.sale_price}
                                hint={
                                    isService
                                        ? form.data.variable_price
                                            ? 'Referencia — el vendedor puede modificarlo en cada venta.'
                                            : 'Precio fijo aplicado en el POS.'
                                        : 'Precio al que se vende al cliente.'
                                }
                                onChange={(v) => {
                                    form.setData('sale_price', v);
                                    form.clearErrors('sale_price');
                                }}
                            />
                            <TaxField
                                value={form.data.tax}
                                error={form.errors.tax}
                                hint="Porcentaje de impuesto (ej: 19 para IVA)."
                                onInput={(value) => form.setData('tax', value)}
                            />
                            {isService && (
                                <SwitchRow
                                    id="variable_price"
                                    title="Precio variable"
                                    checked={form.data.variable_price}
                                    onCheckedChange={(checked) => {
                                        form.setData('variable_price', checked);
                                        form.clearErrors('sale_price');
                                    }}
                                    label={
                                        form.data.variable_price
                                            ? 'Activado — el vendedor ingresa el precio en cada venta'
                                            : 'Desactivado — precio fijo'
                                    }
                                />
                            )}
                            {!(isService && form.data.variable_price) && (
                                <PromotionFields
                                    listPrice={form.data.sale_price}
                                    percent={form.data.discount_percent}
                                    endsOn={form.data.discount_ends_on}
                                    onPercent={(value) => form.setData('discount_percent', value)}
                                    onEndsOn={(value) => form.setData('discount_ends_on', value)}
                                    percentError={form.errors.discount_percent}
                                    endsOnError={form.errors.discount_ends_on}
                                />
                            )}
                            {moduleEnabled('einvoicing') && (
                                <VatTreatmentField
                                    value={form.data.vat_treatment}
                                    tax={form.data.tax}
                                    onChange={(value) => {
                                        form.setData('vat_treatment', value);
                                        form.clearErrors('vat_treatment');
                                    }}
                                    error={form.errors.vat_treatment}
                                />
                            )}
                            {moduleEnabled('commissions') && (
                                <CommissionField
                                    value={form.data.commission_percent}
                                    tax={Number(form.data.tax)}
                                    onChange={(value) => {
                                        form.setData('commission_percent', value);
                                        form.clearErrors('commission_percent');
                                    }}
                                    error={form.errors.commission_percent}
                                />
                            )}
                        </FormPanel>
                    </div>

                    {!isService && (
                        <div className="lg:col-start-1">
                            <FormPanel title="Inventario">
                                <div className="space-y-1.5">
                                    <p className="text-xs font-medium">Stock actual</p>
                                    <div className="flex h-11 items-center gap-2 rounded-lg border border-border/60 bg-muted/40 px-3 text-sm sm:h-9">
                                        <span className="font-semibold tabular-nums">{product.stock}</span>
                                        <span className="text-muted-foreground">unidades</span>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        El stock se actualiza mediante{' '}
                                        <a href="/stock-movements/create" className="underline">
                                            movimientos de stock
                                        </a>
                                        .
                                    </p>
                                </div>
                                <NumberField
                                    id="min_stock"
                                    label="Stock mínimo"
                                    required
                                    value={form.data.min_stock}
                                    error={form.errors.min_stock}
                                    hint="Se avisa de bajo stock cuando las unidades sean iguales o menores a este valor."
                                    onChange={(value) => form.setData('min_stock', value)}
                                />
                            </FormPanel>
                        </div>
                    )}

                    {!isService && suppliers.length > 0 && can('products.sync_suppliers') && (
                        <div className="lg:col-start-1">
                            <FormPanel title="Proveedores" description="Con su precio acordado y el código de su catálogo.">
                                <SupplierLinks
                                    suppliers={suppliers}
                                    links={form.data.suppliers}
                                    names={linkedNames}
                                    onChange={(links) => {
                                        form.setData('suppliers', links);
                                        form.setData('sync_suppliers', true);
                                    }}
                                    error={supplierError(form.errors)}
                                />
                            </FormPanel>
                        </div>
                    )}

                    {hasControls && (
                        <div className="lg:col-start-1">
                            <ControlFlagsFields
                                data={emptyControlFlags(form.data)}
                                errors={form.errors}
                                onChange={(key, value) => {
                                    form.setData(key, value);
                                    form.clearErrors(key);
                                }}
                            />
                        </div>
                    )}

                    {hasPresentations && !isService && (
                        <div className="lg:col-start-1">
                            <PresentationFields
                                rows={form.data.presentations ?? []}
                                errors={form.errors as Record<string, string | undefined>}
                                rounding={unitPriceRounding}
                                onChange={(rows) => form.setData('presentations', rows)}
                                onUseUnitPrice={(price) => form.setData('sale_price', price)}
                            />
                        </div>
                    )}

                    {hasDrugInfo && (
                        <div className="lg:col-start-1">
                            <DrugInfoFields
                                data={emptyDrugInfo(form.data)}
                                errors={form.errors}
                                onChange={(key, value) => {
                                    form.setData(key, value);
                                    form.clearErrors(key);
                                }}
                            />
                        </div>
                    )}

                    {hasWebStore && (
                        <div className="lg:col-start-1">
                            <StorefrontInfoFields
                                data={form.data}
                                errors={form.errors}
                                onChange={(key, value) => {
                                    form.setData(key, value as never);
                                    form.clearErrors(key);
                                }}
                            />
                        </div>
                    )}

                    <div className="order-[10000] lg:col-span-2">
                        <StickyActions>
                            <Link href="/products">
                                <Button type="button" variant="outline" className="h-11 touch-target sm:h-10">
                                    Cancelar
                                </Button>
                            </Link>
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="flex h-11 touch-target items-center justify-center gap-2 rounded-xl bg-[var(--brand-primary)] px-5 text-sm font-semibold transition-opacity hover:opacity-90 disabled:opacity-60 sm:h-10"
                                style={{ color: onBrand.hex }}
                            >
                                {form.processing ? (
                                    <Loader2 className="size-4 animate-spin" aria-hidden="true" />
                                ) : (
                                    <Save className="size-4" aria-hidden="true" />
                                )}
                                Guardar Cambios
                            </button>
                        </StickyActions>
                    </div>
                </form>

                {hasWebStore && <GalleryAltText productId={product.id} images={product.images ?? []} />}

                <Section title="Zona de peligro" description={`El ${noun} se envía a la papelera y puedes restaurarlo más tarde.`}>
                    <div className="px-5 pb-5">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setShowDeleteModal(true)}
                            className="h-11 touch-target w-full gap-2 border-red-200 text-red-600 hover:bg-red-50 hover:text-red-700 sm:h-10 sm:w-auto dark:border-red-900 dark:text-red-400 dark:hover:bg-red-950/40"
                        >
                            <Trash2 className="size-4" aria-hidden="true" />
                            Eliminar
                        </Button>
                    </div>
                </Section>

                <Dialog
                    open={showDeleteModal}
                    onOpenChange={(open) => {
                        if (!open) handleCloseDeleteModal();
                    }}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>¿Eliminar {noun}?</DialogTitle>
                            <DialogDescription>Esta acción enviará el {noun} a la papelera. ¿Deseas continuar?</DialogDescription>
                        </DialogHeader>

                        {deleteError ? (
                            <div className="flex items-start gap-3 rounded-md bg-red-50 p-3 text-red-800 dark:bg-red-950 dark:text-red-300">
                                <AlertTriangle className="mt-0.5 h-5 w-5 shrink-0" />
                                <p className="text-sm">{deleteError}</p>
                            </div>
                        ) : (
                            <div className="flex items-center gap-3 rounded-md bg-amber-50 p-3 text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                                <AlertTriangle className="h-5 w-5" />
                                <p className="text-sm">El {noun} será enviado a la papelera. Puedes restaurarlo más tarde.</p>
                            </div>
                        )}

                        <DialogFooter>
                            <Button variant="outline" onClick={handleCloseDeleteModal}>
                                {deleteError ? 'Cerrar' : 'Cancelar'}
                            </Button>
                            {!deleteError && (
                                <Button variant="destructive" onClick={handleDelete} disabled={form.processing}>
                                    Eliminar
                                </Button>
                            )}
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </div>
        </AppLayout>
    );
}
