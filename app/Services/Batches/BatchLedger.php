<?php

namespace App\Services\Batches;

use App\Enums\FeatureModule;
use App\Models\BatchMovement;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Collection;

/**
 * Keeps a product's lots in step with its stock while the optional "batches"
 * module is on. products.stock stays the single source of truth: the lots
 * only say how much of it is under each lot number, and whatever is not in
 * a lot is "sin lote" (stock − Σ remaining, never stored).
 *
 * Called from StockMovementService::record() — the one place every stock
 * change already goes through, inside the caller's transaction and with the
 * product row locked — so no stock path can skip it. With the module off it
 * returns before touching the database.
 */
class BatchLedger
{
    public function __construct(private TenantManager $tenants) {}

    public function enabled(): bool
    {
        return $this->tenants->hasFeature(FeatureModule::Batches->value);
    }

    /**
     * Applies one recorded stock movement to the product's lots.
     */
    public function apply(StockMovement $movement, Product $product, ?BatchIntent $intent = null): void
    {
        if (! $this->enabled() || $product->isService()) {
            return;
        }

        $this->reconcile($product, $movement->previous_stock, $movement);

        $delta = $movement->new_stock - $movement->previous_stock;

        if ($delta < 0 && $intent?->isSale && $this->blocksExpired()) {
            $this->consumeSellable($product, -$delta, $movement);
        } elseif ($delta < 0) {
            $this->consume($product, -$delta, BatchMovement::TYPE_CONSUMPTION, $movement);
        } elseif ($delta > 0 && $intent?->isReceipt()) {
            $this->receive($product, $delta, $intent, $movement);
        }
        // Any other increase (a return, a cancelled sale, a manual adjustment
        // up) stays "sin lote": nothing to write.
    }

    /**
     * Restores the invariant Σ remaining ≤ stock after the stock went down
     * while the module was off (decided: take the difference from the lots
     * that expire first).
     */
    public function reconcile(Product $product, int $stock, ?StockMovement $movement = null): int
    {
        // Summed from locked rows, not a plain SUM: under MySQL's REPEATABLE
        // READ a plain read can see an older snapshot than the locked product
        // row, while a locking read always sees the latest committed lots.
        $remaining = (int) ProductBatch::query()->where('product_id', $product->id)->lockForUpdate()->get(['id', 'quantity_remaining'])->sum('quantity_remaining');
        $excess = $remaining - $stock;

        if ($excess <= 0) {
            return 0;
        }

        $this->consume($product, $excess, BatchMovement::TYPE_RECONCILIATION, $movement, fefo: true);

        return $excess;
    }

    public function blocksExpired(): bool
    {
        return $this->tenants->hasFeature('batches.block_expired');
    }

    /**
     * Units under lots whose expiry date has passed.
     */
    public function expiredUnits(Product $product): int
    {
        return (int) ProductBatch::query()
            ->where('product_id', $product->id)
            ->where('quantity_remaining', '>', 0)
            ->whereNotNull('expires_at')
            ->whereDate('expires_at', '<', today())
            ->sum('quantity_remaining');
    }

    /**
     * What a sale may take of the product's stock: everything except expired
     * lots while "block_expired" is on (unknown expiry — "sin lote" — sells).
     */
    public function sellable(Product $product): int
    {
        if (! $this->enabled() || ! $this->blocksExpired() || $product->isService()) {
            return $product->stock;
        }

        $lots = ProductBatch::query()
            ->where('product_id', $product->id)
            ->where('quantity_remaining', '>', 0)
            ->get(['id', 'expires_at', 'received_at', 'quantity_remaining']);

        return max(0, $product->stock - self::expiredAfterReconcile($lots, $product->stock));
    }

    /**
     * Expired units the lots will hold once reconciled with the stock: when
     * lots add up to more than the stock (it went down while the module was
     * off), reconcile() takes the excess from the lots that expire first —
     * often the expired ones — so those units no longer count as expired.
     *
     * @param  \Illuminate\Support\Collection<int, ProductBatch>  $lots
     */
    public static function expiredAfterReconcile(\Illuminate\Support\Collection $lots, int $stock): int
    {
        $excess = max(0, (int) $lots->sum('quantity_remaining') - $stock);
        $expired = 0;

        $ordered = $lots->sortBy(fn (ProductBatch $lot) => [$lot->expires_at === null ? 1 : 0, $lot->expires_at->timestamp ?? 0, $lot->received_at->timestamp ?? 0, $lot->id]);

        foreach ($ordered as $lot) {
            $left = $lot->quantity_remaining;
            $taken = min($excess, $left);
            $left -= $taken;
            $excess -= $taken;

            if ($lot->isExpired()) {
                $expired += $left;
            }
        }

        return $expired;
    }

