<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\InvalidatesReportCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $branch_id
 * @property int|null $session_id
 * @property string $code
 * @property int|null $client_id
 * @property int|null $seller_id
 * @property int|null $quoted_by_user_id
 * @property string $status
 * @property string|null $payment_method
 * @property string|null $notes
 * @property \Illuminate\Support\Carbon $date
 * @property \App\Models\Branch|null $branch
 * @property \App\Models\Client|null $client
 * @property \App\Models\User|null $seller
 * @property \App\Models\User|null $quotedBy
 * @property \App\Models\CashSession|null $cashSession
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\SaleProduct> $saleProducts
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\SaleReturn> $saleReturns
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\Product> $products
 */
class Sale extends Model
{
    use BelongsToTenant, HasFactory, InvalidatesReportCache, SoftDeletes;

    protected $fillable = [
        'branch_id',
        'session_id',
        'credit_sale_id',
        'wholesale_sale_id',
        'code',
        'client_id',
        'seller_id',
        'quoted_by_user_id',
        'tax',
        'discount_type',
        'discount_value',
        'discount_amount',
        'net',
        'total',
        'amount_paid',
        'change_amount',
        'payment_method',
        'date',
        'status',
        'notes',
    ];

    protected $casts = [
        'date' => 'datetime',
        'tax' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'net' => 'decimal:2',
        'total' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'change_amount' => 'decimal:2',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /** Who wrote the quote this sale came from; null for a sale that never was one. */
    public function quotedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'quoted_by_user_id');
    }

    /** Quotes saved before their author was recorded belong to their seller. */
    public function quoteAuthor(): ?User
    {
        return $this->quotedBy ?? $this->seller;
    }

    public function isQuoteOf(User $user): bool
    {
        return ($this->quoted_by_user_id ?? $this->seller_id) === $user->id;
    }

    /**
     * The single guard of a return: the permission, the branch, and the owner. The owner is who sold (charged) the
     * sale, `seller_id`: authoring the quote it came from does not make the sale theirs. A seller returns only their
     * own sales; "sales.refund_any" lifts that limit. Used by the controller and by the "Devolución" button.
     */
    public function canBeReturnedBy(User $user): bool
    {
        if (! $user->can('sales.refund')) {
            return false;
        }

        if ($user->isRestrictedToOwnBranch() && $user->branch_id && $this->branch_id !== $user->branch_id) {
            return false;
        }

        return $this->seller_id === $user->id || $user->can('sales.refund_any');
    }

    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class, 'session_id');
    }

    public function saleProducts(): HasMany
    {
        return $this->hasMany(SaleProduct::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'sale_products')
            ->withPivot(['quantity', 'price', 'subtotal'])
            ->withTimestamps();
    }

    public function saleReturns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function electronicBills(): HasMany
    {
        return $this->hasMany(ElectronicDocument::class)->where('kind', ElectronicDocument::KIND_BILL);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(SaleAuditLog::class);
    }

    /**
     * @return BelongsTo<CreditSale, $this>
     */
    public function creditSale(): BelongsTo
    {
        return $this->belongsTo(CreditSale::class);
    }

    public function wholesaleSale(): BelongsTo
    {
        return $this->belongsTo(WholesaleSale::class);
    }
}
