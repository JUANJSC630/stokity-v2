<?php

namespace App\Http\Controllers;

use App\Http\Requests\BulkProductCommissionRequest;
use App\Http\Requests\BulkProductDiscountRequest;
use App\Http\Requests\ProductRequest;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductTag;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Rules\TenantExists;
use App\Services\Batches\BatchIntent;
use App\Services\Batches\BatchLedger;
use App\Services\Batches\ExpiryReport;
use App\Services\Batches\ExpiryTrafficLight;
use App\Services\Batches\LotIntake;
use App\Services\BlobStorageService;
use App\Services\Commissions\CommissionService;
use App\Services\ControlledDrugService;
use App\Services\DrugInfoService;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Services\PresentationService;
use App\Services\StockMovementService;
use App\Support\WordSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ProductController extends Controller
{
    public function __construct(
        private StockMovementService $stockMovements,
        private LotIntake $lotIntake,
        private BlobStorageService $blob,
        private DrugInfoService $drugInfo,
        private ControlledDrugService $controls,
        private BatchLedger $batches,
        private ExpiryTrafficLight $expiry,
        private ExpiryReport $expiryReport,
        private PresentationService $presentations,
        private CommissionService $commissions,
    ) {}

    /**
     * Display a listing of the resource.
     */
    /**
     * The filters of the catalog list. The bulk actions use the same ones, so "every product of this
     * filter" means the same thing on the screen and on the server.
     *
     * @param  Builder<Product>  $query
     */
    private function applyCatalogFilters(Builder $query, Request $request, User $user): void
    {
        // Filtrar por sucursal del usuario si no es administrador
        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        }

        // Búsqueda eficiente usando join
        if ($request->search) {
            $search = $request->search;
            $query->leftJoin('branches', 'products.branch_id', '=', 'branches.id')
                ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
                ->where(function ($q) use ($search) {
                    $q->where('products.name', 'like', "%{$search}%")
                        ->orWhere('products.code', 'like', "%{$search}%")
                        ->orWhere('products.description', 'like', "%{$search}%");
                    $this->drugInfo->orWhereIngredient($q, $search);
                })
                ->select('products.*');
        }

        if ($request->has('status') && $request->status !== 'all') {
            $query->where('products.status', $request->status);
        }

        if ($request->category) {
            $query->where('category_id', $request->category);
        }

        // Solo permitir filtro por sucursal si es administrador
        if ($request->branch && ! $user->isRestrictedToOwnBranch()) {
            $query->where('branch_id', $request->branch);
        }

        if ($request->filled('type') && in_array($request->type, ['producto', 'servicio'])) {
            $query->where('products.type', $request->type);
        }

        $this->controls->filter($query, $request->string('control')->toString());

        if ($this->expiry->enabled() && in_array($request->input('expiry'), ExpiryTrafficLight::BANDS, true)) {
            $query->whereIn('products.id', $this->expiryReport->productIdsInBand($request->input('expiry')));
        }
    }

    public function index(Request $request)
    {
        $query = Product::query();

        $with = ['branch', 'category', 'tags:product_tags.id,product_tags.name'];

        if ($this->controls->enabled()) {
            $with[] = ControlledDrugService::RELATION;
        }

        $query->with($with);

        $user = Auth::user();
        $this->applyCatalogFilters($query, $request, $user);

        $products = $query->orderBy('created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        // El precio de compra es dato sensible: no debe viajar en el payload de
        // quien no tiene el permiso de campo products.view_purchase_price.
        if (! $user->can('products.view_purchase_price')) {
            $products->getCollection()->each->makeHidden(['purchase_price']);
        }

        if ($this->expiry->enabled() || $this->batches->blocksExpired()) {
            $this->attachExpiry($products->getCollection());
        }

        $categories = Category::where('status', true)->get();

        // Solo mostrar todas las sucursales si es administrador
        $branches = ! $user->isRestrictedToOwnBranch()
            ? Branch::where('status', true)->get()
            : Branch::where('id', $user->branch_id)->get();

        return Inertia::render('products/index', [
            'products' => $products,
            'categories' => $categories,
            'branches' => $branches,
            'tags' => ProductTag::query()->orderBy('name')->get(['id', 'name']),
            'filters' => $request->only(['search', 'status', 'category', 'branch', 'type', ...($this->controls->enabled() ? ['control'] : []), ...($this->expiry->enabled() ? ['expiry'] : [])]),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $user = Auth::user();
        $categories = Category::where('status', true)->get();

        // If user is admin, get all branches, otherwise only user's branch
        $branches = ! $user->isRestrictedToOwnBranch()
            ? Branch::where('status', true)->get()
            : Branch::where('id', $user->branch_id)->get();

        return Inertia::render('products/create', [
            'categories' => $categories,
            'branches' => $branches,
            'tags' => ProductTag::query()->orderBy('name')->get(['id', 'name']),
            'suppliers' => $user->can('products.sync_suppliers')
                ? Supplier::whereIn('branch_id', $branches->pluck('id'))->where('status', true)->orderBy('name')->get(['id', 'name', 'nit', 'branch_id'])
                : [],
            'userBranchId' => $user->branch_id,
            'lotExpiryRequired' => $this->lotIntake->expiryRequired(),
            ...$this->presentationProps(),
        ]);
    }

    /**
     * The unit price rounding for the box-price helper of the product form
     * (optional "presentations" module); nothing while the module is off.
     *
     * @return array{unitPriceRounding?: int|null}
     */
    private function presentationProps(): array
    {
        return $this->presentations->enabled() ? ['unitPriceRounding' => $this->presentations->rounding()] : [];
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ProductRequest $request)
    {
        // Validar y obtener datos
        $validated = $request->validated();

        // The commission is a field of the optional module: without it the request cannot set it.
        if (! $this->commissions->enabled()) {
            unset($validated['commission_percent']);
        }

        $validated = $this->withVatTreatment($validated);

        if (($validated['type'] ?? null) === 'servicio') {
            $validated['stock'] = 0;
            $validated['min_stock'] = 0;
        }

        $validated['purchase_price'] ??= 0;
        $suppliers = $this->pullSuppliers($validated);
        $lot = $this->lotIntake->recordsOpeningLot($validated['type'] ?? null, $validated['stock']) ? $this->lotIntake->receipt($request) : null;
        unset($validated['batch_number'], $validated['expires_at'], $validated['confirm_lot']);

        if ($request->hasFile('image')) {
            $validated['image'] = $this->blob->upload($request->file('image'), 'products');
            $validated += ['image_ok' => true, 'image_checked_at' => now()];
        }

        $tagIds = $validated['tag_ids'] ?? [];
        unset($validated['tag_ids'], $validated['sync_tags']);
        $drugInfo = $this->drugInfo->pull($validated);
        $controls = $this->controls->pull($validated);
        $presentations = $this->presentations->pull($validated);

        $product = DB::transaction(function () use ($validated, $suppliers, $lot) {
            $product = Product::create($validated);

            if (! $product->isService()) {
                $product->suppliers()->sync($suppliers);
            }

            if ($lot !== null) {
                $this->recordOpeningLot($product, $lot, $suppliers);
            }

            return $product;
        });
        $product->tags()->sync($tagIds);

        if ($presentations !== null && ! $product->isService()) {
            $this->presentations->sync($product, $presentations);
        }

        if ($drugInfo !== null) {
            $this->drugInfo->save($product, $drugInfo);
        }

        if ($controls !== null) {
            $this->controls->save($product, $controls);
        }

        // Registrar en log - podría implementarse un sistema de auditoría aquí
        // Log::info('Product created', ['product_id' => $product->id, 'user_id' => Auth::id()]);

        // Redireccionar con mensaje de éxito
        return redirect()->route('products.index')
            ->with('success', 'Producto creado exitosamente');
    }

    /**
     * Display the specified resource.
     */
    public function show(Product $product)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id, 403);

        // Cargar relaciones
        $product->load(['category', 'branch']);

        if (! $user->can('products.view_purchase_price')) {
            $product->makeHidden(['purchase_price']);
        }

        $props = ['product' => $product];

        if ($this->drugInfo->enabled()) {
            $product->load('drugInfo');
            $props['sameIngredientProducts'] = $this->drugInfo->sameIngredient($product, $user);
        }

        if ($this->controls->enabled()) {
            $product->load('control');
        }

        if ($this->presentations->enabled()) {
            $product->load('presentations');
        }

        if (! $product->isService() && $user->can('batches.view')) {
            $props['lots'] = $this->lotsOf($product);
        }

        return Inertia::render('products/show', $props);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Product $product)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id, 403);

        $categories = Category::where('status', true)->get();

        $branches = ! $user->isRestrictedToOwnBranch()
            ? Branch::where('status', true)->get()
            : Branch::where('id', $user->branch_id)->get();

        // Suppliers available for this branch
        $suppliers = Supplier::where('branch_id', $product->branch_id)
            ->where('status', true)
            ->orderBy('name')
            ->get(['id', 'name', 'nit']);

        // Already linked suppliers with pivot data
        $product->load(['suppliers', 'tags:product_tags.id,product_tags.name', 'images']);

        if ($this->drugInfo->enabled()) {
            $product->load('drugInfo');
        }

        if ($this->controls->enabled()) {
            $product->load('control');
        }

        if ($this->presentations->enabled()) {
            $product->load('presentations');
        }

        return Inertia::render('products/edit', [
            'product' => $product,
            'tags' => ProductTag::query()->orderBy('name')->get(['id', 'name']),
            'categories' => $categories,
            'branches' => $branches,
            'suppliers' => $suppliers,
            'userBranchId' => $user->branch_id,
            ...$this->presentationProps(),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(ProductRequest $request, Product $product)
    {
        abort_unless($request->user()->can('products.update'), 403, 'No tienes permisos para editar productos.');

        // Validar y obtener datos
        $validated = $request->validated();

        // The commission is a field of the optional module: without it the request cannot set it.
        if (! $this->commissions->enabled()) {
            unset($validated['commission_percent']);
        }

        $validated = $this->withVatTreatment($validated);

        // Never overwrite stock through the edit form — use stock movements instead
        unset($validated['stock']);

        // A branch-restricted user can never reassign a product to another
        // branch, even though ProductRequest::authorize() already confirmed
        // the product currently belongs to their own branch.
        if ($request->user()->isRestrictedToOwnBranch()) {
            unset($validated['branch_id']);
        }

        if ($request->hasFile('image')) {
            // The old file is only queued: blobs:purge keeps it while the
            // gallery (or anything else) still uses the same URL.
            $this->blob->scheduleDelete($product->image);
            $validated['image'] = $this->blob->upload($request->file('image'), 'products');
            $validated += ['cover_image_id' => null, 'image_ok' => true, 'image_checked_at' => now()];
        } else {
            unset($validated['image']);
        }

        if (array_key_exists('purchase_price', $validated)) {
            $validated['purchase_price'] ??= 0;
        }

        $syncSuppliers = ($validated['sync_suppliers'] ?? false) && $request->user()->can('products.sync_suppliers');
        $suppliers = $this->pullSuppliers($validated);
        $syncTags = array_key_exists('tag_ids', $validated) || ($validated['sync_tags'] ?? false);
        $tagIds = $validated['tag_ids'] ?? [];
        unset($validated['tag_ids'], $validated['sync_tags']);
        $drugInfo = $this->drugInfo->pull($validated);
        $controls = $this->controls->pull($validated);
        $presentations = $this->presentations->pull($validated);

        // Actualizar el producto
        $product->update($validated);

        if ($syncSuppliers && ! $product->isService()) {
            $product->suppliers()->sync($suppliers);
        }

        if ($presentations !== null && ! $product->isService()) {
            $this->presentations->sync($product, $presentations);
        }

        if ($drugInfo !== null) {
            $this->drugInfo->save($product, $drugInfo);
        }

        if ($controls !== null) {
            $this->controls->save($product, $controls);
        }

        if ($syncTags && collect($product->tags()->sync($tagIds))->flatten()->isNotEmpty()) {
            // Changing only the tags leaves the product row itself untouched,
            // but the storefront sees a changed product (updated_since sync).
            $product->touch();
        }

        // Redireccionar con mensaje de éxito
        return redirect()->route('products.show', $product)
            ->with('success', 'Producto actualizado exitosamente');
    }

    /**
     * Saves the alternative text of the product's gallery images (the photos
     * the web store uploads through the API). Every id must belong to THIS
     * product; an empty text clears it.
     */
    public function updateImagesAltText(Request $request, Product $product): RedirectResponse
    {
        abort_unless($request->user()->can('products.update'), 403, 'No tienes permisos para editar productos.');
        abort_if($request->user()->isRestrictedToOwnBranch() && $product->branch_id !== $request->user()->branch_id, 403);

        $imageIds = $product->images()->pluck('id');

        $validated = $request->validate([
            'images' => ['required', 'array', 'max:'.ProductImage::MAX_PER_PRODUCT],
            'images.*.id' => ['required', 'integer', Rule::in($imageIds)],
            'images.*.alt_text' => ['nullable', 'string', 'max:255'],
        ], [
            'images.*.id.in' => 'Una de las imágenes no pertenece a este producto.',
            'images.*.alt_text.max' => 'El texto alternativo no puede tener más de 255 caracteres.',
        ]);

        foreach ($validated['images'] as $row) {
            $product->images()->whereKey($row['id'])->firstOrFail()->update(['alt_text' => $row['alt_text'] ?? null]);
        }

        return back()->with('success', 'Textos alternativos guardados.');
    }

    /**
     * Removes the supplier links from the validated data and returns them as
     * sync() expects: supplier id => pivot columns.
     *
     * @param  array<string, mixed>  $validated
     * @return array<int, array{purchase_price: mixed, supplier_code: string|null, is_default: bool}>
     */
    private function pullSuppliers(array &$validated): array
    {
        $links = [];
        foreach ($validated['suppliers'] ?? [] as $row) {
            $links[(int) $row['supplier_id']] = [
                'purchase_price' => $row['purchase_price'] ?? null,
                'supplier_code' => $row['supplier_code'] ?? null,
                'is_default' => (bool) ($row['is_default'] ?? false),
            ];
        }
        unset($validated['suppliers'], $validated['sync_suppliers']);

        return $links;
    }

    /**
     * Puts the opening stock of a new product under its lot. The stock movement
     * is what links the lot to who entered it, from which supplier and when.
     *
     * @param  array<int, array{is_default: bool}>  $suppliers
     */
    private function recordOpeningLot(Product $product, BatchIntent $lot, array $suppliers): void
    {
        $default = array_key_first(array_filter($suppliers, fn (array $link) => $link['is_default']));

        $this->stockMovements->record(
            product: $product,
            type: 'ingreso',
            quantity: $product->stock,
            previousStock: 0,
            newStock: $product->stock,
            branchId: $product->branch_id,
            userId: (int) Auth::id(),
            reference: 'Stock inicial',
            supplierId: $default ?? (count($suppliers) === 1 ? array_key_first($suppliers) : null),
            batch: $lot,
        );
    }

    /**
     * Sync the suppliers associated with a product.
     */
    public function syncSuppliers(Request $request, Product $product): RedirectResponse
    {
        abort_unless($request->user()->can('products.sync_suppliers'), 403, 'No tienes permisos para vincular proveedores.');
        abort_if($request->user()->isRestrictedToOwnBranch() && $product->branch_id !== $request->user()->branch_id, 403);

        $validated = $request->validate(ProductRequest::supplierRules($product->branch_id));

        $product->suppliers()->sync($this->pullSuppliers($validated));

        return back()->with('success', 'Proveedores del producto actualizados.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Product $product)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        abort_unless($user->can('products.delete'), 403, 'No tienes permisos para eliminar productos.');
        abort_if($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id, 403);

        if ($product->stock > 0) {
            return back()->with('error', "No puedes eliminar \"{$product->name}\" porque tiene {$product->stock} unidades en inventario. Da de baja el stock primero desde Movimientos de Stock.");
        }

        $product->delete();

        return redirect()->route('products.index')
            ->with('success', 'Producto enviado a la papelera');
    }

    /**
     * Display a listing of trashed resources.
     */
    public function trashed(Request $request)
    {
        abort_unless($request->user()->can('products.delete'), 403, 'No tienes permisos para ver la papelera de productos.');

        $query = Product::onlyTrashed()
            ->with(['category', 'branch'])
            ->orderBy('name');

        // Filter by search term
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // Filter by category if requested
        if ($request->filled('category')) {
            $query->where('category_id', $request->category);
        }

        // A branch-restricted user can never widen the trash listing past
        // their own branch, even via a `branch` query param — only an
        // unrestricted user's explicit filter is honored.
        $user = Auth::user();
        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch')) {
            $query->where('branch_id', $request->branch);
        }

        $paginatedProducts = $query->paginate(10)->withQueryString();
        $categories = Category::all();
        $branches = ! Auth::user()->isRestrictedToOwnBranch() ? Branch::all() : [];

        $products = [
            'data' => $paginatedProducts->items(),
            'meta' => [
                'current_page' => $paginatedProducts->currentPage(),
                'last_page' => $paginatedProducts->lastPage(),
                'per_page' => $paginatedProducts->perPage(),
                'total' => $paginatedProducts->total(),
                'from' => $paginatedProducts->firstItem(),
                'to' => $paginatedProducts->lastItem(),
            ],
            'links' => $paginatedProducts->linkCollection()->toArray(),
        ];

        return Inertia::render('products/trashed', [
            'products' => $products,
            'categories' => $categories,
            'branches' => $branches,
            'filters' => $request->only(['search', 'category', 'branch']),
        ]);
    }

    /**
     * Restore the specified resource.
     */
    public function restore($id)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        abort_unless($user->can('products.restore'), 403, 'No tienes permisos para restaurar productos.');

        $product = Product::onlyTrashed()->findOrFail($id);
        abort_if($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id, 403);
        $product->restore();

        return redirect()->route('products.trashed')
            ->with('success', 'Producto restaurado exitosamente');
    }

    /**
     * Force delete the specified resource.
     */
    public function forceDelete($id)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        abort_unless($user->can('products.force_delete'), 403, 'No tienes permisos para eliminar productos permanentemente.');

        $product = Product::onlyTrashed()->findOrFail($id);
        abort_if($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id, 403);

        // Queued, not deleted: another product may share the file, and the
        // gallery rows go with the product (cascade) so their files are queued too.
        $this->blob->scheduleDelete([$product->image, ...$product->images()->pluck('image')->all()]);

        $product->forceDelete();

        return redirect()->route('products.trashed')
            ->with('success', 'Producto eliminado permanentemente');
    }

    /**
     * Update product stock.
     */
    public function updateStock(Request $request, Product $product)
    {
        abort_unless($request->user()->can('products.update_stock'), 403, 'No tienes permisos para ajustar el stock.');
        abort_if($request->user()->isRestrictedToOwnBranch() && $product->branch_id !== $request->user()->branch_id, 403);

        $request->validate([
            'stock' => 'required|integer|min:0',
            'operation' => 'required|in:set,add,subtract',
            'notes' => 'nullable|string|max:255',
        ]);

        DB::transaction(function () use ($product, $request) {
            $locked = Product::query()->lockForUpdate()->findOrFail($product->id);
            $previousStock = $locked->stock;

            if ($request->operation === 'subtract' && $request->stock > $previousStock) {
                throw ValidationException::withMessages(['stock' => StockMovement::notEnoughStockMessage((int) $request->stock, $previousStock)]);
            }

            $newStock = match ($request->operation) {
                'set' => $request->stock,
                'add' => $previousStock + $request->stock,
                'subtract' => $previousStock - $request->stock,
                default => $previousStock,
            };

            if ($held = $this->batches->withdrawalError($locked, $newStock)) {
                throw ValidationException::withMessages(['stock' => $held]);
            }

            $quantity = match ($request->operation) {
                'add' => $request->stock,
                'subtract' => $previousStock - $newStock,
                default => abs($newStock - $previousStock),
            };

            $locked->stock = $newStock;
            $locked->save();

            $this->stockMovements->record(
                product: $locked,
                type: match ($request->operation) {
                    'add' => 'ingreso',
                    'subtract' => 'out',
                    default => 'adjustment',
                },
                quantity: $quantity,
                previousStock: $previousStock,
                newStock: $newStock,
                branchId: $locked->branch_id,
                userId: Auth::id(),
                notes: $request->notes,
            );
        });

        return redirect()->back()
            ->with('success', 'Stock actualizado correctamente');
    }

    /**
     * Puts the same promotion on many products at once, or takes it off. The scope is either the ids
     * that were ticked or every product of the filter the list is showing (the list pages by 10, so
     * ticking 100 products one by one is not an option). Services priced at each sale never take one.
     */
    public function bulkDiscount(BulkProductDiscountRequest $request): RedirectResponse
    {
        $matching = $this->bulkMatchingIds($request);

        $eligible = Product::query()
            ->whereIn('id', $matching)
            ->whereNot(fn ($q) => $q->where('type', 'servicio')->where('variable_price', true))
            ->pluck('id');

        if ($eligible->isEmpty()) {
            throw ValidationException::withMessages(['scope' => 'No hay productos a los que aplicar el descuento.']);
        }

        $percent = round((float) $request->input('discount_percent', 0), 2);
        $clearing = $percent <= 0;

        DB::transaction(function () use ($eligible, $percent, $clearing, $request) {
            foreach ($eligible->chunk(500) as $chunk) {
                Product::query()->whereIn('id', $chunk)->update([
                    'discount_percent' => $clearing ? null : $percent,
                    'discount_ends_on' => $clearing ? null : $request->input('discount_ends_on'),
                ]);
            }
        });

        $count = $eligible->count();
        $skipped = $matching->count() - $count;
        $what = $count === 1 ? '1 producto' : "{$count} productos";
        $message = $clearing
            ? "Descuento quitado de {$what}"
            : 'Descuento de '.rtrim(rtrim(number_format($percent, 2, ',', '.'), '0'), ',')." % aplicado a {$what}";

        if ($skipped > 0) {
            $message .= ". {$skipped} ".($skipped === 1 ? 'servicio de precio variable no se tocó' : 'servicios de precio variable no se tocaron');
        }

        return back()->with('success', $message);
    }

    /**
     * Puts the same commission percentage on many products at once, or takes it off (optional commissions
     * module). Same scope as the bulk discount: the ticked products or every product of the filter shown.
     * It says how many of them carry tax, since a product with tax earns no commission whatever its percentage.
     */
    public function bulkCommission(BulkProductCommissionRequest $request): RedirectResponse
    {
        $matching = $this->bulkMatchingIds($request);

        if ($matching->isEmpty()) {
            throw ValidationException::withMessages(['scope' => 'No hay productos a los que ponerles la comisión.']);
        }

        $percent = round((float) $request->input('commission_percent', 0), 2);
        $clearing = $percent <= 0;

        DB::transaction(function () use ($matching, $percent, $clearing) {
            foreach ($matching->chunk(500) as $chunk) {
                Product::query()->whereIn('id', $chunk)->update(['commission_percent' => $clearing ? null : $percent]);
            }
        });

        $count = $matching->count();
        $what = $count === 1 ? '1 producto' : "{$count} productos";

        if ($clearing) {
            return back()->with('success', "Comisión quitada de {$what}");
        }

        $message = 'Comisión de '.rtrim(rtrim(number_format($percent, 2, ',', '.'), '0'), ',')." % puesta a {$what}";
        $withTax = Product::query()->whereIn('id', $matching)->where('tax', '>', 0)->count();

        if ($withTax > 0) {
            $message .= ". {$withTax} ".($withTax === 1 ? 'lleva IVA y no la generará' : 'llevan IVA y no la generarán').' hasta que les pongas «Sin IVA»';
        }

        return back()->with('success', $message);
    }

    /** Most products the bulk picker lists at once; a business with more refines the search or picks a category. */
    private const PICKER_LIMIT = 1000;

    /**
     * The products the bulk discount and commission dialogs let a person pick from: searched by name or code and
     * narrowed to a category, with what each one has now. It follows the same catalog rules as the list (a
     * branch-restricted user sees only their branch) and says when there were more than it shows.
     */
    public function picker(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
        ]);

        $query = Product::query();
        $this->applyCatalogFilters($query, new Request(array_filter($validated, fn ($value) => $value !== null && $value !== '')), $request->user());

        $products = $query
            ->with('category:id,name')
            ->orderBy('products.name')
            ->limit(self::PICKER_LIMIT + 1)
            ->get([
                'products.id', 'products.name', 'products.code', 'products.category_id', 'products.type', 'products.variable_price',
                'products.tax', 'products.status', 'products.discount_percent', 'products.discount_ends_on', 'products.commission_percent',
            ]);

        return response()->json([
            'products' => $products->take(self::PICKER_LIMIT)->values(),
            'truncated' => $products->count() > self::PICKER_LIMIT,
        ]);
    }

    /**
     * The ids a bulk action reaches: the ticked ones (a branch-restricted user may only tick their own) or
     * everything the catalog filter shows.
     *
     * @return Collection<int, int>
     */
    private function bulkMatchingIds(BulkProductDiscountRequest $request): Collection
    {
        $user = $request->user();

        $query = Product::query();
        if ($request->input('scope') === 'selected') {
            $ids = array_map('intval', $request->input('product_ids', []));
            $query->whereIn('products.id', $ids);

            if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
                abort_if(
                    Product::query()->whereIn('id', $ids)->where('branch_id', '!=', $user->branch_id)->exists(),
                    403,
                    'Solo puedes cambiar productos de tu sucursal.',
                );
            }
        } else {
            // A filter left empty is the same as no filter, as in a real list request.
            $filters = array_filter($request->input('filters', []), fn ($value) => $value !== null && $value !== '');
            $this->applyCatalogFilters($query, new Request($filters), $user);
        }

        return $query->pluck('products.id');
    }

    /**
     * Search products by name or code — JSON API for POS search.
     */
    public function search(Request $request): JsonResponse
    {
        $request->validate([
            'q' => 'nullable|string|max:100',
            'category_id' => ['nullable', 'integer', TenantExists::in('categories')],
            'type' => 'nullable|string|in:producto,servicio',
            'ids' => 'nullable|array|max:200',
            'ids.*' => 'integer',
        ]);

        $user = Auth::user();
        $q = $request->q ?? '';
        $ids = $request->input('ids') ?? [];

        $query = Product::where('status', true);

        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where(function ($matches) use ($q) {
                    foreach (WordSearch::words($q) as $word) {
                        $matches->where(fn ($group) => $this->orWhereWord($group, $word));
                    }
                });
                $this->presentations->orWhereBarcode($sub, $q);
            });
        }

        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }

        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // Ordering priority:
        //   1. Exact code match (barcode scan)
        //   2. Name starts with the search term
        //   3. Alphabetical
        $products = $query
            ->with(['category:id,name', 'branch:id,name'])
            ->when($this->drugInfo->enabled(), fn ($q) => $q->with('drugInfo:id,product_id,active_ingredients,concentration'))
            ->when($this->controls->enabled(), fn ($q) => $q->with(ControlledDrugService::RELATION))
            ->when($this->presentations->enabled(), fn ($query) => $query->with(PresentationService::COLUMNS)
                // A scanned box counts as an exact code match.
                ->orderByRaw('CASE WHEN exists (select 1 from product_presentations where product_presentations.product_id = products.id and product_presentations.barcode = ?) THEN 0 ELSE 1 END', [$q]))
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$q])
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 ELSE 1 END', [$q.'%'])
            ->orderBy('name')
            ->limit(max(50, count($ids)))
            ->get(['id', 'name', 'code', 'sale_price', 'stock', 'reserved_stock', 'image', 'tax', 'category_id', 'branch_id', 'type', 'variable_price', 'discount_percent', 'discount_ends_on'])
            ->each->withSalePromotion();

        if ($this->expiry->enabled() || $this->batches->blocksExpired()) {
            $this->attachExpiry($products);
        }

        $products->each(function (Product $product): void {
            $product->setAttribute('available_stock', $product->isService() ? null : BatchLedger::netOfReserved(
                (int) ($product->expiry['sellable_stock'] ?? $product->stock),
                $product,
            ));
            $product->setAttribute('held_stock', $product->heldByCredits());
            $product->makeHidden('reserved_stock');
        });

        if ($this->presentations->enabled()) {
            foreach ($products as $product) {
                // The POS adds a scanned box as its units.
                $scanned = $this->presentations->scanned($product, $q);
                $product->setAttribute('scanned_presentation', $scanned?->only(['id', 'name', 'units']));
            }
        }

        return response()->json($products);
    }

    /**
     * Adds "the word is in the name, the code or the active ingredient" to a product search group.
     *
     * @param  Builder<Product>  $query
     */
    private function orWhereWord(Builder $query, string $word): void
    {
        WordSearch::orContains($query, 'code', $word);

        foreach ([$word, ...$this->drugInfo->synonyms($word)] as $name) {
            WordSearch::orContains($query, 'name', $name);
            $this->drugInfo->orWhereIngredient($query, $name);
        }
    }

    /**
     * Genera un código de producto único de 8 dígitos por defecto
     */
    public function generateCode(Request $request)
    {
        // No es necesario el nombre, pero se valida por compatibilidad
        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $maxAttempts = 20; // Aumentamos los intentos para mayor seguridad
        do {
            // Generar un número aleatorio de 8 dígitos
            $code = str_pad((string) rand(10000000, 99999999), 8, '0', STR_PAD_LEFT);
            $exists = Product::where('code', $code)->exists();
            $maxAttempts--;
        } while ($exists && $maxAttempts > 0);

        if ($maxAttempts <= 0) {
            return response()->json(['error' => 'No se pudo generar un código único de 8 dígitos.'], 500);
        }

        return response()->json(['code' => $code]);
    }

    /**
     * The product's lots with stock left, in the order they are sold from,
     * plus the units not under any lot (optional "batches" module).
     *
     * @return array{items: list<array{id: int, batch_number: string, expires_at: string|null, quantity_received: int, quantity_remaining: int, supplier: string|null, received_at: string}>, unassigned: int}
     */
    private function lotsOf(Product $product): array
    {
        $traffic = [];
        if ($this->expiry->enabled()) {
            foreach ($this->expiryReport->rows(Auth::user(), ['product' => $product->id]) as $row) {
                $traffic[$row['id']] = collect($row)->only(['band', 'days', 'unsold', 'return_deadline', 'action', 'weekly_pace'])->all();
            }
        }

        return [
            'items' => $this->batches->lotsInOrder($product, lock: false)
                ->load('supplier:id,name')
                ->map(fn (\App\Models\ProductBatch $lot) => [
                    'id' => $lot->id,
                    'batch_number' => $lot->batch_number,
                    'expires_at' => $lot->expires_at?->toDateString(),
                    'quantity_received' => $lot->quantity_received,
                    'quantity_remaining' => $lot->quantity_remaining,
                    'supplier' => $lot->supplier?->name,
                    'received_at' => $lot->received_at->toIso8601String(),
                    ...($traffic[$lot->id] ?? []),
                ])->values()->all(),
            'unassigned' => $this->batches->unassigned($product),
        ];
    }

    /**
     * Adds the expiry traffic light to each product of a list (optional
     * "batches" module, option "expiry_alerts"), in one query.
     *
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    private function attachExpiry(\Illuminate\Support\Collection $products): void
    {
        $badges = $this->expiryReport->badges(
            $products->pluck('id')->all(),
            fefo: app(\App\Tenancy\TenantManager::class)->hasFeature('batches.fefo'),
            skipExpired: $this->batches->blocksExpired(),
            stocks: $products->pluck('stock', 'id')->map(fn ($stock) => (int) $stock)->all(),
        );
        // With only "block_expired" on, the list still needs the sellable
        // units (POS cap) but must not show the traffic light itself.
        $showLight = $this->expiry->enabled();

        $products->each(function (Product $product) use ($badges, $showLight) {
            $badge = $badges[$product->id] ?? null;
            if ($badge !== null && ! $showLight) {
                $badge = [...$badge, 'band' => ExpiryTrafficLight::NONE, 'days' => null, 'next_batch' => null, 'next_band' => null, 'next_days' => null];
            }

            $product->setAttribute('expiry', $badge === null ? null : [
                ...$badge,
                'sellable_stock' => $this->batches->blocksExpired() ? max(0, $product->stock - $badge['expired_units']) : $product->stock,
            ]);
        });
    }

    /**
     * How the product is treated for IVA on an electronic invoice is a field of the optional "einvoicing" module:
     * without it the request cannot set it, and a product that carries IVA has no choice to make.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withVatTreatment(array $validated): array
    {
        if (! app(ElectronicInvoiceService::class)->enabled()) {
            unset($validated['vat_treatment']);

            return $validated;
        }

        if ((float) ($validated['tax'] ?? 0) > 0) {
            $validated['vat_treatment'] = null;
        }

        return $validated;
    }
}
