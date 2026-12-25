<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prescription / controlled-substance flags of a product, only used while
 * the tenant has the optional "controlled_drugs" module on (see
 * App\Services\ControlledDrugService). A prescription only warns at the POS; a
 * controlled product also asks for the client and the prescription. Kept when the module is switched off.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $product_id
 * @property bool $requires_prescription
 * @property bool $is_controlled
 */
class ProductControl extends Model
{
    /** @use HasFactory<\Database\Factories\ProductControlFactory> */
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'product_id',
        'requires_prescription',
        'is_controlled',
    ];

    protected $casts = [
        'requires_prescription' => 'boolean',
        'is_controlled' => 'boolean',
    ];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
