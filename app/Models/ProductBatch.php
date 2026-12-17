<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A lot of a product: how much of its stock came in under one lot number and
 * expiry date, and how much of that is left. Only maintained while the
 * tenant has the optional "batches" module on (App\Services\Batches\BatchLedger);
 * kept untouched while it is off.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $product_id
 * @property string $batch_number
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property int $quantity_received
 * @property int $quantity_remaining
 * @property string|null $unit_cost
 * @property int|null $supplier_id
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon $received_at
 */
class ProductBatch extends Model
{
    /** @use HasFactory<\Database\Factories\ProductBatchFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'product_id',
        'batch_number',
        'expires_at',
        'quantity_received',
        'quantity_remaining',
        'unit_cost',
        'supplier_id',
        'created_by',
        'received_at',
    ];

    protected $casts = [
        'expires_at' => 'date',
        'received_at' => 'datetime',
        'quantity_received' => 'integer',
        'quantity_remaining' => 'integer',
        'unit_cost' => 'decimal:2',
    ];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<BatchMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(BatchMovement::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lt(today());
    }
}
