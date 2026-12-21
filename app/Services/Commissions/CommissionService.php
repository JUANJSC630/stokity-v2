<?php

namespace App\Services\Commissions;

use App\Models\Sale;
use App\Models\SaleProduct;
use App\Tenancy\TenantManager;

/**
 * What a sale line earns its seller, worked out once at the moment of the sale and kept on the line:
 * changing a product's percentage, or who earns commission, never rewrites what was already sold.
 *
 * The rules are the ones the pharmacy's administrator gave: the base is the list price (a discount does not
 * cost the seller), only products that carry no tax earn commission, and only the sellers marked as earners do.
 */
class CommissionService
{
    /** Whether the current business has the optional "commissions" module on (it fails closed). */
    public function enabled(): bool
    {
        return app(TenantManager::class)->get()?->hasFeature('commissions') ?? false;
    }

    /**
     * @return array{percent: float, amount: float}|null null when the line earns nothing
     */
    public function snapshot(SaleProduct $line): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $product = $line->product;

        if ($product === null) {
            return null;
        }

        $percent = (float) $product->commission_percent;

        if ($percent <= 0 || (float) $product->tax !== 0.0) {
            return null;
        }

        $sale = $line->sale ?? Sale::query()->find($line->sale_id);

        if (! $sale?->seller?->earns_commission) {
            return null;
        }

        return ['percent' => $percent, 'amount' => $this->amount($this->base($line), $percent)];
    }

    /** The list price times the units: what the seller's commission is a percentage of. */
    public function base(SaleProduct $line): float
    {
        return (float) ($line->list_price ?? $line->price) * (int) $line->quantity;
    }

    public function amount(float $base, float $percent): float
    {
        return round($base * $percent / 100, 2);
    }
}
