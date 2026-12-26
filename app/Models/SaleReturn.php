<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\InvalidatesReportCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $sale_id
 * @property int $user_id
 * @property float|string|null $refunded Sum of refund_amount, when loaded with withSum('lines as refunded', ...)
 * @property int|null $cash_session_id The drawer the refund left from, when the user had one open
 * @property string|null $reason
 * @property \App\Models\Sale $sale
 * @property \App\Models\User $user
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\Product> $products
 */
class SaleReturn extends Model
{
    use BelongsToTenant, HasFactory, InvalidatesReportCache;

    protected $fillable = [
        'sale_id',
        'user_id',
        'reason',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The returned lines, each with the money given back for it.
     *
     * @return HasMany<SaleReturnProduct, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(SaleReturnProduct::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'sale_return_products')
            ->withPivot('quantity', 'effective_price', 'refund_amount')
            ->withTimestamps();
    }
}
