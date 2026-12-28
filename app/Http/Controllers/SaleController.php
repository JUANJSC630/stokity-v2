<?php

namespace App\Http\Controllers;

use App\Models\BatchMovement;
use App\Models\Branch;
use App\Models\BusinessSetting;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\ElectronicDocument;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleAuditLog;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use App\Models\User;
use App\Rules\TenantExists;
use App\Services\Batches\BatchIntent;
use App\Services\Batches\BatchLedger;
use App\Services\ControlledDispensingService;
use App\Services\ControlledDrugService;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Services\SalePricingService;
use App\Services\SaleRefunds;
use App\Services\StockMovementService;
use App\Support\DiscountCap;
use App\Support\LockedTransaction;
use App\Support\PriceLimit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SaleController extends Controller
{
    public function __construct(
        private StockMovementService $stockMovements,
        private SalePricingService $pricing,
        private BatchLedger $batches,
        private ControlledDispensingService $dispensings,
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = Sale::query()->whereNull('wholesale_sale_id');

        $query->with(['branch', 'client', 'seller']);

        // Filtrar por sucursal del usuario si no es administrador
        $user = Auth::user();
        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $query->where('sales.branch_id', $user->branch_id);
        }

        // Búsqueda eficiente usando join
        if ($request->search) {
            $search = $request->search;
            $query->leftJoin('clients', 'sales.client_id', '=', 'clients.id')
                ->leftJoin('users as sellers', 'sales.seller_id', '=', 'sellers.id')
                ->where(function ($q) use ($search) {
                    $q->where('sales.code', 'like', "%{$search}%")
                        ->orWhere('clients.name', 'like', "%{$search}%")
                        ->orWhere('sellers.name', 'like', "%{$search}%");
                })
                ->select('sales.*');
        }

        if ($request->status) {
            $query->where('sales.status', $request->status);
        }
        if ($request->date_from) {
            $query->whereDate('sales.date', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('sales.date', '<=', $request->date_to);
        }

        // Money given back on its returns, to show what the sale is worth now.
        $query->addSelect(['returned_total' => SaleRefunds::returnedTotalSubquery()]);

        $sales = $query->orderBy('sales.created_at', 'desc')
            ->paginate(10)
            ->withQueryString();

        return Inertia::render('sales/index', [
            'sales' => $sales,
            'filters' => $request->only(['search', 'status', 'date_from', 'date_to']),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $user = Auth::user();

        // Solo mostrar sucursales disponibles según el rol
        $branches = ! $user->isRestrictedToOwnBranch()
            ? Branch::where('status', true)->get()
            : Branch::where('id', $user->branch_id)->get();

        $clients = Client::orderBy('name')->get();
        $sellers = User::whereIn('role', ['administrador', 'encargado', 'vendedor'])->orderBy('name')->get();

        return Inertia::render('sales/create', [
            'branches' => $branches,
            'clients' => $clients,
            'sellers' => $sellers,
            'discountCap' => DiscountCap::percentFor($user),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $isPending = $request->input('status') === 'pending';

        // Validar sesión de caja si está habilitado (solo para ventas completadas)
        if (! $isPending) {
            $settings = BusinessSetting::getSettings();
            $openSession = CashSession::getOpenForUser(Auth::id(), (int) $request->branch_id);
            if (! $openSession && $settings->require_cash_session) {
                return back()->withErrors(['session' => 'Debes abrir la caja antes de registrar una venta.']);
            }
        }

        // Obtener códigos de métodos de pago activos para validación
        $activePaymentMethods = PaymentMethod::where('is_active', true)->pluck('code')->toArray();

        $validated = $request->validate([
            'branch_id' => ['required', TenantExists::in('branches')],
            'client_id' => ['required', TenantExists::in('clients')],
            'seller_id' => ['nullable', TenantExists::in('users')],
            'net' => 'required|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'amount_paid' => $isPending ? 'nullable|numeric|min:0' : 'required|numeric|min:0',
            'change_amount' => $isPending ? 'nullable|numeric' : 'required|numeric',
            'payment_method' => $isPending ? 'nullable|string' : 'required|string|in:'.implode(',', $activePaymentMethods),
            'status' => 'required|string|in:completed,pending,cancelled',
            'discount_type' => 'required|string|in:none,percentage,fixed',
            'discount_value' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'products' => 'required|array|min:1',
            'products.*.id' => ['required', 'distinct', TenantExists::in('products')],
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.price' => 'required|numeric|min:0|'.PriceLimit::rule(),
            'products.*.subtotal' => 'required|numeric|min:0',
        ], [
            'payment_method.in' => 'El método de pago seleccionado no es válido. Por favor, selecciona un método de pago válido.',
            'products.*.price.max' => PriceLimit::message('El precio'),
            'products.*.quantity.integer' => 'La cantidad debe ser un número entero, sin decimales.',
            'products.*.quantity.min' => 'La cantidad mínima es 1.',
        ]);

        $user = Auth::user();
        $priced = $this->pricing->priceLines($user, $validated['products']);
        $this->pricing->throwIfAny([
            ...$priced['errors'],
            ...($priced['errors'] === [] ? $this->pricing->totalLimitErrors($priced) : []),
            ...$this->pricing->discountErrors($user, $priced, $validated['discount_type'], (float) $validated['discount_value'], clientId: (int) $validated['client_id']),
        ]);
        $validated['seller_id'] = $this->sellerFor($user, $validated['seller_id'] ?? null);
        $validated['date'] = now();
        $validated['products'] = $priced['lines'];
        $prescription = $isPending ? null : $this->dispensings->prescriptionFor($request, array_column($validated['products'], 'id'), (int) $validated['client_id']);

        // Verificar stock disponible
        $stockErrors = $this->stockErrors($validated['products']);
        if ($stockErrors !== []) {
            return back()->withErrors($stockErrors)->withInput();
        }

        $validated = [...$validated, ...$this->pricing->totals($validated['products'], $validated['discount_type'], (float) $validated['discount_value'])];

        // Generate unique sale code: timestamp + random (with retry on collision)
        do {
            $code = now()->format('YmdHis').rand(1000, 9999);
        } while (Sale::withTrashed()->where('code', $code)->exists());
        $validated['code'] = $code;

        // For pending sales, replace null payment fields with safe defaults
        if ($isPending) {
            $validated['payment_method'] = $validated['payment_method'] ?? '';
            $validated['amount_paid'] = $validated['amount_paid'] ?? 0;
            $validated['change_amount'] = $validated['change_amount'] ?? 0;
            $validated['quoted_by_user_id'] = $user->id;
        } else {
            $validated = [...$validated, ...$this->pricing->settlePayment($validated['payment_method'], (float) $validated['amount_paid'], $validated['total'])];
        }

        // Attach open cash session if available
        if (! $isPending) {
            $openSession = $openSession ?? CashSession::getOpenForUser(Auth::id(), (int) $validated['branch_id']);
            $validated['session_id'] = $openSession?->id;
        }

        $products = $validated['products'];
        unset($validated['products']);

        // Snapshot de precios de costo al momento de la venta (1 query).
        // Permite calcular COGS histórico correctamente aunque el precio cambie después.
        $purchasePrices = Product::whereIn('id', collect($products)->pluck('id'))
            ->pluck('purchase_price', 'id');

        $saleId = null;
        $saleCode = null;
        try {
            LockedTransaction::run(function () use ($validated, $products, $isPending, $purchasePrices, $user, $prescription, &$saleId, &$saleCode) {
                if (! $isPending) {
                    Product::lockInOrder(array_column($products, 'id'));
                }

                $sale = Sale::create($validated);
                $saleId = $sale->id;
                $saleCode = $sale->code;

                foreach ($products as $prod) {
                    $sale->saleProducts()->create([
                        'product_id' => $prod['id'],
                        'quantity' => $prod['quantity'],
                        'price' => $prod['price'],
                        'list_price' => $prod['list_price'],
                        'purchase_price_snapshot' => $purchasePrices->get($prod['id']),
                        'subtotal' => $prod['subtotal'],
                    ]);

                    // Solo descontar stock en ventas completadas (no aplica a servicios)
                    if (! $isPending) {
                        // lockForUpdate() acquires a row-level DB lock, preventing
                        // concurrent transactions from reading or modifying this
                        // product's stock until this transaction commits or rolls back.
                        $product = Product::lockForUpdate()->find($prod['id']);
                        if ($product && ! $product->isService()) {
                            // Re-check stock inside the lock — the pre-check above
                            // can be stale if another transaction ran concurrently.
                            if ($product->availableStock() < $prod['quantity']) {
                                throw new \RuntimeException($product->insufficientStockMessage($product->availableStock()));
                            }

                            $previousStock = $product->stock;
                            $product->stock -= $prod['quantity'];
                            $product->save();

                            $this->stockMovements->record(
                                product: $product,
                                type: 'out',
                                quantity: $prod['quantity'],
                                previousStock: $previousStock,
                                newStock: $product->stock,
                                branchId: $sale->branch_id,
                                userId: Auth::id(),
                                reference: $sale->code,
                                notes: "Venta #{$sale->code}",
                                batch: BatchIntent::sale($sale->id),
                            );
                        }
                    }
                }

                if (! $isPending) {
                    $this->dispensings->record($sale, $prescription, $user);
                }
            });
        } catch (\RuntimeException $e) {
            return back()->withErrors(['stock' => $e->getMessage()])->withInput();
        }

        // Si la venta viene del POS, redirigir al POS
        if ($request->input('source') === 'pos') {
            if ($isPending) {
                return redirect()->route('pos.index')
                    ->with('success', 'Cotización guardada exitosamente.');
            }

            return redirect()->route('pos.index')
                ->with('last_sale_id', $saleId)
                ->with('last_sale_code', $saleCode)
                ->with('success', 'Venta registrada exitosamente.');
        }

        return redirect()->route(Auth::user()->can('sales.view') ? 'sales.index' : 'sales.create')->with('success', 'Venta creada exitosamente.');
    }

    /**
     * Return pending sales for the current user's branch (JSON).
     */
    public function pendingForBranch(Request $request)
    {
        $user = Auth::user();

        $query = Sale::with(['client:id,name', 'seller:id,name', 'quotedBy:id,name', 'saleProducts.product:id,name,tax,stock,image'])
            ->where('status', 'pending');

        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        }

        $showsControl = app(ControlledDrugService::class)->enabled();
        if ($showsControl) {
            $query->with('saleProducts.product.'.ControlledDrugService::RELATION);
        }

        $sales = $query->orderBy('created_at', 'desc')->get()
            ->map(fn ($sale) => [ // @phpstan-ignore return.type, argument.type
                'id' => $sale->id,
                'code' => $sale->code,
                'client_id' => $sale->client_id,
                'client_name' => $sale->client?->name ?? 'Consumidor Final',
                'created_by' => $sale->quoteAuthor()?->name,
                'is_own' => $sale->isQuoteOf($user),
                'can_delete' => $this->canDeleteQuote($user, $sale),
                'discount_type' => $sale->discount_type,
                'discount_value' => $sale->discount_value,
                'product_count' => $sale->saleProducts->count(),
                'net' => $sale->net,
                'total' => $sale->total,
                'notes' => $sale->notes,
                'created_at' => $sale->created_at,
                'products' => $sale->saleProducts->map(fn ($sp) => [
                    'product_id' => $sp->product_id,
                    'product_name' => $sp->product?->name,
                    'quantity' => $sp->quantity,
                    'price' => $sp->price,
                    'subtotal' => $sp->subtotal,
                    'tax' => $sp->product?->tax ?? 0,
                    'stock' => $sp->product?->stock,
                    'image_url' => $sp->product?->image_url ?? null,
                    ...($showsControl ? ['control' => $sp->product?->control] : []),
                ]),
            ]);

        return response()->json($sales);
    }

    /**
     * Complete a pending sale (charge it).
     */
    public function completePending(Request $request, Sale $sale)
    {
        $user = Auth::user();
        if ($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id) {
            abort(403, 'No tienes acceso a esta cotización.');
        }

        if ($sale->status !== 'pending') {
            return $this->quoteAlreadyProcessed($sale);
        }

        $activePaymentMethods = PaymentMethod::where('is_active', true)->pluck('code')->toArray();

        $validated = $request->validate([
            'client_id' => ['sometimes', TenantExists::in('clients')],
            'payment_method' => 'required|string|in:'.implode(',', $activePaymentMethods),
            'amount_paid' => 'required|numeric|min:0',
            'change_amount' => 'required|numeric',
            'net' => 'required|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'discount_type' => 'nullable|string|in:none,percentage,fixed',
            'discount_value' => 'nullable|numeric|min:0',
            'products' => 'required|array|min:1',
            'products.*.id' => ['required', 'distinct', TenantExists::in('products')],
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.price' => 'required|numeric|min:0|'.PriceLimit::rule(),
            'products.*.subtotal' => 'required|numeric|min:0',
        ], [
            'payment_method.in' => 'El método de pago seleccionado no es válido.',
            'products.*.price.max' => PriceLimit::message('El precio'),
            'products.*.quantity.integer' => 'La cantidad debe ser un número entero, sin decimales.',
            'products.*.quantity.min' => 'La cantidad mínima es 1.',
        ]);

        $priced = $this->pricing->priceLines(
            $user,
            $validated['products'],
            $sale->saleProducts()->pluck('price', 'product_id')->map(fn ($price) => (float) $price)->all(),
        );
        $this->pricing->throwIfAny([
            ...$priced['errors'],
            ...($priced['errors'] === [] ? $this->pricing->totalLimitErrors($priced) : []),
            ...$this->pricing->discountErrors($user, $priced, $validated['discount_type'] ?? 'none', (float) ($validated['discount_value'] ?? 0), $sale, (int) ($validated['client_id'] ?? $sale->client_id)),
        ]);
        $products = $priced['lines'];
        // A quote may be for Consumidor Final; a controlled product goes to whoever receives it, chosen when charging.
        $clientId = (int) ($validated['client_id'] ?? $sale->client_id);
        $prescription = $this->dispensings->prescriptionFor($request, array_column($products, 'id'), $clientId);

        $purchasePrices = Product::whereIn('id', collect($products)->pluck('id'))
            ->pluck('purchase_price', 'id');

        // Validar sesión de caja si está habilitado
        $settings = BusinessSetting::getSettings();
        $openSession = CashSession::getOpenForUser(Auth::id(), $sale->branch_id);
        if (! $openSession && $settings->require_cash_session) {
            return back()->withErrors(['session' => 'Debes abrir la caja antes de registrar una venta.']);
        }

        $stockErrors = $this->stockErrors($products);
        if ($stockErrors !== []) {
            return back()->withErrors($stockErrors);
        }

        // Recalculate discount, tax and total server-side (prevent frontend manipulation)
        $discountType = $validated['discount_type'] ?? 'none';
        $discountValue = (float) ($validated['discount_value'] ?? 0);
        $totals = $this->pricing->totals($products, $discountType, $discountValue);
        $payment = $this->pricing->settlePayment($validated['payment_method'], (float) $validated['amount_paid'], $totals['total']);

        try {
            $wasCompleted = LockedTransaction::run(function () use ($sale, $user, $clientId, $prescription, $validated, $payment, $products, $purchasePrices, $openSession, $totals, $discountType, $discountValue): bool {
                $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);

                if ($sale->status !== 'pending') {
                    return false;
                }

                $sale->update([
                    // Whoever charges makes the sale; the quote keeps who wrote it.
                    'quoted_by_user_id' => $sale->quoted_by_user_id ?? $sale->seller_id,
                    'seller_id' => $user->id,
                    ...($prescription !== null ? ['client_id' => $clientId] : []),
                    'payment_method' => $validated['payment_method'],
                    ...$payment,
                    ...$totals,
                    'discount_type' => $discountType,
                    'discount_value' => $discountValue,
                    'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $sale->notes,
                    'status' => 'completed',
                    'date' => now()->setTimezone('America/Bogota')->format('Y-m-d H:i'),
                    'session_id' => $openSession?->id,
                ]);

                Product::lockInOrder(array_column($products, 'id'));

                // Replace products with current cart
                $sale->saleProducts()->delete();
                foreach ($products as $prod) {
                    $sale->saleProducts()->create([
                        'product_id' => $prod['id'],
                        'quantity' => $prod['quantity'],
                        'price' => $prod['price'],
                        'list_price' => $prod['list_price'],
                        'purchase_price_snapshot' => $purchasePrices->get($prod['id']),
                        'subtotal' => $prod['subtotal'],
                    ]);

                    $product = Product::lockForUpdate()->find($prod['id']);
                    if ($product && ! $product->isService()) {
                        if ($product->availableStock() < $prod['quantity']) {
                            throw new \RuntimeException($product->insufficientStockMessage($product->availableStock()));
                        }

                        $previousStock = $product->stock;
                        $product->stock -= $prod['quantity'];
                        $product->save();

                        $this->stockMovements->record(
                            product: $product,
                            type: 'out',
                            quantity: $prod['quantity'],
                            previousStock: $previousStock,
                            newStock: $product->stock,
                            branchId: $sale->branch_id,
                            userId: Auth::id(),
                            reference: $sale->code,
                            notes: "Venta #{$sale->code}",
                            batch: BatchIntent::sale($sale->id),
                        );
                    }
                }

                $this->dispensings->record($sale, $prescription, $user);

                return true;
            });
        } catch (\RuntimeException $e) {
            return back()->withErrors(['stock' => $e->getMessage()]);
        }

        if (! $wasCompleted) {
            return $this->quoteAlreadyProcessed($sale->refresh());
        }

        return redirect()->route('pos.index')
            ->with('last_sale_id', $sale->id)
            ->with('last_sale_code', $sale->code)
            ->with('success', 'Venta completada exitosamente.');
    }

    /**
     * Update products of an existing pending sale (quote).
     */
    public function updatePending(Request $request, Sale $sale)
    {
        $user = Auth::user();
        if ($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id) {
            abort(403, 'No tienes acceso a esta cotización.');
        }

        if ($sale->status !== 'pending') {
            return $this->quoteAlreadyProcessed($sale);
        }

        $validated = $request->validate([
            'net' => 'required|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'discount_type' => 'nullable|string|in:none,percentage,fixed',
            'discount_value' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'products' => 'required|array|min:1',
            'products.*.id' => ['required', 'distinct', TenantExists::in('products')],
            'products.*.quantity' => 'required|integer|min:1',
            'products.*.price' => 'required|numeric|min:0|'.PriceLimit::rule(),
            'products.*.subtotal' => 'required|numeric|min:0',
        ], [
            'products.*.price.max' => PriceLimit::message('El precio'),
            'products.*.quantity.integer' => 'La cantidad debe ser un número entero, sin decimales.',
            'products.*.quantity.min' => 'La cantidad mínima es 1.',
        ]);

        $discountType = $validated['discount_type'] ?? 'none';
        $discountValue = (float) ($validated['discount_value'] ?? 0);

        $priced = $this->pricing->priceLines(
            $user,
            $validated['products'],
            $sale->saleProducts()->pluck('price', 'product_id')->map(fn ($price) => (float) $price)->all(),
        );
        $this->pricing->throwIfAny([
            ...$priced['errors'],
            ...($priced['errors'] === [] ? $this->pricing->totalLimitErrors($priced) : []),
            ...$this->pricing->discountErrors($user, $priced, $discountType, $discountValue, $sale, (int) $sale->client_id),
        ]);

        $totals = $this->pricing->totals($priced['lines'], $discountType, $discountValue);

        $purchasePrices = Product::whereIn('id', collect($priced['lines'])->pluck('id'))
            ->pluck('purchase_price', 'id');

        $wasUpdated = DB::transaction(function () use ($sale, $validated, $priced, $purchasePrices, $discountType, $discountValue, $totals): bool {
            // Someone may have charged it meanwhile: its lines are then those of a sale and must not change.
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($sale->status !== 'pending') {
                return false;
            }

            $sale->update([
                ...$totals,
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $sale->notes,
            ]);

            // Replace products
            $sale->saleProducts()->delete();
            foreach ($priced['lines'] as $prod) {
                $sale->saleProducts()->create([
                    'product_id' => $prod['id'],
                    'quantity' => $prod['quantity'],
                    'price' => $prod['price'],
                    'list_price' => $prod['list_price'],
                    'purchase_price_snapshot' => $purchasePrices->get($prod['id']),
                    'subtotal' => $prod['subtotal'],
                ]);
            }

            return true;
        });

        if (! $wasUpdated) {
            return $this->quoteAlreadyProcessed($sale->refresh());
        }

        return redirect()->route('pos.index')->with('success', 'Cotización actualizada.');
    }

    /**
     * Delete a pending sale (quote).
     */
    public function destroyPending(Sale $sale)
    {
        $user = Auth::user();
        if ($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id) {
            abort(403, 'No tienes acceso a esta cotización.');
        }

        if ($sale->status !== 'pending') {
            return $this->quoteAlreadyProcessed($sale);
        }
        abort_unless($this->canDeleteQuote($user, $sale), 403, 'Solo puedes eliminar tus propias cotizaciones.');

        // A pending sale only ever accumulates audit history if it was once
        // completed, edited (logged), and manually reverted to pending — real
        // history the hard-delete below (and its FK cascade) would otherwise
        // silently destroy, contradicting SaleAuditLog's immutability.
        if ($sale->auditLogs()->exists()) {
            abort(422, 'Esta venta tiene historial de auditoría y no puede eliminarse como cotización.');
        }

        $wasDeleted = DB::transaction(function () use ($sale): bool {
            // Charged a moment ago: deleting it now would erase a sale whose stock already left.
            $sale = Sale::query()->lockForUpdate()->findOrFail($sale->id);
            if ($sale->status !== 'pending') {
                return false;
            }

            $sale->saleProducts()->delete();
            $sale->forceDelete();

            return true;
        });

        if (! $wasDeleted) {
            return $this->quoteAlreadyProcessed($sale->refresh());
        }

        return redirect()->route('pos.index')->with('success', 'Cotización eliminada.');
    }

    /**
     * Who a sale is credited to: the user in session. Another seller only counts from a user allowed to choose one;
     * from anybody else it is ignored, so a forged or stale request still leaves the sale to whoever charged it.
     */
    private function sellerFor(User $user, int|string|null $requested): int
    {
        return $requested !== null && $user->can('sales.assign_seller') ? (int) $requested : $user->id;
    }

    /** A user's own quotes, or any of them for whoever can delete those of others or sales. */
    private function canDeleteQuote(User $user, Sale $quote): bool
    {
        return $quote->isQuoteOf($user) || $user->can('sales.delete_quotes') || $user->can('sales.delete');
    }

    /** Tells who already charged the quote, so nobody rings it up again as a new sale. */
    private function quoteAlreadyProcessed(Sale $sale): RedirectResponse
    {
        $message = $sale->status === 'completed'
            ? 'Esta cotización ya la cobró '.($sale->seller->name ?? 'otro usuario').' el '.$sale->date->format('d/m/Y').' a las '.$sale->date->format('H:i')." (venta #{$sale->code}). No la cobres de nuevo."
            : 'Esta cotización ya fue procesada.';

        return back()->withErrors(['sale' => $message]);
    }

    /**
     * Display the specified resource.
     */
    public function show(Sale $sale)
    {
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        if ($sale->wholesale_sale_id) {
            return redirect()->route('wholesale.show', $sale->wholesale_sale_id);
        }

        // Cargar relaciones necesarias, incluyendo devoluciones y productos devueltos
        $sale->load([
            'branch.manager',
            'branch',
            'client',
            'seller',
            'saleProducts.product',
            'saleReturns.products',
            'creditSale',
        ]);

        $business = \App\Models\BusinessSetting::getSettings();

        return Inertia::render('sales/show', [
            'sale' => $this->buildSaleData($sale, $user->can('controlled_drugs.view_register') || $sale->seller_id === $user->id),
            'businessName' => $business->name,
            'businessNit' => $business->nit,
            'businessAddress' => $business->address,
            'businessPhone' => $business->phone,
            'businessLogoUrl' => $business->logo_url,
            'ticketConfig' => $business->getTicketConfig(),
            'auditLogs' => $this->auditLogsFor($sale, $user),
            ...$this->lotsSoldIn($sale, $user),
            ...$this->electronicInvoiceOf($sale, $user),
        ]);
    }

    /**
     * The electronic invoice of the sale and whether this user can ask for it (optional "einvoicing" module).
     * Nothing at all, not even the key, for a business without the module.
     *
     * @return array{electronicInvoice?: array<string, mixed>}
     */
    private function electronicInvoiceOf(Sale $sale, User $user): array
    {
        if (! app(ElectronicInvoiceService::class)->enabled()) {
            return [];
        }

        $document = ElectronicDocument::query()->where('sale_id', $sale->id)->where('kind', ElectronicDocument::KIND_BILL)->latest('id')->first();

        return ['electronicInvoice' => [
            'id' => $document?->id,
            'public_url' => $document?->public_url,
            'client_email' => app(ElectronicInvoiceService::class)->buyerEmail($sale),
            'customer' => app(ElectronicInvoiceService::class)->customerPrefill($sale),
            'buyer' => app(ElectronicInvoiceService::class)->buyer($document),
            'automatic' => $this->isAutomatic(),
            'can_issue' => $user->can('einvoicing.issue') && in_array($sale->status, ['completed', 'credit_pending'], true) && $sale->wholesale_sale_id === null,
            'status' => $document?->status,
            'number' => $document?->number,
            'document_key' => $document?->document_key,
            'qr_url' => $document?->qr_url,
            'validated_at' => $document?->validated_at?->toIso8601String(),
            'error' => $document?->last_error['message'] ?? null,
            'credit_notes' => $document?->isValidated() ? $this->creditNotesOf($sale, $user) : [],
        ]];
    }

    private function isAutomatic(): bool
    {
        $account = \App\Models\EinvoicingAccount::query()->first();

        return $account !== null && $account->isAutomatic() && $account->automatic_since !== null;
    }

    /**
     * One entry per return of an invoiced sale: its credit note, or null while it has none.
     *
     * @return list<array<string, mixed>>
     */
    private function creditNotesOf(Sale $sale, User $user): array
    {
        $notes = ElectronicDocument::query()->where('sale_id', $sale->id)->where('kind', ElectronicDocument::KIND_CREDIT_NOTE)->whereNotNull('sale_return_id')->latest('id')->get()->unique('sale_return_id')->keyBy('sale_return_id');

        return SaleReturn::query()->where('sale_id', $sale->id)->orderBy('id')->get()->map(fn (SaleReturn $return) => [
            'sale_return_id' => $return->id,
            'status' => $notes[$return->id]->status ?? null,
            'id' => $notes[$return->id]->id ?? null,
            'public_url' => $notes[$return->id]->public_url ?? null,
            'number' => $notes[$return->id]->number ?? null,
            'document_key' => $notes[$return->id]->document_key ?? null,
            'qr_url' => $notes[$return->id]->qr_url ?? null,
            'error' => $notes[$return->id]->last_error['message'] ?? null,
            'can_issue' => $user->can('einvoicing.issue') && ($notes[$return->id]->status ?? null) !== ElectronicDocument::STATUS_VALIDATED,
        ])->all();
    }

    /**
     * Which lots each product of the sale left from, net of returns
     * (optional "batches" module, option "traceability"). Nothing at all —
     * not even the key — for a tenant without the option.
     *
     * @return array{lots?: array<int, list<array{batch_number: string, expires_at: string|null, quantity: int}>>}
     */
    private function lotsSoldIn(Sale $sale, User $user): array
    {
        if (! $this->batches->tracesSales() || ! $user->can('batches.view')) {
            return [];
        }

        $lots = BatchMovement::query()
            ->with('batch:id,batch_number,expires_at')
            ->where('sale_id', $sale->id)
            ->whereIn('type', [BatchMovement::TYPE_CONSUMPTION, BatchMovement::TYPE_RETURN])
            ->orderBy('id')
            ->get()
            ->groupBy('product_id')
            ->map(fn ($entries) => $entries->groupBy('product_batch_id')
                ->map(fn ($lotEntries) => [
                    'batch_number' => $lotEntries->first()->batch->batch_number ?? '—',
                    'expires_at' => $lotEntries->first()->batch?->expires_at?->toDateString(),
                    'quantity' => -(int) $lotEntries->sum('quantity'),
                ])
                ->filter(fn (array $lot) => $lot['quantity'] > 0)
                ->values()
                ->all())
            ->filter()
            ->all();

        return ['lots' => $lots];
    }

    /**
     * F5: audit trail for a sale, gated on sales.view_audit — shared by
     * show() and deletedShow() so a cancelled sale's own cancellation
     * record (and any prior edits) stays visible from the trashed view too.
     */
    private function auditLogsFor(Sale $sale, User $user): \Illuminate\Support\Collection
    {
        return $user->can('sales.view_audit')
            ? $sale->auditLogs()->with('user:id,name')->latest('created_at')->limit(50)->get()
            : collect();
    }

    /**
     * List soft-deleted sales (admin only).
     */
    public function deletedIndex(Request $request)
    {
        $user = Auth::user();
        $with = ['branch'];
        if (! $request->search) {
            $with[] = 'client';
            $with[] = 'seller';
        }
        $query = Sale::onlyTrashed()->whereNull('wholesale_sale_id')->with($with);

        if ($user->isRestrictedToOwnBranch() && $user->branch_id) {
            $query->where('sales.branch_id', $user->branch_id);
        }

        if ($request->search) {
            $search = $request->search;
            $query->leftJoin('clients', 'sales.client_id', '=', 'clients.id')
                ->leftJoin('users as sellers', 'sales.seller_id', '=', 'sellers.id')
                ->where(function ($q) use ($search) {
                    $q->where('sales.code', 'like', "%{$search}%")
                        ->orWhere('clients.name', 'like', "%{$search}%")
                        ->orWhere('sellers.name', 'like', "%{$search}%");
                })
                ->select('sales.*')
                ->with(['client']);
        }

        if ($request->date_from) {
            $query->whereDate('sales.deleted_at', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('sales.deleted_at', '<=', $request->date_to);
        }

        $sales = $query->orderBy('sales.deleted_at', 'desc')->paginate(15)->withQueryString();

        return Inertia::render('sales/deleted', [
            'sales' => $sales,
            'filters' => $request->only(['search', 'date_from', 'date_to']),
        ]);
    }

    /**
     * Show a single soft-deleted sale (admin only).
     */
    public function deletedShow($id)
    {
        $user = Auth::user();
        $sale = Sale::onlyTrashed()->with([
            'branch.manager',
            'client',
            'seller',
            'saleProducts.product',
            'saleReturns.products',
        ])->findOrFail($id);
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        if ($sale->wholesale_sale_id) {
            return redirect()->route('wholesale.show', $sale->wholesale_sale_id);
        }

        $business = \App\Models\BusinessSetting::getSettings();

        return Inertia::render('sales/show', [
            'sale' => $this->buildSaleData($sale),
            'deleted' => true,
            'businessName' => $business->name,
            'businessNit' => $business->nit,
            'businessAddress' => $business->address,
            'businessPhone' => $business->phone,
            'businessLogoUrl' => $business->logo_url,
            'ticketConfig' => $business->getTicketConfig(),
            'auditLogs' => $this->auditLogsFor($sale, $user),
        ]);
    }

    /**
     * Build the serializable sale data array shared by show() and deletedShow().
     * Always includes deleted_at (null for active sales).
     *
     * The prescription number and lots of controlled lines travel only when $withControlled: to whoever may read the
     * register (controlled_drugs.view_register) and to the seller of the sale, who prints its ticket.
     */
    private function buildSaleData(Sale $sale, bool $withControlled = false): array
    {
        $controlled = $withControlled ? $this->dispensings->ticketLines($sale) : [];

        return [
            'id' => $sale->id,
            'branch_id' => $sale->branch_id,
            'code' => $sale->code,
            'client_id' => $sale->client_id,
            'seller_id' => $sale->seller_id,
            'quoted_by' => $sale->quoted_by_user_id !== null && $sale->quoted_by_user_id !== $sale->seller_id ? $sale->quotedBy?->name : null,
            'tax' => $sale->tax,
            'discount_type' => $sale->discount_type,
            'discount_value' => $sale->discount_value,
            'discount_amount' => $sale->discount_amount,
            'net' => $sale->net,
            'total' => $sale->total,
            'amount_paid' => $sale->amount_paid,
            'change_amount' => $sale->change_amount,
            'payment_method' => $sale->payment_method,
            'date' => $sale->date,
            'status' => $sale->status,
            'notes' => $sale->notes,
            'created_at' => $sale->created_at,
            'updated_at' => $sale->updated_at,
            'deleted_at' => $sale->deleted_at,
            'credit_sale_id' => $sale->credit_sale_id,
            'credit' => $sale->creditSale?->statement(),
            'branch' => $sale->branch ? [
                'id' => $sale->branch->id,
                'name' => $sale->branch->name,
                'manager' => $sale->branch->manager?->name,
                'address' => $sale->branch->address,
                'phone' => $sale->branch->phone,
                'email' => $sale->branch->email,
                'status' => $sale->branch->status,
                'business_name' => $sale->branch->business_name ?? null,
            ] : null,
            'client' => $sale->client,
            'seller' => $sale->seller,
            'saleProducts' => $sale->saleProducts->map(fn ($sp) => [
                'id' => $sp->id,
                'sale_id' => $sp->sale_id,
                'product_id' => $sp->product_id,
                'quantity' => $sp->quantity,
                'price' => $sp->price,
                'list_price' => $sp->list_price,
                'subtotal' => $sp->subtotal,
                'controlled_lines' => $controlled[$sp->id] ?? null,
                'product' => $sp->product ? [
                    'id' => $sp->product->id,
                    'name' => $sp->product->name,
                    'code' => $sp->product->code,
                    // The rate it was sold with; the product may have another one by now.
                    'tax' => $sp->tax_rate ?? $sp->product->tax,
                    'type' => $sp->product->type,
                ] : null,
            ])->toArray(),
            'saleReturns' => $sale->saleReturns->map(fn ($ret) => [
                'id' => $ret->id,
                'reason' => $ret->reason,
                'created_at' => $ret->created_at,
                'products' => $ret->products->map(fn ($p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'pivot' => ['quantity' => $p->pivot->quantity, 'effective_price' => $p->pivot->effective_price, 'refund_amount' => $p->pivot->refund_amount],
                ])->toArray(),
            ])->toArray(),
        ];
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Sale $sale)
    {
        $user = auth()->user();
        if (! $user->can('sales.update')) {
            abort(403, 'No tienes permisos para editar ventas.');
        }
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        // Block editing of credit-linked sales
        if ($sale->credit_sale_id) {
            return redirect()->route('sales.show', $sale)
                ->withErrors(['credit' => 'Esta venta está vinculada a un crédito. Adminístrala desde el módulo de créditos.']);
        }

        $branches = Branch::all();
        $clients = Client::orderBy('name')->get();
        $sellers = User::whereIn('role', ['administrador', 'encargado', 'vendedor'])->orderBy('name')->get();

        return Inertia::render('sales/edit', [
            'sale' => $sale,
            'branches' => $branches,
            'clients' => $clients,
            'sellers' => $sellers,
            ...(app(ElectronicInvoiceService::class)->enabled() ? ['annuls_invoice' => app(ElectronicInvoiceService::class)->invoiceToAnnul($sale)] : []),
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Sale $sale)
    {
        $user = auth()->user();
        if (! $user->can('sales.update')) {
            abort(403, 'No tienes permisos para editar ventas.');
        }
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        // Block editing of credit-linked sales
        if ($sale->credit_sale_id) {
            abort(422, 'Esta venta está vinculada a un crédito. Adminístrala desde el módulo de créditos.');
        }

        // Obtener códigos de métodos de pago activos para validación
        $activePaymentMethods = PaymentMethod::where('is_active', true)->pluck('code')->toArray();

        $validated = $request->validate([
            'branch_id' => ['required', TenantExists::in('branches')],
            'client_id' => ['required', TenantExists::in('clients')],
            'seller_id' => ['required', TenantExists::in('users')],
            'tax' => 'required|numeric|min:0',
            'net' => 'required|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'payment_method' => 'required|string|in:'.implode(',', $activePaymentMethods),
            'date' => 'required|date',
            'status' => 'required|string|in:completed,pending,cancelled',
        ], [
            'payment_method.in' => 'El método de pago seleccionado no es válido. Por favor, selecciona un método de pago válido.',
        ]);

        if (! $user->can('sales.assign_seller')) {
            unset($validated['seller_id']);
        }

        // The form works to the minute: the same minute is the same date, and the seconds of the sale stay.
        if (Carbon::parse($validated['date'])->isSameMinute($sale->date)) {
            unset($validated['date']);
        }

        // Completing it here would skip the prescription, and the stock too.
        if ($validated['status'] === 'completed' && $sale->status !== 'completed') {
            try {
                $this->dispensings->refuse($sale->saleProducts()->pluck('product_id')->all(), 'cobra la venta desde el punto de venta, con el número de la fórmula médica.');
            } catch (\RuntimeException $e) {
                throw ValidationException::withMessages(['status' => $e->getMessage()]);
            }
        }

        // A branch-restricted user can never reassign a sale to another branch.
        if ($user->isRestrictedToOwnBranch()) {
            unset($validated['branch_id']);
        }

        $invoices = app(ElectronicInvoiceService::class);
        if ($invoices->enabled() && ($reason = $invoices->blocksEditing($sale))) {
            $changesTheInvoice = collect(['status', 'total', 'tax', 'net', 'client_id', 'payment_method'])
                ->contains(fn (string $field) => array_key_exists($field, $validated) && (string) $validated[$field] !== (string) $sale->{$field} && ! (is_numeric($validated[$field]) && (float) $validated[$field] === (float) $sale->{$field}));

            if ($changesTheInvoice) {
                return back()->with('error', $reason);
            }
            if (isset($validated['date'])) {
                throw ValidationException::withMessages(['date' => 'Esta venta tiene factura electrónica: su fecha ya no se puede cambiar.']);
            }
        }

        DB::transaction(function () use ($sale, $validated, $user, $request) {
            // Re-read with a row lock so a concurrent edit can't have already
            // changed the field between the route-bound $sale we validated
            // against and this write — otherwise the audit log's old_value
            // could record a value that was already stale.
            $locked = Sale::lockForUpdate()->findOrFail($sale->id);

            // Logged and saved together — if the update fails, the audit
            // trail must not claim a field change that never took effect.
            $this->logSaleFieldChanges($locked, $validated, $user->id, $request->ip());
            $locked->update($validated);
        });

        return redirect()->route('sales.show', $sale)->with('success', 'Venta actualizada exitosamente.');
    }

    /**
     * F5: one SaleAuditLog row per tracked field that's actually changing.
     * Only status/total/payment_method/date are tracked — the other editable
     * fields (branch/client/seller) are reassignments, not the kind of
     * "changed the numbers after the fact" this audit trail exists to catch.
     * The date counts: it moves the sale to another day of the reports.
     *
     * @param  array<string, mixed>  $validated
     */
    private function logSaleFieldChanges(Sale $sale, array $validated, int $userId, ?string $ipAddress): void
    {
        $tracked = ['status', 'total', 'payment_method', 'date'];

        foreach ($tracked as $field) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }

            // $sale->{$field} is read pre-update, so 'total' already comes
            // through as a fixed 2-decimal string via the model's decimal:2
            // cast — only the raw incoming value needs normalizing.
            $oldValue = $field === 'date' ? $sale->date->format('Y-m-d H:i') : (string) $sale->{$field};
            $newValue = match ($field) {
                'total' => number_format((float) $validated[$field], 2, '.', ''),
                'date' => Carbon::parse($validated[$field])->format('Y-m-d H:i'),
                default => (string) $validated[$field],
            };

            if ($oldValue === $newValue) {
                continue;
            }

            SaleAuditLog::create([
                'sale_id' => $sale->id,
                'user_id' => $userId,
                'action' => 'updated',
                'field_changed' => $field,
                'old_value' => $oldValue,
                'new_value' => $newValue,
                'ip_address' => $ipAddress,
            ]);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Sale $sale)
    {
        $user = auth()->user();
        if (! $user->can('sales.delete')) {
            abort(403, 'No tienes permisos para eliminar ventas.');
        }
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        // Block deletion of credit-linked sales
        if ($sale->credit_sale_id) {
            abort(422, 'Esta venta está vinculada a un crédito. Cancélala desde el módulo de créditos.');
        }

        try {
            $invoices = app(ElectronicInvoiceService::class);
            $result = $invoices->exclusively(fn () => $this->removeSale($request, $sale, $user, $invoices));
        } catch (EinvoicingException $e) {
            return back()->with('error', 'No se eliminó la venta: '.$e->getMessage());
        }

        if ($result !== null) {
            return $result;
        }

        return redirect()->route('sales.index')->with('success', 'Venta eliminada exitosamente.');
    }

    /**
     * The checks and the deletion of a sale, run holding the NIT (see ElectronicInvoiceService::exclusively()).
     * Null when the sale was deleted; otherwise the redirect that says why not.
     */
    private function removeSale(Request $request, Sale $sale, User $user, ElectronicInvoiceService $invoices): ?RedirectResponse
    {
        // A sale with a validated electronic invoice is annulled with its credit note first: deleting it without one
        // would leave the invoice standing at the DIAN.
        if ($invoices->enabled()) {
            if ($reason = $invoices->blocksDeletion($sale)) {
                return back()->with('error', $reason);
            }

            try {
                $note = $invoices->annul($sale);
            } catch (EinvoicingException $e) {
                return back()->with('error', 'No se eliminó la venta: '.$e->getMessage());
            }
            if ($note !== null && ! $note->isValidated()) {
                return back()->with('error', 'No se eliminó la venta: la nota crédito que anula su factura electrónica no pasó. '.($note->last_error['message'] ?? 'Inténtalo de nuevo.'));
            }
        }

        DB::transaction(function () use ($sale, $user, $request) {
            // Same lock as SaleReturnController, so no return slips in between.
            $sale = Sale::with('saleProducts')->lockForUpdate()->findOrFail($sale->id);

            // Units already returned are back in stock: only what the customer
            // still holds comes back now.
            $returnedLeft = SaleReturnProduct::query()
                ->whereIn('sale_return_id', $sale->saleReturns()->pluck('id'))
                ->get(['product_id', 'quantity'])
                ->groupBy('product_id')
                ->map(fn ($rows) => (int) $rows->sum('quantity'));

            foreach ($sale->saleProducts as $saleProduct) {
                $alreadyReturned = min($saleProduct->quantity, $returnedLeft->get($saleProduct->product_id, 0));
                $returnedLeft->put($saleProduct->product_id, $returnedLeft->get($saleProduct->product_id, 0) - $alreadyReturned);
                $quantity = $saleProduct->quantity - $alreadyReturned;

                $product = Product::lockForUpdate()->find($saleProduct->product_id);
                if ($quantity > 0 && $product && ! $product->isService()) {
                    $previousStock = $product->stock;
                    $product->stock += $quantity;
                    $product->save();

                    $this->stockMovements->record(
                        product: $product,
                        type: 'ingreso',
                        quantity: $quantity,
                        previousStock: $previousStock,
                        newStock: $product->stock,
                        branchId: $sale->branch_id,
                        userId: Auth::id(),
                        reference: $sale->code,
                        notes: "Cancelación venta #{$sale->code}",
                        batch: BatchIntent::saleReturn($sale->id),
                    );
                }
            }

            SaleAuditLog::create([
                'sale_id' => $sale->id,
                'user_id' => $user->id,
                'action' => 'cancelled',
                'ip_address' => $request->ip(),
            ]);

            $this->dispensings->noteAnnulment($sale);
            $sale->delete();
        });

        return null;
    }

    /**
     * What is missing in stock to sell a set of products.
     *
     * @param  array  $products  Array of ['id' => int, 'quantity' => int, 'subtotal' => float]
     * @return array<string, string>
     */
    private function stockErrors(array $products): array
    {
        $errors = [];

        foreach ($products as $index => $prod) {
            $product = Product::find($prod['id']);

            if (! $product) {
                $errors["stock_{$prod['id']}"] = "Producto ID {$prod['id']} no encontrado.";

                continue;
            }

            $sellable = $product->isService() ? null : $this->batches->sellable($product);
            $available = $sellable === null ? null : BatchLedger::netOfReserved($sellable, $product);
            if ($available !== null && $available < $prod['quantity']) {
                $key = is_int($index) ? "products.{$index}.quantity" : "stock_{$prod['id']}";
                $errors[$key] = "{$product->name}: necesitas {$prod['quantity']}, "
                    .($available > 0 ? "solo hay {$available} disponible" : ($product->heldByCredits() > 0 ? 'sin stock libre' : 'sin stock'))
                    .($sellable < $product->stock ? ' (sin contar unidades vencidas)' : '')
                    .$product->heldNote();
            }
        }

        return $errors;
    }
}
