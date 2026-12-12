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
 * @property string|null $reason One of the REASONS keys (write-offs only).
 * @property string|null $destination One of the DESTINATIONS keys (write-offs only).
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

    /** Units of a sale coming back to the lot they left from (return or cancellation). */
    public const TYPE_RETURN = 'return';

    public const TYPE_WRITE_OFF = 'write_off';

    /** @var array<string, string> why a lot is written off */
    public const REASONS = [
        'expired' => 'Vencido',
        'damaged' => 'Dañado',
        'other' => 'Otro',
    ];

    /** @var array<string, string> where written-off units go, and the stock movement type they are recorded as */
    public const DESTINATIONS = [
        'supplier_return' => 'Devolución al proveedor',
        'write_off' => 'Desecho',
    ];

    protected $fillable = [
        'product_batch_id',
        'product_id',
        'stock_movement_id',
        'sale_id',
        'user_id',
        'type',
        'quantity',
        'reason',
        'destination',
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

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withTrashed();
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
