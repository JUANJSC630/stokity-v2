<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\InvalidatesReportCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A returned line: units and the money given back for them (refund_amount, see SaleRefunds).
 *
 * @property int $sale_return_id
 * @property int $product_id
 * @property int $quantity
 * @property string|null $effective_price
 * @property string|null $refund_amount
 */
class SaleReturnProduct extends Model
{
    use BelongsToTenant, HasFactory, InvalidatesReportCache;

    protected $fillable = [
        'sale_return_id',
        'product_id',
        'quantity',
        'effective_price',
        'refund_amount',
    ];

    /** @return BelongsTo<SaleReturn, $this> */
    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
