<?php

namespace App\Http\Controllers;

use App\Models\ControlledDispensing;
use App\Services\ReportExportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The register of controlled products that were handed over (optional "controlled_drugs" module). Read only: entries are
 * written by the sale. Gated by module:controlled_drugs and can:controlled_drugs.view_register.
 */
class ControlledDispensingController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        return Inertia::render('controlled-drugs/register', [
            'entries' => $this->entries($request, $filters)
                ->with(['sale:id,code,status,deleted_at', 'user:id,name', 'branch:id,name'])
                ->paginate(self::PER_PAGE)
                ->withQueryString()
                ->through(fn (ControlledDispensing $entry) => [
                    'id' => $entry->id,
                    'dispensed_at' => $entry->dispensed_at->toIso8601String(),
                    'product' => $entry->product_name,
                    'lots' => $entry->lots ?? [],
                    'quantity' => $entry->quantity,
                    'returned' => $entry->returned_quantity,
                    'annulled_at' => $entry->annulled_at?->toIso8601String(),
                    'patient' => $entry->patient_name,
                    'document' => $entry->patient_document,
                    'prescription' => $entry->prescription_number,
                    'prescriber' => $entry->prescriber_name,
                    'sale' => ['id' => $entry->sale_id, 'code' => $entry->sale_code, 'deleted' => $entry->sale === null || $entry->sale->trashed()],
                    'user' => $entry->user?->name,
                    'branch' => $entry->branch?->name,
                ]),
            'filters' => $filters,
        ]);
    }

    public function export(Request $request, ReportExportService $export): StreamedResponse
    {
        $rows = $this->entries($request, $this->filters($request))->with(['user:id,name', 'branch:id,name'])->lazy();

        return $export->streamRows(
            'control-especial-'.today()->format('Y-m-d').'.csv',
            ['Fecha', 'Sucursal', 'Producto', 'Lotes', 'Cantidad', 'Devuelto', 'Cliente', 'Documento', 'Fórmula', 'Formulado por', 'Venta', 'Entregado por', 'Venta eliminada el'],
            $rows->map(fn (ControlledDispensing $entry) => [
                $entry->dispensed_at->format('Y-m-d H:i'), $entry->branch?->name, $entry->product_name,
                collect($entry->lots)->map(fn (array $lot) => "{$lot['batch_number']} × {$lot['quantity']}")->join(', '),
                $entry->quantity, $entry->returned_quantity, $entry->patient_name, $entry->patient_document,
                $entry->prescription_number, $entry->prescriber_name, $entry->sale_code, $entry->user?->name, $entry->annulled_at?->format('Y-m-d H:i'),
            ]),
        );
    }

    /** @return array{search: string|null, date_from: string|null, date_to: string|null} */
    private function filters(Request $request): array
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return ['search' => $filters['search'] ?? null, 'date_from' => $filters['date_from'] ?? null, 'date_to' => $filters['date_to'] ?? null];
    }

    /**
     * @param  array{search: string|null, date_from: string|null, date_to: string|null}  $filters
     * @return Builder<ControlledDispensing>
     */
    private function entries(Request $request, array $filters): Builder
    {
        $user = $request->user();

        return ControlledDispensing::query()
            // A user limited to a branch but without one sees nothing.
            ->when($user->isRestrictedToOwnBranch(), fn (Builder $query) => $query->where('branch_id', $user->branch_id ?? 0))
            ->when($filters['date_from'], fn (Builder $query, string $date) => $query->whereDate('dispensed_at', '>=', $date))
            ->when($filters['date_to'], fn (Builder $query, string $date) => $query->whereDate('dispensed_at', '<=', $date))
            ->when($filters['search'], function (Builder $query, string $search) {
                // "!" is the escape character: unlike a backslash it means the same in MySQL and in SQLite.
                $like = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(function (Builder $query) use ($like) {
                    foreach (['product_name', 'patient_name', 'patient_document', 'prescription_number', 'sale_code'] as $column) {
                        $query->orWhereRaw("{$column} like ? escape '!'", [$like]);
                    }
                });
            })
            ->latest('dispensed_at')
            ->latest('id');
    }
}
