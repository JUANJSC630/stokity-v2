<?php

namespace App\Services\Batches;

use App\Models\Product;
use App\Models\ProductBatch;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The lot number and expiry date typed when goods come in (a stock movement
 * or the opening stock of a new product), while the optional "batches"
 * module is on and the user may register lots. A lot always carries its
 * expiry date in a business that manages medicines; goods entered without a
 * lot number are never asked for one.
 */
class LotIntake
{
    public function __construct(private BatchLedger $ledger) {}

    public function enabledFor(Request $request): bool
    {
        return $this->ledger->enabled() && (bool) $request->user()?->can('batches.manage');
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(Request $request, bool $recordsLot): array
    {
        if (! $this->enabledFor($request)) {
            return [];
        }

        return [
            'batch_number' => ['nullable', 'string', 'max:64'],
            'expires_at' => [
                Rule::requiredIf(fn () => $recordsLot && $this->expiryRequired() && $this->hasValidLotNumber($request) && ! $this->isLegacyDatelessLot($request)),
                'nullable', 'date', 'after_or_equal:2000-01-01',
            ],
            'confirm_lot' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Whether a lot must carry its expiry date in this business (one rule, kept by the ledger).
     */
    public function expiryRequired(): bool
    {
        return $this->ledger->expiryRequired();
    }

    /**
     * Whether a new product's opening stock is entered as a lot: only a
     * product (not a service) that starts with at least one unit. The request
     * and the controller both ask this with their own copy of the values.
     */
    public function recordsOpeningLot(mixed $type, mixed $stock): bool
    {
        return strtolower(trim((string) $type)) !== 'servicio' && is_numeric($stock) && (float) $stock >= 1;
    }

    /**
     * Units may still be added to a lot that was created without a date before
     * the date became mandatory; no date is invented for it.
     */
    private function isLegacyDatelessLot(Request $request): bool
    {
        return $request->filled('product_id') && ProductBatch::query()
            ->where('product_id', $request->input('product_id'))
            ->where('batch_number', trim((string) $request->input('batch_number')))
            ->whereNull('expires_at')
            ->exists();
    }

    private function hasValidLotNumber(Request $request): bool
    {
        $number = $request->input('batch_number');

        return is_string($number) && filled($number) && mb_strlen($number) <= 64;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['batch_number' => 'lote', 'expires_at' => 'fecha de vencimiento'];
    }

    /**
     * The lot the validated request asks for, or null when it has none. A lot
     * that looks like a mistake fails as "lot_warning" until the user confirms
     * it by sending "confirm_lot": either may be right (expired goods received
     * to give them back, a first entry with the wrong date).
     */
    public function receipt(Request $request, ?Product $product = null): ?BatchIntent
    {
        if (! $this->enabledFor($request) || blank($request->input('batch_number'))) {
            return null;
        }

        $intent = BatchIntent::receipt($request->input('batch_number'), $request->input('expires_at'));

        if (! $intent->isReceipt()) {
            return null;
        }

        $warnings = array_filter([$this->expiredWarning($intent), $this->otherDateWarning($intent, $product)]);

        if ($warnings !== [] && ! $request->boolean('confirm_lot')) {
            throw ValidationException::withMessages(['lot_warning' => implode(' ', $warnings)]);
        }

        return $intent;
    }

    private function expiredWarning(BatchIntent $intent): ?string
    {
        if ($intent->expiresAt === null || ! Carbon::parse($intent->expiresAt)->lt(today())) {
            return null;
        }

        return "El lote {$intent->batchNumber} ya venció el ".Carbon::parse($intent->expiresAt)->format('d/m/Y').'.';
    }

    private function otherDateWarning(BatchIntent $intent, ?Product $product): ?string
    {
        $lots = $product === null ? collect() : ProductBatch::query()
            ->where('product_id', $product->id)
            ->where('batch_number', $intent->batchNumber)
            ->orderBy('expires_at')
            ->get(['id', 'expires_at']);

        if ($lots->isEmpty() || $lots->contains(fn (ProductBatch $lot) => $lot->expires_at?->toDateString() === $intent->expiresAt)) {
            return null;
        }

        $dates = $lots->map(fn (ProductBatch $lot) => $lot->expires_at?->format('d/m/Y') ?? 'sin fecha')->unique()->implode(', ');

        return "Este producto ya tiene el lote {$intent->batchNumber} con otro vencimiento: {$dates}.";
    }
}
