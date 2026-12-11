<?php

namespace App\Services\Batches;

/**
 * What a caller of StockMovementService::record() knows about lots for one
 * movement. Without an intent the ledger applies its default rule (consume
 * lots in order on the way out, "sin lote" on the way in).
 */
final class BatchIntent
{
    public function __construct(
        public readonly ?string $batchNumber = null,
        public readonly ?string $expiresAt = null,
    ) {}

    /** Incoming goods under a lot number and an optional expiry date (Y-m-d). */
    public static function receipt(string $batchNumber, ?string $expiresAt): self
    {
        return new self(trim($batchNumber), $expiresAt);
    }

    public function isReceipt(): bool
    {
        return $this->batchNumber !== null && $this->batchNumber !== '';
    }
}
