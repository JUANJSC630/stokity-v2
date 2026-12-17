<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rule of the expiry traffic light (optional "batches" module, option
 * "expiry_alerts"): the business rule when supplier_id is null, otherwise
 * one supplier's. A null red/yellow value falls back to the business rule,
 * then to the system default. Only the super admin edits these.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $supplier_id
 * @property int|null $red_days
 * @property int|null $yellow_days
 * @property int|null $return_days How many days before expiry the supplier still takes returns.
 */
class ExpiryThreshold extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'supplier_id',
        'red_days',
        'yellow_days',
        'return_days',
    ];

    protected $casts = [
        'red_days' => 'integer',
        'yellow_days' => 'integer',
        'return_days' => 'integer',
    ];

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
