<?php

namespace App\Services\Credit\Strategies;

use App\Models\CashSession;
use App\Models\CreditSale;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\Batches\BatchIntent;
use App\Services\ControlledDispensingService;
use App\Services\StockMovementService;
use App\Support\VatMath;

/**
 * Strategy for Layaway and Hold credit types.
 *
 * - Stock is RESERVED (not deducted) on creation.
 * - Sale is created only when the credit is fully paid.
 * - Cancellation releases reserved stock.
 */
class DeferredSaleStrategy implements CreditStrategyInterface
{
    public function __construct(private StockMovementService $stockMovements) {}

    public function createsImmediateSale(): bool
    {
        return false;
    }

    public function reservesStock(): bool
    {
        return true;
    }

    public function handleStockOnCreate(CreditSale $credit, User $user): void
    {
        foreach ($credit->items as $item) {
            $product = Product::lockForUpdate()->find($item->product_id);
            if ($product && ! $product->isService()) {
                $product->reserved_stock += $item->quantity;
                $product->save();
            }
        }
    }

    public function handleCompletion(CreditSale $credit, User $user): void
    {
        // It was put aside before the product was marked: a payment cannot ask for the prescription.
        app(ControlledDispensingService::class)->refuse(
            $credit->items->pluck('product_id')->all(),
            'este abono completaría la entrega sin fórmula médica. Cancela el separado y véndelo desde el punto de venta.',
        );

        // Generate sale code
        do {
            $code = now()->format('YmdHis').rand(1000, 9999);
        } while (Sale::withTrashed()->where('code', $code)->exists());

        // Find open cash session
        $session = CashSession::getOpenForUser($user->id, $credit->branch_id);

        // Create the sale
        $sale = Sale::create([
            'branch_id' => $credit->branch_id,
            'session_id' => $session?->id,
            'credit_sale_id' => $credit->id,
            'code' => $code,
            'client_id' => $credit->client_id,
            'seller_id' => $credit->seller_id,
            'tax' => 0,
            'prices_include_vat' => $credit->prices_include_vat,
            'discount_type' => 'none',
            'discount_value' => 0,
            'discount_amount' => 0,
            'net' => $credit->total_amount,
            'total' => $credit->total_amount,
            'amount_paid' => $credit->total_amount,
            'change_amount' => 0,
            'payment_method' => 'credito',
            'date' => now(),
            'status' => 'completed',
            'notes' => "Crédito #{$credit->code} completado",
        ]);

        // Recalculate tax and create sale products
        $totalTax = 0;
        $netCents = 0;
        $taxCents = 0;
        foreach ($credit->items as $item) {
            $product = Product::lockForUpdate()->find($item->product_id);
            $productTax = $product ? ($product->tax ?? 0) : 0;
            $amounts = VatMath::saleLine((bool) $credit->prices_include_vat, (float) $item->subtotal, (float) $productTax);
            $totalTax += $amounts['tax'];
            $netCents += $amounts['subtotal_cents'];
            $taxCents += $amounts['tax_cents'];

            $sale->saleProducts()->create([
                'product_id' => $item->product_id,
                'quantity' => $item->quantity,
                'price' => $item->unit_price,
                'purchase_price_snapshot' => $item->purchase_price_snapshot,
                'subtotal' => $amounts['subtotal'],
            ]);

            // Deduct real stock and release reservation
            if ($product && ! $product->isService()) {
                $previousStock = $product->stock;
                $product->stock -= $item->quantity;
                $product->reserved_stock = max(0, $product->reserved_stock - $item->quantity);
                $product->save();

                $this->stockMovements->record(
                    product: $product,
                    type: 'out',
                    quantity: $item->quantity,
                    previousStock: $previousStock,
                    newStock: $product->stock,
                    branchId: $credit->branch_id,
                    userId: $user->id,
                    reference: $sale->code,
                    notes: "Crédito #{$credit->code} completado — Venta #{$sale->code}",
                    batch: BatchIntent::sale($sale->id),
                );
            }
        }

        // Update sale tax and total
        $gross = $credit->prices_include_vat ? (float) $credit->total_amount : $credit->total_amount + $totalTax;
        $sale->update([
            'net' => $credit->prices_include_vat ? $netCents / 100 : $credit->total_amount,
            'tax' => $credit->prices_include_vat ? $taxCents / 100 : $totalTax,
            'total' => $gross,
            'amount_paid' => $gross,
        ]);

        // Link credit to sale
        $credit->sale_id = $sale->id;
        $credit->status = CreditSale::STATUS_COMPLETED;
        $credit->save();
    }

    public function handleCancellation(CreditSale $credit, User $user): void
    {
        // Release reserved stock
        foreach ($credit->items as $item) {
            $product = Product::lockForUpdate()->find($item->product_id);
            if ($product && ! $product->isService()) {
                $product->reserved_stock = max(0, $product->reserved_stock - $item->quantity);
                $product->save();
            }
        }

        $credit->status = CreditSale::STATUS_CANCELLED;
        $credit->save();
    }
}