    /**
     * A sale with "block_expired" on: skips expired lots and fails — rolling
     * back the caller's transaction — when the units still good, plus "sin
     * lote", cannot cover it.
     */
    private function consumeSellable(Product $product, int $quantity, StockMovement $movement): void
    {
        $lots = $this->lotsInOrder($product);
        $expired = $lots->filter(fn (ProductBatch $lot) => $lot->isExpired());
        $sellable = $movement->previous_stock - (int) $expired->sum('quantity_remaining');

        if ($quantity > $sellable) {
            throw new \RuntimeException(
                "{$product->name}: solo hay ".max(0, $sellable).' sin vencer. Las unidades de lotes vencidos no se pueden vender.'
            );
        }

        foreach ($lots->reject(fn (ProductBatch $lot) => $lot->isExpired()) as $lot) {
            if ($quantity <= 0) {
                return;
            }

            $taken = min($quantity, $lot->quantity_remaining);
            $lot->decrement('quantity_remaining', $taken);
            $this->log($lot, -$taken, BatchMovement::TYPE_CONSUMPTION, $movement);
            $quantity -= $taken;
        }
    }

    /**
     * Units of the product not under any lot.
     */
    public function unassigned(Product $product): int
    {
        $remaining = (int) ProductBatch::query()->where('product_id', $product->id)->sum('quantity_remaining');

        return max(0, $product->stock - $remaining);
    }

    /**
     * Lots with stock left, in the order they are sold from: expiry date
     * first with the "fefo" option (lots without a date last), otherwise
     * the order they came in. Locked by default (stock changes); screens
     * that only display them pass $lock = false.
     *
     * @return Collection<int, ProductBatch>
     */
    public function lotsInOrder(Product $product, ?bool $fefo = null, bool $lock = true): Collection
    {
        $fefo ??= $this->tenants->hasFeature('batches.fefo');

        return ProductBatch::query()
            ->where('product_id', $product->id)
            ->where('quantity_remaining', '>', 0)
            ->when($fefo, fn ($q) => $q->orderByRaw('expires_at is null')->orderBy('expires_at'))
            ->orderBy('received_at')
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();
    }

    /**
     * Takes units from the lots in order; whatever the lots cannot cover
     * comes from "sin lote".
     */
    private function consume(Product $product, int $quantity, string $type, ?StockMovement $movement, ?bool $fefo = null): void
    {
        foreach ($this->lotsInOrder($product, $fefo) as $lot) {
            if ($quantity <= 0) {
                return;
            }

            $taken = min($quantity, $lot->quantity_remaining);
            $lot->decrement('quantity_remaining', $taken);
            $this->log($lot, -$taken, $type, $movement);
            $quantity -= $taken;
        }
    }

    /**
     * Adds incoming units to the lot with the same number and expiry date,
     * or opens a new one.
     */
    private function receive(Product $product, int $quantity, BatchIntent $intent, StockMovement $movement): void
    {
        $lot = ProductBatch::query()
            ->where('product_id', $product->id)
            ->where('batch_number', $intent->batchNumber)
            ->when(
                $intent->expiresAt,
                fn ($q) => $q->whereDate('expires_at', $intent->expiresAt),
                fn ($q) => $q->whereNull('expires_at'),
            )
            ->lockForUpdate()
            ->first();

        if ($lot) {
            $lot->increment('quantity_received', $quantity);
            $lot->increment('quantity_remaining', $quantity);
        } else {
            $lot = ProductBatch::create([
                'product_id' => $product->id,
                'batch_number' => $intent->batchNumber,
                'expires_at' => $intent->expiresAt,
                'quantity_received' => $quantity,
                'quantity_remaining' => $quantity,
                'unit_cost' => $movement->unit_cost,
                'supplier_id' => $movement->supplier_id,
                'created_by' => $movement->user_id,
                'received_at' => $movement->movement_date ?? now(),
            ]);
        }

        $this->log($lot, $quantity, BatchMovement::TYPE_RECEIPT, $movement);
    }

    private function log(ProductBatch $lot, int $quantity, string $type, ?StockMovement $movement): void
    {
        BatchMovement::create([
            'product_batch_id' => $lot->id,
            'product_id' => $lot->product_id,
            'stock_movement_id' => $movement?->id,
            'user_id' => $movement?->user_id,
            'type' => $type,
            'quantity' => $quantity,
        ]);
    }
}
