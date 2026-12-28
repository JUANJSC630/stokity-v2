<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only log of a sensitive setting of a business that somebody changed (who, when, from what to what).
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string|null $ip_address
 * @property \Illuminate\Support\Carbon $created_at
 */
class BusinessSettingChange extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const PRICES_INCLUDE_VAT = 'prices_include_vat';

    protected $fillable = ['user_id', 'field', 'old_value', 'new_value', 'ip_address'];

    protected $casts = ['created_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
