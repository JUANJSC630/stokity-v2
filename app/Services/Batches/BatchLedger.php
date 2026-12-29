<?php

namespace App\Services\Batches;

use App\Enums\FeatureModule;
use App\Models\BatchMovement;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\StockMovement;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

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
     * Whether a lot must carry its expiry date: in a business that manages
     * medicines (drug sheet or special-control module on) a lot without a date
     * escapes the alerts, FEFO and the expired-sale block. Other businesses
     * (hardware, supplies) may keep lots with no date.
     */
    public function expiryRequired(): bool
    {
        return $this->tenants->hasFeature(FeatureModule::DrugInfo->value)
            || $this->tenants->hasFeature(FeatureModule::ControlledDrugs->value);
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

        if ($delta < 0 && $intent?->lotId !== null) {
            $this->writeOff($product, -$delta, $intent, $movement);
        } elseif ($delta < 0 && $intent?->isSale && $this->blocksExpired()) {
            $this->consumeSellable($product, -$delta, $movement, $intent->saleId);
        } elseif ($delta < 0) {
            $this->consume($product, -$delta, BatchMovement::TYPE_CONSUMPTION, $movement, saleId: $intent?->saleId);
        } elseif ($delta > 0 && $intent?->isReceipt()) {
            $this->receive($product, $delta, $intent, $movement);
        } elseif ($delta > 0 && $intent?->returnOfSaleId !== null && $this->tracesSales()) {
            $this->returnToSaleLots($product, $delta, $intent->returnOfSaleId, $movement);
        }
        // Any other increase (a return without "traceability", a manual
        // adjustment up) stays "sin lote": nothing to write.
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

    public function tracesSales(): bool
    {
        return $this->tenants->hasFeature('batches.traceability');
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
     * What a sale may take right now: the sellable units minus those that credits in "Reservado" hold for their
     * client. The single answer for the POS, quotes and credits.
     */
    public function available(Product $product): int
    {
        return self::netOfReserved($this->sellable($product), $product);
    }

    /**
     * Why the stock of a locked product cannot go down to $newStock: it would leave fewer sellable units than credits in
     * "Reservado" hold. Units that could never be sold (expired lots) may always go, so writing them off is allowed
     * while the good units cover what is held, or when the withdrawal takes no good unit.
     */
    public function withdrawalError(Product $locked, int $newStock): ?string
    {
        $held = (int) $locked->reserved_stock;
        if ($held <= 0 || $newStock >= $locked->stock || $locked->isService()) {
            return null;
        }

        $after = clone $locked;
        $after->stock = $newStock;
        $sellableAfter = $this->sellable($after);

        if ($sellableAfter >= $held || $sellableAfter >= $this->sellable($locked)) {
            return null;
        }

        return StockMovement::heldByCreditsMessage($newStock, $held);
    }

    public static function netOfReserved(int $sellable, Product $product): int
    {
        return max(0, $sellable - $product->heldByCredits());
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
    private function consumeSellable(Product $product, int $quantity, StockMovement $movement, ?int $saleId): void
    {
        $lots = $this->lotsInOrder($product);
        $expired = $lots->filter(fn (ProductBatch $lot) => $lot->isExpired());
        $sellable = $movement->previous_stock - (int) $expired->sum('quantity_remaining');

        if ($quantity > $sellable) {
            throw new \RuntimeException(
                $expired->sum('quantity_remaining') > 0
                    ? "{$product->name}: solo hay ".max(0, $sellable).' sin vencer. Las unidades de lotes vencidos no se pueden vender.'
                    : $product->insufficientStockMessage(max(0, $sellable), mentionHeld: false)
            );
        }

        foreach ($lots->reject(fn (ProductBatch $lot) => $lot->isExpired()) as $lot) {
            if ($quantity <= 0) {
                return;
            }

            $taken = min($quantity, $lot->quantity_remaining);
            $lot->decrement('quantity_remaining', $taken);
            $this->log($lot, -$taken, BatchMovement::TYPE_CONSUMPTION, $movement, $saleId);
            $quantity -= $taken;
        }
    }

    /**
     * Takes units out of the one lot the user picked (option "write_off").
     * Fails — rolling back the caller's transaction — when the lot, once
     * reconciled, holds fewer units than asked.
     */
    private function writeOff(Product $product, int $quantity, BatchIntent $intent, StockMovement $movement): void
    {
        $lot = ProductBatch::query()->where('product_id', $product->id)->whereKey($intent->lotId)->lockForUpdate()->first();

        if (! $lot || $lot->quantity_remaining < $quantity) {
            throw new \RuntimeException('El lote '.($lot->batch_number ?? '').' solo tiene '.($lot->quantity_remaining ?? 0).' unidades.');
        }

        $lot->decrement('quantity_remaining', $quantity);
        $this->log($lot, -$quantity, BatchMovement::TYPE_WRITE_OFF, $movement, reason: $intent->reason, destination: $intent->destination);
    }

    /**
     * Puts the units of a returned or cancelled sale back into the lots they
     * were sold from, last lot first, never more than the sale still holds
     * from each lot. What the sale's entries cannot cover stays "sin lote".
     */
    private function returnToSaleLots(Product $product, int $quantity, int $saleId, StockMovement $movement): void
    {
        $entries = BatchMovement::query()
            ->where('sale_id', $saleId)
            ->where('product_id', $product->id)
            ->whereIn('type', [BatchMovement::TYPE_CONSUMPTION, BatchMovement::TYPE_RETURN])
            ->orderByDesc('id')
            // A locking read sees the latest committed returns, not the
            // caller's older REPEATABLE READ snapshot (same reason as reconcile()).
            ->lockForUpdate()
            ->get(['id', 'product_batch_id', 'type', 'quantity']);

        // Consumption entries are negative and returns positive: what is
        // still out of each lot is minus their sum. Keys keep the order of
        // the most recent entry, so the last lot sold from comes back first.
        $outstanding = $entries->groupBy('product_batch_id')
            ->map(fn ($lotEntries) => -(int) $lotEntries->sum('quantity'))
            ->filter(fn (int $units) => $units > 0);

        if ($outstanding->isEmpty()) {
            return;
        }

        $lots = ProductBatch::query()->whereIn('id', $outstanding->keys())->lockForUpdate()->get()->keyBy('id');

        foreach ($outstanding as $lotId => $units) {
            $lot = $lots->get($lotId);
            if ($quantity <= 0 || ! $lot) {
                continue;
            }

            $given = min($quantity, $units);
            $lot->increment('quantity_remaining', $given);
            $this->log($lot, $given, BatchMovement::TYPE_RETURN, $movement, $saleId);
            $quantity -= $given;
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
    private function consume(Product $product, int $quantity, string $type, ?StockMovement $movement, ?bool $fefo = null, ?int $saleId = null): void
    {
        foreach ($this->lotsInOrder($product, $fefo) as $lot) {
            if ($quantity <= 0) {
                return;
            }

            $taken = min($quantity, $lot->quantity_remaining);
            $lot->decrement('quantity_remaining', $taken);
            $this->log($lot, -$taken, $type, $movement, $saleId);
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
            if ($intent->expiresAt === null && $this->expiryRequired()) {
                throw ValidationException::withMessages(['expires_at' => trans('validation.required', ['attribute' => 'fecha de vencimiento'])]);
            }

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

    private function log(
        ProductBatch $lot,
        int $quantity,
        string $type,
        ?StockMovement $movement,
        ?int $saleId = null,
        ?string $reason = null,
        ?string $destination = null,
    ): void {
        BatchMovement::create([
            'product_batch_id' => $lot->id,
            'product_id' => $lot->product_id,
            'stock_movement_id' => $movement?->id,
            'sale_id' => $saleId,
            'user_id' => $movement?->user_id,
            'type' => $type,
            'quantity' => $quantity,
            'reason' => $reason,
            'destination' => $destination,
        ]);
    }
}
