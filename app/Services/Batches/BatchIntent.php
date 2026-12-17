<?php

namespace App\Services\Batches;

use Illuminate\Support\Carbon;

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
        public readonly bool $isSale = false,
        public readonly ?int $saleId = null,
        public readonly ?int $returnOfSaleId = null,
        public readonly ?int $lotId = null,
        public readonly ?string $reason = null,
        public readonly ?string $destination = null,
    ) {}

    /**
     * Units leaving because they were sold (POS, pending sale completion,
     * credits): the only movements the "block_expired" option stops. The
     * sale is recorded on each lot entry so the lot can be traced later.
     */
    public static function sale(?int $saleId = null): self
    {
        return new self(isSale: true, saleId: $saleId);
    }

    /**
     * Units of a sale coming back (a return or a cancelled sale). With the
     * "traceability" option they go back to the lots they left from.
     */
    public static function saleReturn(int $saleId): self
    {
        return new self(returnOfSaleId: $saleId);
    }

    /**
     * Units taken out of one specific lot (option "write_off").
     */
    public static function writeOff(int $lotId, string $reason, string $destination): self
    {
        return new self(lotId: $lotId, reason: $reason, destination: $destination);
    }

    /**
     * Incoming goods under a lot number and an optional expiry date. The
     * date is normalized to Y-m-d so the same day written differently always
     * finds the same lot.
     */
    public static function receipt(string $batchNumber, ?string $expiresAt): self
    {
        return new self(trim($batchNumber), filled($expiresAt) ? Carbon::parse($expiresAt)->toDateString() : null);
    }

    public function isReceipt(): bool
    {
        return $this->batchNumber !== null && $this->batchNumber !== '';
    }
}
