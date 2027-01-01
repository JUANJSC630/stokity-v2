<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Rules\TenantExists;
use App\Services\Batches\BatchLedger;
use App\Services\Batches\LotIntake;
use App\Services\PresentationService;
use App\Services\StockMovementService;
use App\Support\PriceLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StockMovementController extends Controller
{
    public function __construct(
        private StockMovementService $stockMovements,
        private LotIntake $lotIntake,
        private PresentationService $presentations,
        private BatchLedger $ledger,
    ) {}

    /**
     * Display a listing of stock movements.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();

        $query = StockMovement::with(['product' => fn ($q) => $q->withTrashed(), 'user', 'branch']);

        // Filtrar por sucursal si el usuario no es administrador
        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        } elseif ($request->filled('branch') && ! $user->isRestrictedToOwnBranch()) {
            $query->where('branch_id', $request->branch);
        }

        // Filtrar por producto
        if ($request->filled('product')) {
            $query->where('product_id', $request->product);
        }

        // Filtrar por tipo de movimiento
        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        // Filtrar por rango de fechas
        if ($request->filled('start_date')) {
            $query->whereDate('movement_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('movement_date', '<=', $request->end_date);
        }

        // Búsqueda por referencia o notas
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('product', function ($productQuery) use ($search) {
                        $productQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        $movements = $query->orderBy('movement_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(15)
            ->withQueryString();

        $branches = ! $user->isRestrictedToOwnBranch() ? Branch::where('status', true)->get() : collect();
        $products = Product::where('status', true)->get();

        return Inertia::render('stock-movements/index', [
            'movements' => $movements,
            'branches' => $branches,
            'products' => $products,
            'filters' => $request->only(['search', 'type', 'branch', 'product', 'start_date', 'end_date']),
        ]);
    }

    /**
     * Show the form for creating a new stock movement.
     */
    public function create(Request $request): Response
    {
        $user = Auth::user();

        // Si se proporciona un producto específico
        $selectedProduct = null;
        if ($request->filled('product_id')) {
            $selectedProduct = Product::with(['category', 'branch'])
                ->when($this->presentations->enabled(), fn ($q) => $q->with(PresentationService::COLUMNS))
                ->find($request->product_id);
        }

        $branches = ! $user->isRestrictedToOwnBranch()
            ? Branch::where('status', true)->get()
            : Branch::where('id', $user->branch_id)->get();

        return Inertia::render('stock-movements/create', [
            'branches' => $branches,
            'selectedProduct' => $selectedProduct,
            'userBranchId' => $user->branch_id,
            'selectedType' => $request->input('type', 'ingreso'),
            'now' => now()->format('Y-m-d\TH:i'),
            'lotExpiryRequired' => $this->lotIntake->expiryRequired(),
            'suppliers' => Supplier::when($user->isRestrictedToOwnBranch() && $user->branch_id, fn ($q) => $q->where('branch_id', $user->branch_id))
                ->where('status', true)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    /**
     * Store a newly created stock movement.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'product_id' => ['required', TenantExists::in('products')],
            'type' => 'required|in:ingreso,out,adjustment,write_off,supplier_return',
            'quantity' => [
                'required', 'integer',
                $request->input('type') === 'adjustment' ? 'min:0' : 'min:1',
            ],
            'unit_cost' => 'nullable|numeric|min:0|'.PriceLimit::rule(),
            'supplier_id' => ['nullable', TenantExists::in('suppliers')],
            'reference' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'movement_date' => 'required|date',
        ], [
            'unit_cost.max' => PriceLimit::message('El costo unitario'),
        ]);
        $isIncoming = $request->input('type') === 'ingreso';
        $productType = Product::query()->whereKey($request->input('product_id'))->value('type');
        $recordsLot = $isIncoming && $this->lotIntake->recordsOpeningLot($productType, $request->input('quantity'));
        $request->validate($isIncoming ? $this->lotIntake->rules($request, $recordsLot) : [], [], $this->lotIntake->attributes());
        $this->convertPresentation($request);

        $user = Auth::user();
        $product = Product::findOrFail($request->product_id);

        // Verificar permisos de sucursal. Nota de comportamiento: antes de
        // este cleanup, esta línea usaba `! isAdmin() && ! isManager()`, lo
        // que dejaba a Encargado crear movimientos para CUALQUIER sucursal
        // — inconsistente con index() de este mismo controller, que ya
        // restringe a Encargado a su propia sucursal. isRestrictedToOwnBranch()
        // ahora trata Encargado igual en todo el controller (y en el resto
        // de la app), corrigiendo esa inconsistencia.
        if ($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id) {
            return redirect()->back()->with('error', 'No tienes permisos para modificar este producto.');
        }

        // Verificar que el proveedor pertenezca a la misma sucursal del producto
        if ($request->supplier_id) {
            $supplier = Supplier::find($request->supplier_id);
            if ($supplier && $supplier->branch_id !== $product->branch_id) {
                return redirect()->back()->withErrors(['supplier_id' => 'El proveedor no pertenece a la misma sucursal del producto.']);
            }
        }

        $lot = $isIncoming ? $this->lotIntake->receipt($request, $product) : null;

        DB::transaction(function () use ($request, $user, $product, $lot) {
            // Re-read with row lock to prevent race conditions with concurrent sales
            $locked = Product::lockForUpdate()->findOrFail($product->id);
            $previousStock = $locked->stock;
            $quantity = (int) $request->quantity;

            if (in_array($request->type, ['out', 'write_off', 'supplier_return'], true) && $quantity > $previousStock) {
                throw ValidationException::withMessages(['quantity' => StockMovement::notEnoughStockMessage($quantity, $previousStock)]);
            }

            $newStock = match ($request->type) {
                'ingreso' => $previousStock + $quantity,
                'out', 'write_off', 'supplier_return' => $previousStock - $quantity,
                'adjustment' => $quantity,
                default => $previousStock,
            };

            if ($held = $this->ledger->withdrawalError($locked, $newStock)) {
                throw ValidationException::withMessages(['quantity' => $held]);
            }

            $supplierId = $request->supplier_id ? (int) $request->supplier_id : null;

            $this->stockMovements->record(
                product: $locked,
                type: $request->type,
                quantity: abs($newStock - $previousStock),
                previousStock: $previousStock,
                newStock: $newStock,
                branchId: $locked->branch_id,
                userId: $user->id,
                reference: $request->reference,
                notes: $request->notes,
                supplierId: $supplierId,
                unitCost: $request->unit_cost !== null ? (float) $request->unit_cost : null,
                movementDate: $request->movement_date,
                batch: $lot,
            );

            // Auto-vincular producto al proveedor en el pivot cuando es una compra o entrada con proveedor
            if ($supplierId && $request->type === 'ingreso') {
                $pivotPrice = $request->unit_cost !== null ? (float) $request->unit_cost : null;

                if (! $locked->suppliers()->where('supplier_id', $supplierId)->exists()) {
                    $locked->suppliers()->attach($supplierId, [
                        'purchase_price' => $pivotPrice,
                        'supplier_code' => null,
                        'is_default' => false,
                    ]);
                } elseif ($pivotPrice !== null) {
                    // Actualizar precio en pivot si el proveedor ya estaba vinculado
                    $locked->suppliers()->updateExistingPivot($supplierId, [
                        'purchase_price' => $pivotPrice,
                    ]);
                }
            }

            // Actualizar precio de compra del producto si se registra un ingreso con costo explícito
            $productUpdates = ['stock' => $newStock];
            if ($request->type === 'ingreso' && $request->unit_cost !== null) {
                $productUpdates['purchase_price'] = (float) $request->unit_cost;
            }

            $locked->update($productUpdates);
        });

        // Redirect back to product if the movement came from a product page
        if ($request->has('from_product') && $request->from_product) {
            return redirect()->route('products.show', $product->id)
                ->with('success', 'Movimiento de stock registrado exitosamente');
        }

        return redirect()->route('stock-movements.index')
            ->with('success', 'Movimiento de stock registrado exitosamente');
    }

    /**
     * Display the specified stock movement.
     */
    public function show(StockMovement $stockMovement, BatchLedger $batches): Response
    {
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $stockMovement->branch_id !== $user->branch_id, 404);

        $showLots = $batches->enabled();

        $stockMovement->load([
            'product' => fn ($query) => $query->withTrashed(),
            'user' => fn ($query) => $query->withTrashed(),
            'branch' => fn ($query) => $query->withTrashed(),
            'supplier' => fn ($query) => $query->withTrashed(),
        ]);

        if ($showLots) {
            $stockMovement->load('batchMovements.batch');
        }

        return Inertia::render('stock-movements/show', [
            'movement' => [
                ...$stockMovement->only([
                    'id', 'type', 'quantity', 'previous_stock', 'new_stock',
                    'reference', 'notes', 'movement_date', 'created_at',
                ]),
                'product' => $stockMovement->product?->only(['id', 'name', 'code', 'deleted_at']),
                'user' => $stockMovement->user?->only(['id', 'name']),
                'branch' => $stockMovement->branch?->only(['id', 'name']),
                'supplier' => $stockMovement->supplier?->only(['id', 'name']),
                'cost' => $user->can('products.view_purchase_price') ? $this->costOf($stockMovement) : null,
                'lots' => $showLots
                    ? $stockMovement->batchMovements->map(fn ($lotMovement) => [
                        'id' => $lotMovement->id,
                        'batch_number' => $lotMovement->batch?->batch_number,
                        'expires_at' => $lotMovement->batch?->expires_at?->toDateString(),
                        'quantity' => $lotMovement->quantity,
                    ])->values()
                    : null,
            ],
        ]);
    }

    /**
     * The recorded unit cost and, only where the quantity is a change of stock
     * (goods received), what that came to. For an adjustment the quantity is the
     * new total, so a total would be meaningless.
     *
     * @return array{unit_cost: string|null, total: string|null}
     */
    private function costOf(StockMovement $movement): array
    {
        $unitCost = $movement->unit_cost;

        return [
            'unit_cost' => $unitCost,
            'total' => $unitCost !== null && $movement->type === 'ingreso' ? $this->multiplyExactly($unitCost, $movement->quantity) : null,
        ];
    }

    /**
     * A two-decimal amount times a whole number, in integer cents so no float
     * rounding can creep in.
     */
    private function multiplyExactly(string $amount, int $times): string
    {
        $cents = (int) round((float) $amount * 100) * $times;
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($cents, 100), $cents % 100);
    }

    /**
     * Get stock movements for a specific product.
     */
    public function productMovements(Request $request, Product $product): Response
    {
        $user = Auth::user();

        abort_if($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id, 403);

        $product->load(['category', 'branch']);

        $movements = $product->stockMovements()
            ->with(['user', 'branch', 'supplier'])
            ->orderBy('movement_date', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('stock-movements/product-movements', [
            'product' => $product,
            'movements' => $movements,
        ]);
    }

    /**
     * Goods received in a presentation (optional "presentations" module):
     * turns "3 × Caja x30 at 45.000" into 90 units at 1.500 each before the
     * usual logic, which only knows units. Nothing happens while the module
     * is off or for any other movement type.
     */
    private function convertPresentation(Request $request): void
    {
        if (! $this->presentations->enabled() || $request->input('type') !== 'ingreso' || ! $request->filled('presentation_id')) {
            return;
        }

        $request->validate([
            'presentation_id' => [
                'integer',
                TenantExists::in('product_presentations')->where('product_id', (int) $request->input('product_id')),
            ],
        ], ['presentation_id.exists' => 'Esa presentación no es de este producto.'], ['presentation_id' => 'presentación']);

        $presentation = ProductPresentation::findOrFail((int) $request->input('presentation_id'));
        $count = (int) $request->input('quantity');

        $request->merge([
            'quantity' => $count * $presentation->units,
            'unit_cost' => $request->filled('unit_cost') ? round((float) $request->input('unit_cost') / $presentation->units, 2) : null,
            'notes' => implode('. ', array_filter(["{$count} × {$presentation->name}", trim((string) $request->input('notes'))])),
        ]);
    }
}
