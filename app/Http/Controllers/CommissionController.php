<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Commissions\CommissionReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CommissionController extends Controller
{
    public function __construct(private readonly CommissionReport $report) {}

    /**
     * What each seller earned in a period (a fortnight by default). A seller sees only their own;
     * whoever may view everyone's can also narrow it to one seller.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $canViewAll = $user->can('commissions.view');
        abort_unless($canViewAll || $user->can('commissions.view_own'), 403, 'No tienes permiso para ver comisiones.');

        $today = CarbonImmutable::now('America/Bogota');
        $default = CommissionReport::fortnight($today);

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'seller_id' => ['nullable', 'integer'],
        ]);

        $from = $validated['from'] ?? $default['from'];
        $to = $validated['to'] ?? $default['to'];
        $sellerId = $canViewAll ? ($validated['seller_id'] ?? null) : $user->id;

        return Inertia::render('commissions/index', [
            'period' => ['from' => $from, 'to' => $to],
            'presets' => CommissionReport::presets($today),
            'report' => $this->report->between($from, $to, $sellerId),
            'canViewAll' => $canViewAll,
            'earners' => $canViewAll ? User::query()->where('earns_commission', true)->orderBy('name')->get(['id', 'name']) : [],
            'filters' => ['seller_id' => $sellerId],
        ]);
    }
}
