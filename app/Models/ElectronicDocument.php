<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An invoice or credit note of a sale, sent to the DIAN through Factus.
 *
 * Status flow: queued → sending → validated, or back to queued with a
 * next_attempt_at when Factus or the DIAN could not answer, or rejected
 * when the DIAN refused it (the business fixes the data and resends).
 * document_key holds the CUFE of an invoice or the CUDE of a credit note.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $sale_id
 * @property int|null $sale_return_id
 * @property int|null $parent_id
 * @property string $kind
 * @property string $reference_code
 * @property string $status
 * @property string $environment
 * @property int|null $numbering_range_id
 * @property string|null $number
 * @property string|null $document_key
 * @property string|null $qr_url
 * @property string|null $issuer_nit
 * @property string|null $public_url
 * @property string $total
 * @property int $attempts
 * @property array<string, mixed>|null $last_error
 * @property array<string, mixed>|null $customer
 * @property \Illuminate\Support\Carbon|null $next_attempt_at
 * @property \Illuminate\Support\Carbon|null $validated_at
 */
class ElectronicDocument extends Model
{
    /** @use HasFactory<\Database\Factories\ElectronicDocumentFactory> */
    use BelongsToTenant, HasFactory;

    public const KIND_BILL = 'bill';

    public const KIND_CREDIT_NOTE = 'credit_note';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENDING = 'sending';

    public const STATUS_VALIDATED = 'validated';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'sale_id',
        'sale_return_id',
        'parent_id',
        'kind',
        'reference_code',
        'status',
        'environment',
        'numbering_range_id',
        'total',
    ];

    protected $casts = [
        'total' => 'decimal:2',
        'attempts' => 'integer',
        'last_error' => 'array',
        'customer' => 'array',
        'next_attempt_at' => 'datetime',
        'validated_at' => 'datetime',
    ];

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withTrashed();
    }

    /** @return BelongsTo<SaleReturn, $this> */
    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function isValidated(): bool
    {
        return $this->status === self::STATUS_VALIDATED;
    }
}
