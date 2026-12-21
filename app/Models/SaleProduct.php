<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $sale_id
 * @property int $product_id
 * @property int $quantity
 * @property float $price
 * @property float $subtotal
 * @property \App\Models\Sale $sale
 * @property \App\Models\Product|null $product
 */
class SaleProduct extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'sale_id',
        'product_id',
        'quantity',
        'price',
        'list_price',
        'purchase_price_snapshot',
        'subtotal',
    ];

    protected $casts = [
        'purchase_price_snapshot' => 'decimal:2',
        'list_price' => 'decimal:2',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
