<?php

namespace App\Http\Controllers;

use App\Http\Requests\WriteOffBatchRequest;
use App\Models\BatchMovement;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Services\Batches\BatchIntent;
use App\Services\Batches\BatchLedger;
use App\Services\StockMovementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Dar de baja" one lot (optional "batches" module, option "write_off"):
 * the lot and products.stock go down together, recorded as a stock
 * movement of type supplier_return or write_off. Gated by
 * module:batches.write_off and can:batches.write_off (routes/batches.php).
 */
class BatchWriteOffController extends Controller
{
    public function __construct(
        private BatchLedger $ledger,
        private StockMovementService $stockMovements,
    ) {}

    public function store(WriteOffBatchRequest $request, ProductBatch $batch): RedirectResponse
    {
        $user = $request->user();
        $product = Product::find($batch->product_id);

        abort_if(! $product || $product->isService(), 404);
        abort_if($user->isRestrictedToOwnBranch() && $product->branch_id !== $user->branch_id, 403, 'No tienes acceso a este producto.');

        $quantity = (int) $request->validated('quantity');
        $reason = $request->validated('reason');
        $destination = $request->validated('destination');
        $notes = $request->validated('notes');

        DB::transaction(function () use ($batch, $product, $user, $quantity, $reason, $destination, $notes) {
            $locked = Product::lockForUpdate()->findOrFail($product->id);

            // The product may have changed between the first read and the lock.
            abort_if($locked->isService(), 404);
            abort_if($user->isRestrictedToOwnBranch() && $locked->branch_id !== $user->branch_id, 403, 'No tienes acceso a este producto.');

            // The lots must agree with the stock before reading what this one holds.
            $this->ledger->reconcile($locked, $locked->stock);
            $lot = ProductBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            if ($quantity > $lot->quantity_remaining) {
                throw ValidationException::withMessages([
                    'quantity' => "El lote {$lot->batch_number} tiene {$lot->quantity_remaining} unidades.",
                ]);
            }

            if ($locked->stock - $quantity < (int) $locked->reserved_stock) {
                throw ValidationException::withMessages([
                    'quantity' => StockMovement::heldByCreditsMessage($quantity, $locked->stock, (int) $locked->reserved_stock),
                ]);
            }

            $previousStock = $locked->stock;
            $locked->stock -= $quantity;
            $locked->save();

            $this->stockMovements->record(
                product: $locked,
                type: $destination,
                quantity: $quantity,
                previousStock: $previousStock,
                newStock: $locked->stock,
                branchId: $locked->branch_id,
                userId: $user->id,
                reference: "Lote {$lot->batch_number}",
                notes: "Baja del lote {$lot->batch_number}: ".BatchMovement::REASONS[$reason].($notes ? " — {$notes}" : ''),
                supplierId: $destination === 'supplier_return' ? $lot->supplier_id : null,
                unitCost: $lot->unit_cost !== null ? (float) $lot->unit_cost : null,
                batch: BatchIntent::writeOff($lot->id, $reason, $destination),
            );
        });

        return back()->with('success', $quantity === 1
            ? "Se dio de baja 1 unidad del lote {$batch->batch_number}."
            : "Se dieron de baja {$quantity} unidades del lote {$batch->batch_number}.");
    }
}
