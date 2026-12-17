<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Medicine data of a product, only used while the tenant has the optional
 * "drug_info" module on (see App\Services\DrugInfoService). Kept when the
 * module is switched off, so turning it back on shows the same data.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $product_id
 * @property string|null $active_ingredients Free text; several are separated by commas.
 * @property string|null $concentration
 * @property string|null $dosage_form
 * @property string|null $laboratory
 * @property string|null $sanitary_registration Not validated against INVIMA.
 */
class ProductDrugInfo extends Model
{
    /** @use HasFactory<\Database\Factories\ProductDrugInfoFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'product_id',
        'active_ingredients',
        'concentration',
        'dosage_form',
        'laboratory',
        'sanitary_registration',
    ];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
