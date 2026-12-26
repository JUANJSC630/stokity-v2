<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use App\Services\Batches\BatchIntent;
use App\Services\Batches\BatchLedger;

class StockMovementService
{
    /** Optional so existing `new StockMovementService` callers keep working; resolved lazily. */
    public function __construct(private ?BatchLedger $ledger = null) {}

    /**
     * Record a stock movement for a product. Every stock change in the app
     * goes through here, so this is also where the optional "batches"
     * module keeps the product's lots in step (a no-op while it is off).
     *
     * $quantity is always how many units moved — |$newStock − $previousStock|,
     * adjustments included — so totals can simply be summed.
     */
    public function record(
        Product $product,
        string $type,
        int $quantity,
        int $previousStock,
        int $newStock,
        int $branchId,
        int $userId,
        ?string $reference = null,
        ?string $notes = null,
        ?int $supplierId = null,
        ?float $unitCost = null,
        mixed $movementDate = null,
        ?BatchIntent $batch = null,
    ): StockMovement {
        $movement = StockMovement::create([
            'product_id' => $product->id,
            'user_id' => $userId,
            'branch_id' => $branchId,
            'supplier_id' => $supplierId,
            'type' => $type,
            'quantity' => $quantity,
            'previous_stock' => $previousStock,
            'new_stock' => $newStock,
            'unit_cost' => $unitCost ?? $product->purchase_price,
            'reference' => $reference,
            'notes' => $notes,
            'movement_date' => $movementDate ?? now(),
        ]);

        ($this->ledger ?? app(BatchLedger::class))->apply($movement, $product, $batch);

        return $movement;
    }
}
