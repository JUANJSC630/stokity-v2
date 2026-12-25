<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of the register of controlled products (optional "controlled_drugs" module): who received what, with which
 * prescription, and who handed it over. Written once by App\Services\ControlledDispensingService and never deleted by
 * the app: a return or a deleted sale is noted on it.
 *
 * It holds health data: keep it out of the logs and behind "controlled_drugs.view_register".
 *
 * @property int $id
 * @property int $tenant_id
 * @property int|null $branch_id
 * @property int|null $sale_id
 * @property int|null $sale_product_id
 * @property int|null $product_id
 * @property int|null $client_id
 * @property int|null $user_id
 * @property string $sale_code
 * @property string $product_name
 * @property int $quantity
 * @property int $returned_quantity
 * @property list<array{batch_number: string, expires_at: string|null, quantity: int}>|null $lots
 * @property string $patient_name
 * @property string $patient_document
 * @property string $prescription_number
 * @property string|null $prescriber_name
 * @property \Illuminate\Support\Carbon $dispensed_at
 * @property \Illuminate\Support\Carbon|null $annulled_at
 * @property \App\Models\Sale|null $sale
 * @property \App\Models\User|null $user
 * @property \App\Models\Branch|null $branch
 */
class ControlledDispensing extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'branch_id',
        'sale_id',
        'sale_product_id',
        'product_id',
        'client_id',
        'user_id',
        'sale_code',
        'product_name',
        'quantity',
        'lots',
        'patient_name',
        'patient_document',
        'prescription_number',
        'prescriber_name',
        'dispensed_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'returned_quantity' => 'integer',
        'lots' => 'array',
        'dispensed_at' => 'datetime',
        'annulled_at' => 'datetime',
    ];

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
