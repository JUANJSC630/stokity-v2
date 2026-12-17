<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A box or blister of a product and how many units it holds (optional
 * "presentations" module). Stock, prices and sales stay in units: a
 * presentation only converts a quantity, on receiving goods or in the POS.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $product_id
 * @property string $name
 * @property int $units
 * @property string|null $barcode
 * @property int $sort_order
 */
class ProductPresentation extends Model
{
    /** @use HasFactory<\Database\Factories\ProductPresentationFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'product_id',
        'name',
        'units',
        'barcode',
        'sort_order',
    ];

    protected $casts = [
        'units' => 'integer',
        'sort_order' => 'integer',
    ];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
