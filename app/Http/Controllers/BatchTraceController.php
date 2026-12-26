<?php

namespace App\Http\Controllers;

use App\Models\BatchMovement;
use App\Models\ProductBatch;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "¿Qué ventas tocaron el lote X?" (optional "batches" module, option
 * "traceability"): for a recall, every sale each matching lot went into,
 * with what was sold and returned. Gated by module:batches.traceability
 * and can:batches.view (routes/batches.php), plus sales.view here.
 */
class BatchTraceController extends Controller
{
    private const MAX_LOTS = 20;

    /** Document of the generic "Consumidor Final" client every tenant is provisioned with (TenantProvisioner). */
    private const WALK_IN_DOCUMENT = '0000000000';

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->can('sales.view'), 403, 'No tienes permiso para ver ventas.');

        $search = mb_substr(trim((string) $request->query('search', '')), 0, 64);
        $restricted = $user->isRestrictedToOwnBranch();

        $lots = $search === '' ? new EloquentCollection : ProductBatch::query()
            // A product deleted after selling out keeps its lots: a recall must still find them.
            ->with(['product' => fn ($q) => $q->withTrashed()->select('id', 'name'), 'supplier:id,name'])
            // "!" as an explicit escape character: SQLite has no default one, MySQL's is "\\".
            ->whereRaw("batch_number like ? escape '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%'])
            ->whereHas('product', fn ($q) => $q->withTrashed()->when($restricted, fn ($q) => $q->where('branch_id', $user->branch_id)))
            ->orderBy('batch_number')
            ->orderBy('expires_at')
            ->limit(self::MAX_LOTS + 1)
            ->get();

        $truncated = $lots->count() > self::MAX_LOTS;
        $lots = $lots->take(self::MAX_LOTS);

        $entries = BatchMovement::query()
            ->whereIn('product_batch_id', $lots->pluck('id'))
            ->whereNotNull('sale_id')
            ->whereIn('type', [BatchMovement::TYPE_CONSUMPTION, BatchMovement::TYPE_RETURN])
            ->selectRaw(
                'product_batch_id, sale_id, '
                .'-SUM(CASE WHEN type = ? THEN quantity ELSE 0 END) as sold, '
                .'SUM(CASE WHEN type = ? THEN quantity ELSE 0 END) as returned',
                [BatchMovement::TYPE_CONSUMPTION, BatchMovement::TYPE_RETURN],
            )
            ->groupBy('product_batch_id', 'sale_id')
            ->get();

        $otherExits = BatchMovement::query()
            ->with('stockMovement:id,type,notes,movement_date')
            ->whereIn('product_batch_id', $lots->pluck('id'))
            ->whereNull('sale_id')
            ->where('quantity', '<', 0)
            ->orderByDesc('id')
            ->get();

        $sales = Sale::withTrashed()
            ->with('client:id,name,phone,document')
            ->whereIn('id', $entries->pluck('sale_id')->unique())
            ->when($restricted, fn ($q) => $q->where('branch_id', $user->branch_id))
            ->get(['id', 'code', 'date', 'status', 'client_id', 'deleted_at'])
            ->keyBy('id');

        $showsPhone = $user->can('clients.view');

        return Inertia::render('batches/trace', [
            'search' => $search,
            'truncated' => $truncated,
            'lots' => $lots->map(fn (ProductBatch $lot) => [
                'id' => $lot->id,
                'batch_number' => $lot->batch_number,
                'product_id' => $lot->product_id,
                'product' => $lot->product->name ?? 'Producto eliminado',
                'supplier' => $lot->supplier?->name,
                'expires_at' => $lot->expires_at?->toDateString(),
                'received' => $lot->quantity_received,
                'remaining' => $lot->quantity_remaining,
                'other_exits' => $otherExits->where('product_batch_id', $lot->id)->map(fn (BatchMovement $exit) => $this->otherExit($exit))->values()->all(),
                'sales' => $entries->where('product_batch_id', $lot->id)
                    ->filter(fn (BatchMovement $entry) => $sales->has($entry->sale_id))
                    ->map(function (BatchMovement $entry) use ($sales, $showsPhone) {
                        $sale = $sales->get($entry->sale_id);
                        // A walk-in sale has no one to contact in a recall.
                        $client = $sale->client?->document === self::WALK_IN_DOCUMENT ? null : $sale->client;

                        return [
                            'id' => $sale->id,
                            'code' => $sale->code,
                            'date' => $sale->date->format('Y-m-d'),
                            'status' => $sale->status,
                            'deleted' => $sale->deleted_at !== null,
                            'client_id' => $client?->id,
                            'client' => $client?->name,
                            'phone' => $showsPhone ? $client?->phone : null,
                            'sold' => (int) $entry->getAttribute('sold'),
                            'returned' => (int) $entry->getAttribute('returned'),
                        ];
                    })
                    ->sortBy([['date', 'desc'], ['id', 'desc']])
                    ->values()
                    ->all(),
            ])->values()->all(),
        ]);
    }

    /**
     * Units that left a lot without a sale: a write-off, a return to the
     * supplier, a manual withdrawal or an adjustment.
     *
     * @return array{id: int, date: string, label: string, detail: string|null, quantity: int}
     */
    private function otherExit(BatchMovement $exit): array
    {
        $movement = $exit->stockMovement;

        return [
            'id' => $exit->id,
            'date' => ($movement->movement_date ?? $exit->created_at)->format('Y-m-d'),
            'label' => $exit->type === BatchMovement::TYPE_RECONCILIATION ? 'Conciliación con el stock' : ($movement->type_label ?? 'Salida'),
            'detail' => $exit->reason === null ? $movement?->notes : implode(' · ', [
                BatchMovement::REASONS[$exit->reason] ?? $exit->reason,
                BatchMovement::DESTINATIONS[$exit->destination] ?? $exit->destination,
            ]),
            'quantity' => -$exit->quantity,
        ];
    }
}
