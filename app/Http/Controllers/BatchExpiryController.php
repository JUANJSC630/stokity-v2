<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Services\Batches\ExpiryReport;
use App\Services\Batches\ExpiryTrafficLight;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The expiry traffic light of the optional "batches" module (option
 * "expiry_alerts"): the "Vencimientos" page, its CSV and the printable list
 * for the monthly shelf review. Routes are gated by module:batches.expiry_alerts
 * and can:batches.view (routes/batches.php).
 */
class BatchExpiryController extends Controller
{
    private const BAND_LABELS = [
        ExpiryTrafficLight::EXPIRED => 'Vencido',
        ExpiryTrafficLight::RED => 'Rojo',
        ExpiryTrafficLight::YELLOW => 'Amarillo',
        ExpiryTrafficLight::GREEN => 'Verde',
    ];

    public function __construct(
        private ExpiryReport $report,
        private ExpiryTrafficLight $light,
    ) {}

    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        $all = $this->report->rows($request->user(), ['supplier' => $filters['supplier'], 'search' => $filters['search']]);
        $rows = $filters['band'] ? $all->where('band', $filters['band'])->values() : $all;

        return Inertia::render('batches/expiring', [
            'rows' => $rows->take(300)->values(),
            'truncated' => $rows->count() > 300,
            'summary' => $this->report->summary($all),
            'months' => $this->report->months($all),
            'thresholds' => $this->light->thresholdsFor(null),
            'suppliers' => Supplier::query()
                ->when($request->user()->isRestrictedToOwnBranch(), fn ($q) => $q->where('branch_id', $request->user()->branch_id))
                ->orderBy('name')
                ->get(['id', 'name']),
            'filters' => $filters,
            'today' => today()->toDateString(),
        ]);
    }

    public function export(Request $request, ReportExportService $export): StreamedResponse
    {
        $filters = $this->filters($request);
        $rows = $this->report->rows($request->user(), $filters);

        return $export->streamRows(
            'vencimientos-'.today()->format('Y-m-d').'.csv',
            ['Producto', 'Lote', 'Proveedor', 'Vence', 'Días', 'Semáforo', 'Quedan', 'Valor a costo', 'Ventas por semana', 'No alcanzarán a venderse', 'Devolver antes de'],
            $rows->map(fn (array $row) => [
                $row['product'], $row['batch_number'], $row['supplier'], $row['expires_at'], $row['days'],
                self::BAND_LABELS[$row['band']] ?? 'Sin fecha', $row['remaining'], $row['value'], $row['weekly_pace'], $row['unsold'], $row['return_deadline'],
            ]),
        );
    }

    /**
     * Printable list for the monthly shelf review: lots to withdraw and to
     * label red or yellow, grouped and with a box to tick.
     */
    public function shelf(Request $request): Response
    {
        $rows = $this->report->rows($request->user(), ['supplier' => $this->filters($request)['supplier']]);

        return Inertia::render('batches/shelf-list', [
            'groups' => collect([ExpiryTrafficLight::EXPIRED, ExpiryTrafficLight::RED, ExpiryTrafficLight::YELLOW])
                ->map(fn (string $band) => ['band' => $band, 'rows' => $this->forShelf($rows->where('band', $band))])
                ->values(),
            'today' => today()->toDateString(),
        ]);
    }

    /**
     * @return array{band: string|null, supplier: int|null, search: string|null}
     */
    private function filters(Request $request): array
    {
        $validated = $request->validate([
            'band' => ['nullable', Rule::in(ExpiryTrafficLight::BANDS)],
            'supplier' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        return [
            'band' => $validated['band'] ?? null,
            'supplier' => isset($validated['supplier']) ? (int) $validated['supplier'] : null,
            'search' => $validated['search'] ?? null,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function forShelf(Collection $rows): array
    {
        return $rows->sortBy(['product', 'expires_at'])
            ->map(fn (array $row) => collect($row)->only(['id', 'product', 'batch_number', 'supplier', 'expires_at', 'days', 'remaining', 'action'])->all())
            ->values()
            ->all();
    }
}
