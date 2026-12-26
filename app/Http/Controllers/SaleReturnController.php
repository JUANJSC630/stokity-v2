<?php

namespace App\Http\Controllers;

use App\Models\CashSession;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\SaleReturnProduct;
use App\Rules\TenantExists;
use App\Services\Batches\BatchIntent;
use App\Services\ControlledDispensingService;
use App\Services\Einvoicing\EinvoicingException;
use App\Services\Einvoicing\ElectronicInvoiceService;
use App\Services\SaleRefunds;
use App\Services\StockMovementService;
use App\Support\LockedTransaction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class SaleReturnController extends Controller
{
    public function __construct(private StockMovementService $stockMovements, private SaleRefunds $refunds, private ElectronicInvoiceService $invoices, private ControlledDispensingService $dispensings) {}

    public function store(Request $request, $saleId)
    {
        $request->validate([
            'products' => 'required|array',
            'products.*.product_id' => ['required', 'distinct', TenantExists::in('products')],
            'products.*.quantity' => 'required|integer|min:1',
            'reason' => 'nullable|string',
        ]);

        $sale = Sale::with('saleProducts')->findOrFail($saleId);
        $user = Auth::user();

        // Verify user belongs to the sale's branch (prevent cross-branch returns)
        if ($user->isRestrictedToOwnBranch() && $user->branch_id && $sale->branch_id !== $user->branch_id) {
            abort(403, 'No tienes acceso a ventas de otra sucursal.');
        }

        abort_unless($sale->seller_id === $user->id || $user->can('sales.refund_any'), 403, 'Solo puedes devolver tus propias ventas.');

        // A credit sale is paid through its abonos: returning items here would put them back in stock
        // while the customer kept owing them. Those returns go through the credit.
        if ($sale->credit_sale_id !== null || $sale->status === 'credit_pending') {
            return back()->withErrors(['sale' => 'Esta venta es de un crédito: para devolver productos, ajusta o cancela el crédito desde Créditos.']);
        }

        // Validate sale status before processing return
        if (! in_array($sale->status, ['completed', 'cancelled'])) {
            return back()->withErrors(['sale' => 'Solo se pueden devolver ventas completadas.']);
        }

        $createdReturnId = null;
        try {
            LockedTransaction::run(function () use ($request, $sale, $user, &$createdReturnId): void {
                $createdReturnId = null;

                // Lock the sale to serialize returns — prevents double stock replenishment
                $sale = Sale::with('saleProducts')->lockForUpdate()->findOrFail($sale->id);

                // Deduplication guard inside the lock — reject identical returns within 30s
                $incomingProductIds = collect($request->products)->pluck('product_id')->sort()->values()->toArray();

                $recentDuplicate = SaleReturn::where('sale_id', $sale->id)
                    ->where('created_at', '>=', now()->subSeconds(30))
                    ->with('products')
                    ->get()
                    ->first(function (SaleReturn $ret) use ($incomingProductIds, $request): bool {
                        $existingIds = $ret->products->pluck('id')->sort()->values()->toArray();
                        if ($existingIds !== $incomingProductIds) {
                            return false;
                        }
                        foreach ($request->products as $item) {
                            $existing = $ret->products->firstWhere('id', $item['product_id']);
                            if (! $existing || (int) $existing->pivot->quantity !== (int) $item['quantity']) {
                                return false;
                            }
                        }

                        return true;
                    });

                if ($recentDuplicate !== null) {
                    throw new \RuntimeException('Esta devolución ya quedó registrada hace unos segundos. Si es otra unidad, espera medio minuto e inténtalo de nuevo.');
                }

                $refunds = $this->refunds->refundsFor(
                    $sale,
                    collect($request->products)->mapWithKeys(fn ($item) => [(int) $item['product_id'] => (int) $item['quantity']])->all(),
                    $this->refunds->returnedQuantities($sale),
                );

                $saleReturn = SaleReturn::create([
                    'sale_id' => $sale->id,
                    'user_id' => $user ? $user->id : null,
                    'reason' => $request->reason,
                ]);
                // The money leaves the drawer of whoever registers the return, if they have one open.
                $saleReturn->forceFill(['cash_session_id' => $user ? CashSession::getOpenForUser($user->id, $sale->branch_id)?->id : null])->save();

                $createdReturnId = $saleReturn->id;

                foreach ($request->products as $item) {
                    $saleProduct = $sale->saleProducts->where('product_id', $item['product_id'])->first();
                    if (! $saleProduct) {
                        throw new \RuntimeException('Producto no pertenece a la venta.');
                    }

                    // Validate max returnable quantity (inside transaction to be consistent)
                    $totalReturned = SaleReturnProduct::whereIn('sale_return_id', $sale->saleReturns()->pluck('id'))
                        ->where('product_id', $item['product_id'])
                        ->sum('quantity');
                    $maxReturn = $saleProduct->quantity - $totalReturned;
                    if ($item['quantity'] > $maxReturn) {
                        throw new \RuntimeException('Cantidad a devolver supera la cantidad vendida.');
                    }

                    $refund = $refunds[(int) $item['product_id']] ?? '0.00';
                    SaleReturnProduct::create([
                        'sale_return_id' => $saleReturn->id,
                        'product_id' => $item['product_id'],
                        'quantity' => $item['quantity'],
                        // What the customer gets back for each unit, with IVA and discount.
                        'effective_price' => round((float) $refund / (int) $item['quantity'], 2),
                        'refund_amount' => $refund,
                    ]);

                    $this->dispensings->noteReturn($sale, (int) $item['product_id'], (int) $item['quantity']);

                    // Lock row to prevent concurrent stock corruption (same pattern as SaleController)
                    $product = Product::lockForUpdate()->find($item['product_id']);
                    if (! $product) {
                        throw new \RuntimeException('Producto no encontrado.');
                    }

                    if (! $product->isService()) {
                        $previousStock = $product->stock;
                        $product->stock += $item['quantity'];
                        $product->save();

                        $this->stockMovements->record(
                            product: $product,
                            type: 'ingreso',
                            quantity: $item['quantity'],
                            previousStock: $previousStock,
                            newStock: $product->stock,
                            branchId: $sale->branch_id,
                            userId: Auth::id(),
                            reference: $sale->code,
                            notes: "Devolución venta #{$sale->code}",
                            batch: BatchIntent::saleReturn($sale->id),
                        );
                    }
                }

                // Mark sale as cancelled when all products have been returned
                $allReturned = true;
                foreach ($sale->saleProducts as $sp) {
                    $returnedQty = SaleReturnProduct::whereIn('sale_return_id', $sale->saleReturns()->pluck('id'))
                        ->where('product_id', $sp->product_id)
                        ->sum('quantity');
                    if ($returnedQty < $sp->quantity) {
                        $allReturned = false;
                        break;
                    }
                }
                if ($allReturned) {
                    $sale->status = 'cancelled';
                    $sale->save();
                }
            });
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['products' => $e->getMessage()]);
        }

        $response = back()->with('success', 'Devolución registrada correctamente.');

        return $createdReturnId === null ? $response : $this->withCreditNote($response, SaleReturn::findOrFail($createdReturnId));
    }

    /**
     * Asks again for the electronic credit note of a return whose note did not go through the first time.
     */
    public function creditNote(Request $request, Sale $sale, SaleReturn $saleReturn): RedirectResponse
    {
        abort_unless($saleReturn->sale_id === $sale->id, 404);
        $user = Auth::user();
        abort_if($user->isRestrictedToOwnBranch() && $sale->branch_id !== $user->branch_id, 403, 'No tienes acceso a esta venta.');

        try {
            $document = $this->invoices->issueCreditNote($saleReturn);
        } catch (EinvoicingException $e) {
            return $this->backTo($request, $sale)->with('error', $e->getMessage());
        }

        if ($document === null) {
            return $this->backTo($request, $sale)->with('error', 'Esta venta no tiene una factura electrónica validada: no hay nada que acreditar.');
        }

        return $document->isValidated()
            ? $this->backTo($request, $sale)->with('success', "Nota crédito electrónica {$document->number} validada por la DIAN.")
            : $this->backTo($request, $sale)->with('error', $document->last_error['message'] ?? 'No se pudo emitir la nota crédito electrónica.');
    }

    /**
     * The return is already done (the money is back and the units are in stock); its credit note is a separate step
     * that never undoes it. When it does not go through, the business is told and can ask again from the sale.
     */
    private function withCreditNote(RedirectResponse $response, SaleReturn $saleReturn): RedirectResponse
    {
        if (! $this->invoices->enabled()) {
            return $response;
        }

        try {
            $document = $this->invoices->issueCreditNote($saleReturn);
        } catch (EinvoicingException $e) {
            return $response->with('warning', "La devolución quedó registrada, pero la nota crédito electrónica no se pudo emitir: {$e->getMessage()}");
        }

        if ($document === null || $document->isValidated()) {
            return $document === null ? $response : $response->with('success', "Devolución registrada y nota crédito electrónica {$document->number} validada por la DIAN.");
        }

        return $response->with('warning', 'La devolución quedó registrada, pero la nota crédito electrónica quedó pendiente: '.($document->last_error['message'] ?? 'inténtalo de nuevo desde la venta.'));
    }

    /** Back to where the request came from: the list of electronic invoices, or the sale. */
    private function backTo(Request $request, Sale $sale): RedirectResponse
    {
        return $request->query('from') === 'list' ? redirect()->route('einvoicing.index') : redirect()->route('sales.show', $sale);
    }
}
