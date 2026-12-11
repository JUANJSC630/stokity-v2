<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a lot's remaining quantity (append-only), linked to the
 * stock movement and sale that caused it.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $product_batch_id
 * @property int $product_id
 * @property int|null $stock_movement_id
 * @property int|null $sale_id
 * @property int|null $user_id
 * @property string $type One of the TYPE_* constants.
 * @property int $quantity Positive adds to the lot, negative takes from it.
 * @property string|null $notes
 * @property \Illuminate\Support\Carbon $created_at
 */
class BatchMovement extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const TYPE_RECEIPT = 'receipt';

    public const TYPE_CONSUMPTION = 'consumption';

    public const TYPE_RECONCILIATION = 'reconciliation';

    protected $fillable = [
        'product_batch_id',
        'product_id',
        'stock_movement_id',
        'sale_id',
        'user_id',
        'type',
        'quantity',
        'notes',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'created_at' => 'datetime',
    ];

    /** @return BelongsTo<ProductBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'product_batch_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
