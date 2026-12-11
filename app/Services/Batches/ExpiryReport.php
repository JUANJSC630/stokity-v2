<?php

namespace App\Services\Batches;

use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SaleProduct;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything the expiry screens show (optional "batches" module, option
 * "expiry_alerts"): each lot with stock left, its traffic-light band, what
 * it is worth at cost, whether it will sell before it expires at the
 * product's recent pace, and a concrete action — plus the totals per band
 * and the value expiring each of the next 12 months.
 */
class ExpiryReport
{
    /** Window of sales used to estimate how fast a product sells. */
    public const PACE_DAYS = 90;

    public function __construct(private ExpiryTrafficLight $light) {}

    /**
     * @param  array{band?: string|null, supplier?: int|null, search?: string|null, product?: int|null}  $filters
     * @return Collection<int, array<string, mixed>> rows, most urgent first
     */
    public function rows(User $user, array $filters = []): Collection
    {
        $today = today();
        $lots = $this->lots($user, $filters['supplier'] ?? null, $filters['search'] ?? null, $filters['product'] ?? null);
        $productIds = $lots->pluck('product_id')->unique()->values()->all();
        $pace = $this->dailyPace($productIds);
        // Sell-through always looks at every lot of the product: a supplier or
        // lot filter must not hide the lots that sell before the shown ones.
        $allLots = ($filters['supplier'] ?? null) || filled($filters['search'] ?? null)
            ? ProductBatch::query()->whereIn('product_id', $productIds)->where('quantity_remaining', '>', 0)->get(['id', 'product_id', 'expires_at', 'quantity_remaining'])
            : $lots;
        $unsold = $this->unsoldEstimate($allLots, $pace, $today);

        /** @var Collection<int, array<string, mixed>> $rows */
        $rows = $lots->map(function (ProductBatch $lot) use ($today, $pace, $unsold) {
            $light = $this->light->classify($lot, $today);
            $cost = (float) ($lot->unit_cost ?? $lot->product->purchase_price ?? 0);
            $weekly = round(($pace[$lot->product_id] ?? 0) * 7, 1);

            return [
                'id' => $lot->id,
                'product_id' => $lot->product_id,
                'product' => $lot->product->name,
                'batch_number' => $lot->batch_number,
                'supplier' => $lot->supplier?->name,
                'expires_at' => $lot->expires_at?->toDateString(),
                'band' => $light['band'],
                'days' => $light['days'],
                'remaining' => $lot->quantity_remaining,
                'value' => round($lot->quantity_remaining * $cost, 2),
                'weekly_pace' => $weekly,
                'unsold' => $unsold[$lot->id] ?? 0,
                'return_deadline' => $light['return_deadline']?->toDateString(),
                'action' => $this->action($light, $unsold[$lot->id] ?? 0, $today),
            ];
        });

        if (! empty($filters['band'])) {
            $rows = $rows->where('band', $filters['band']);
        }

        return $rows->sortBy(fn (array $row) => [$row['days'] === null ? PHP_INT_MAX : $row['days'], $row['product']])->values();
    }

    /**
     * Totals per band, plus the two follow-ups the band alone does not show.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, array{lots: int, units: int, value: float, returns_due: int, will_not_sell: int}|int>
     */
    public function summary(Collection $rows): array
    {
        $summary = [];
        foreach (ExpiryTrafficLight::BANDS as $band) {
            $inBand = $rows->where('band', $band);
            $summary[$band] = [
                'lots' => $inBand->count(),
                'units' => (int) $inBand->sum('remaining'),
                'value' => round((float) $inBand->sum('value'), 2),
                'returns_due' => $inBand->filter(fn (array $row) => $row['action']['type'] === 'return')->count(),
                'will_not_sell' => $band === ExpiryTrafficLight::EXPIRED ? 0 : $inBand->filter(fn (array $row) => $row['unsold'] > 0)->count(),
            ];
        }

        $summary['total'] = $rows->count();
        $summary['returns_due'] = $rows->filter(fn (array $row) => $row['action']['type'] === 'return')->count();
        $summary['will_not_sell'] = $rows->filter(fn (array $row) => $row['band'] !== ExpiryTrafficLight::EXPIRED && $row['unsold'] > 0)->count();

        return $summary;
    }

