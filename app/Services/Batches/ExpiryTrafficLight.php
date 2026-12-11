<?php

namespace App\Services\Batches;

use App\Models\ExpiryThreshold;
use App\Models\ProductBatch;
use App\Tenancy\TenantManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Classifies a lot into the expiry traffic light of the optional "batches"
 * module (option "expiry_alerts"): expired, red, yellow or green — or "none"
 * for a lot without an expiry date. The thresholds come from the lot's
 * supplier rule, then the business rule, then the system default
 * (decided in PLAN-MODULOS-DROGUERIA: red ≤ 60 days, yellow 61–120).
 */
class ExpiryTrafficLight
{
    public const EXPIRED = 'expired';

    public const RED = 'red';

    public const YELLOW = 'yellow';

    public const GREEN = 'green';

    public const NONE = 'none';

    /** Most urgent first. */
    public const BANDS = [self::EXPIRED, self::RED, self::YELLOW, self::GREEN];

    public const DEFAULT_RED_DAYS = 60;

    public const DEFAULT_YELLOW_DAYS = 120;

    /** @var Collection<string, ExpiryThreshold>|null keyed by supplier id ('' = business rule) */
    private ?Collection $rules = null;

    public function __construct(private TenantManager $tenants) {}

    public function enabled(): bool
    {
        return $this->tenants->hasFeature('batches.expiry_alerts');
    }

    /**
     * @return array{red: int, yellow: int, return_days: int|null}
     */
    public function thresholdsFor(?int $supplierId): array
    {
        $rules = $this->rules();
        $business = $rules->get('');
        $supplier = $supplierId !== null ? $rules->get((string) $supplierId) : null;

        $red = $supplier->red_days ?? $business->red_days ?? self::DEFAULT_RED_DAYS;
        $yellow = $supplier->yellow_days ?? $business->yellow_days ?? self::DEFAULT_YELLOW_DAYS;

        return ['red' => $red, 'yellow' => max($yellow, $red), 'return_days' => $supplier?->return_days];
    }

    /**
     * @return array{band: string, days: int|null, return_deadline: Carbon|null}
     */
    public function classify(ProductBatch $lot, ?Carbon $today = null): array
    {
        if ($lot->expires_at === null) {
            return ['band' => self::NONE, 'days' => null, 'return_deadline' => null];
        }

        $today ??= today();
        $days = (int) $today->diffInDays($lot->expires_at, false);
        $rule = $this->thresholdsFor($lot->supplier_id);

        return [
            'band' => $this->bandFor($days, $rule['red'], $rule['yellow']),
            'days' => $days,
            'return_deadline' => $rule['return_days'] !== null ? $lot->expires_at->copy()->subDays($rule['return_days']) : null,
        ];
    }

    public function bandFor(int $days, int $red, int $yellow): string
    {
        return match (true) {
            $days < 0 => self::EXPIRED,
            $days <= $red => self::RED,
            $days <= $yellow => self::YELLOW,
            default => self::GREEN,
        };
    }

    /** Forget the cached rules (after the super admin changes them). */
    public function flush(): void
    {
        $this->rules = null;
    }

    /** @return Collection<string, ExpiryThreshold> */
    private function rules(): Collection
    {
        return $this->rules ??= ExpiryThreshold::query()->get()->keyBy(fn (ExpiryThreshold $rule) => (string) $rule->supplier_id);
    }
}
