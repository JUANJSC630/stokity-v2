<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Tenant;
use App\Services\Batches\BatchLedger;
use App\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Brings every lot back in line with its product's stock for tenants that
 * have the optional "batches" module on: when stock went down while the
 * module was off, the difference is taken from the lots that expire first
 * (decided in PLAN-MODULOS-DROGUERIA). The ledger also does this lazily the
 * next time a product's stock moves; this command does it for all at once.
 */
class ReconcileBatches extends Command
{
    protected $signature = 'batches:reconcile
                            {--tenant= : Only this tenant ID; omit for every tenant with the module on}';

    protected $description = 'Take from the lots whatever stock was sold while the batches module was off';

    public function handle(TenantManager $tenants, BatchLedger $ledger): int
    {
        $query = Tenant::query()->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id));
        $total = 0;

        foreach ($query->get() as $tenant) {
            if (! $tenant->hasFeature('batches')) {
                continue;
            }

            $total += $tenants->runAs($tenant, function () use ($ledger) {
                $units = 0;
                $productIds = ProductBatch::query()->where('quantity_remaining', '>', 0)->distinct()->pluck('product_id');

                foreach ($productIds as $productId) {
                    $units += DB::transaction(function () use ($ledger, $productId) {
                        $product = Product::query()->lockForUpdate()->find($productId);

                        return $product ? $ledger->reconcile($product, $product->stock) : 0;
                    });
                }

                return $units;
            });
        }

        $this->info("Unidades conciliadas: {$total}.");

        return self::SUCCESS;
    }
}