    /**
     * Value at cost expiring in each of the next 12 months, coloured by the
     * band a lot expiring mid-month falls in today.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{month: string, value: float, band: string}>
     */
    public function months(Collection $rows): array
    {
        $today = today();
        $rule = $this->light->thresholdsFor(null);
        $months = [];

        for ($i = 0; $i < 12; $i++) {
            $start = $today->copy()->startOfMonth()->addMonthsNoOverflow($i);
            $key = $start->format('Y-m');
            $value = $rows->filter(fn (array $row) => $row['expires_at'] !== null && $row['band'] !== ExpiryTrafficLight::EXPIRED && substr($row['expires_at'], 0, 7) === $key)->sum('value');
            $midMonth = max(0, (int) $today->diffInDays($start->copy()->day(15), false));

            $months[] = ['month' => $key, 'value' => round((float) $value, 2), 'band' => $this->light->bandFor($midMonth, $rule['red'], $rule['yellow'])];
        }

        return $months;
    }

    /**
     * The traffic light of each product for lists (catalog, POS): the lot
     * that expires first, the lot the next sale takes from (FEFO or FIFO,
     * skipping expired lots while "block_expired" is on) and how many units
     * are expired. One query for all the given products.
     *
     * @param  list<int>  $productIds
     * @param  array<int, int>  $stocks  product id => stock, to count expired units as reconciliation will leave them
     * @return array<int, array{band: string, days: int|null, next_batch: string|null, next_band: string|null, next_days: int|null, expired_units: int}>
     */
    public function badges(array $productIds, bool $fefo, bool $skipExpired, array $stocks = []): array
    {
        if ($productIds === []) {
            return [];
        }

        $today = today();
        $badges = [];

        $lots = ProductBatch::query()
            ->whereIn('product_id', $productIds)
            ->where('quantity_remaining', '>', 0)
            ->get(['id', 'product_id', 'batch_number', 'expires_at', 'supplier_id', 'quantity_remaining', 'received_at']);

        foreach ($lots->groupBy('product_id') as $productId => $productLots) {
            $dated = $productLots->filter(fn (ProductBatch $lot) => $lot->expires_at !== null);
            $first = $dated->sortBy(fn (ProductBatch $lot) => $lot->expires_at->timestamp)->first();
            $next = $productLots
                ->reject(fn (ProductBatch $lot) => $skipExpired && $lot->isExpired())
                ->sortBy(fn (ProductBatch $lot) => $fefo
                    ? [$lot->expires_at === null ? 1 : 0, $lot->expires_at->timestamp ?? 0, $lot->received_at->timestamp, $lot->id]
                    : [$lot->received_at->timestamp, $lot->id])
                ->first();

            $firstLight = $first ? $this->light->classify($first, $today) : null;
            $nextLight = $next ? $this->light->classify($next, $today) : null;

            $badges[$productId] = [
                'band' => $firstLight['band'] ?? ExpiryTrafficLight::NONE,
                'days' => $firstLight['days'] ?? null,
                'next_batch' => $next?->batch_number,
                'next_band' => $nextLight['band'] ?? null,
                'next_days' => $nextLight['days'] ?? null,
                'expired_units' => isset($stocks[$productId])
                    ? BatchLedger::expiredAfterReconcile($productLots, $stocks[$productId])
                    : (int) $productLots->filter(fn (ProductBatch $lot) => $lot->isExpired())->sum('quantity_remaining'),
            ];
        }

        return $badges;
    }

    /**
     * Ids of the products whose first-expiring lot is in the band.
     *
     * @return list<int>
     */
    public function productIdsInBand(string $band): array
    {
        $ids = ProductBatch::query()->where('quantity_remaining', '>', 0)->distinct()->pluck('product_id')->all();

        return array_keys(array_filter($this->badges($ids, false, false), fn (array $badge) => $badge['band'] === $band));
    }

