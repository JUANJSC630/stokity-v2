<?php

namespace App\Console\Commands;

use App\Models\StockMovement;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Manual withdrawals above the stock used to keep the quantity that was typed
 * (999 when only 58 units left), and adjustments kept the counted stock. This
 * recalculates the quantity of those movements from the stock before and
 * after, which were always right. Nothing else changes: not the product's
 * stock, not its lots.
 */
class RepairStockMovementQuantities extends Command
{
    use ConfirmableTrait;

    protected $signature = 'stock:repair-movement-quantities
                            {--dry-run : Only list what would change}
                            {--tenant= : Only this tenant ID; omit for every tenant}
                            {--force : Skip the confirmation in production}';

    protected $description = 'Recalculate stock movement quantities that do not match the change in stock';

    public function handle(): int
    {
        $summary = $this->mismatched()->toBase()
            ->selectRaw('tenant_id, type, COUNT(*) as movements, SUM(quantity) as stored, SUM(ABS(new_stock - previous_stock)) as actual')
            ->groupBy('tenant_id', 'type')
            ->orderBy('tenant_id')
            ->orderBy('type')
            ->get();

        if ($summary->isNotEmpty()) {
            $this->table(['Negocio', 'Tipo', 'Movimientos', 'Unidades guardadas', 'Unidades reales'], $summary->map(fn ($row) => (array) $row)->all());
        }

        if ($this->option('dry-run')) {
            $this->info('Movimientos por corregir: '.(int) $summary->sum('movements').'. No se cambió nada.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $repaired = $this->mismatched()->toBase()->update(['quantity' => DB::raw('ABS(new_stock - previous_stock)')]);
        $this->info("Movimientos corregidos: {$repaired}.");

        return self::SUCCESS;
    }

    /**
     * @return Builder<StockMovement>
     */
    private function mismatched(): Builder
    {
        return StockMovement::allTenants()
            ->whereRaw('quantity <> ABS(new_stock - previous_stock)')
            ->when($this->option('tenant'), fn (Builder $query, string $tenantId) => $query->where('tenant_id', $tenantId));
    }
}