    /**
     * @return Collection<int, ProductBatch>
     */
    private function lots(User $user, ?int $supplierId, ?string $search, ?int $productId = null): Collection
    {
        return ProductBatch::query()
            ->where('quantity_remaining', '>', 0)
            ->when($productId, fn (Builder $q) => $q->where('product_id', $productId))
            ->whereHas('product', fn (Builder $product) => $product->when(
                $user->isRestrictedToOwnBranch(),
                fn (Builder $q) => $q->where('branch_id', $user->branch_id),
            ))
            ->when(filled($search), fn (Builder $q) => $q->where(fn (Builder $match) => $match
                ->where('batch_number', 'like', "%{$search}%")
                ->orWhereHas('product', fn (Builder $product) => $product
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%"))))
            ->when($supplierId, fn (Builder $q) => $q->where('supplier_id', $supplierId))
            ->with(['product:id,name,purchase_price,branch_id', 'supplier:id,name'])
            ->get();
    }

    /**
     * Units sold per day over the last PACE_DAYS days, per product.
     *
     * @param  list<int>  $productIds
     * @return array<int, float>
     */
    private function dailyPace(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return SaleProduct::query()
            ->whereIn('sale_products.product_id', $productIds)
            ->whereHas('sale', fn (Builder $sale) => $sale->where('status', 'completed')->where('created_at', '>=', now()->subDays(self::PACE_DAYS)))
            ->selectRaw('product_id, SUM(quantity) as units')
            ->groupBy('product_id')
            ->pluck('units', 'product_id')
            ->map(fn ($units) => (float) $units / self::PACE_DAYS)
            ->all();
    }

    /**
     * Units of each lot that will likely still be on the shelf when it
     * expires: the product's lots sell in expiry order at its daily pace,
     * so a lot only gets what is left after the lots expiring before it.
     *
     * @param  Collection<int, ProductBatch>  $lots
     * @param  array<int, float>  $pace
     * @return array<int, int> lot id => units
     */
    private function unsoldEstimate(Collection $lots, array $pace, Carbon $today): array
    {
        $unsold = [];

        foreach ($lots->groupBy('product_id') as $productId => $productLots) {
            // Units the earlier-expiring lots will actually sell. What a lot
            // leaves unsold dies with it (expired lots are not sold), so it
            // never takes demand away from the lots after it.
            $sold = 0;
            $ordered = $productLots->sortBy(fn (ProductBatch $lot) => $lot->expires_at->timestamp ?? PHP_INT_MAX);

            foreach ($ordered as $lot) {
                if ($lot->expires_at === null) {
                    continue;
                }

                $days = (int) $today->diffInDays($lot->expires_at, false);
                if ($days < 0) {
                    $unsold[$lot->id] = $lot->quantity_remaining;

                    continue;
                }

                $demand = (int) floor(($pace[$productId] ?? 0) * $days);
                $sells = min($lot->quantity_remaining, max(0, $demand - $sold));
                $unsold[$lot->id] = $lot->quantity_remaining - $sells;
                $sold += $sells;
            }
        }

        return $unsold;
    }

    /**
     * The concrete next step for a lot.
     *
     * @param  array{band: string, days: int|null, return_deadline: Carbon|null}  $light
     * @return array{type: string, deadline: string|null}
     */
    private function action(array $light, int $unsold, Carbon $today): array
    {
        $deadline = $light['return_deadline'];

        return match (true) {
            $light['band'] === ExpiryTrafficLight::EXPIRED => ['type' => 'withdraw', 'deadline' => null],
            in_array($light['band'], [ExpiryTrafficLight::RED, ExpiryTrafficLight::YELLOW], true) && $unsold > 0 && $deadline !== null && $deadline->gte($today) => ['type' => 'return', 'deadline' => $deadline->toDateString()],
            in_array($light['band'], [ExpiryTrafficLight::RED, ExpiryTrafficLight::YELLOW], true) && $unsold > 0 && $deadline !== null => ['type' => 'return_late', 'deadline' => $deadline->toDateString()],
            in_array($light['band'], [ExpiryTrafficLight::RED, ExpiryTrafficLight::YELLOW], true) && $unsold > 0 => ['type' => 'push_sales', 'deadline' => null],
            $light['band'] === ExpiryTrafficLight::RED => ['type' => 'sell_first', 'deadline' => null],
            $light['band'] === ExpiryTrafficLight::YELLOW => ['type' => 'watch', 'deadline' => null],
            $light['band'] === ExpiryTrafficLight::GREEN && $unsold > 0 => ['type' => 'watch_pace', 'deadline' => null],
            default => ['type' => 'none', 'deadline' => null],
        };
    }
}
