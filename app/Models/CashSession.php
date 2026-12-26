<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $branch_id
 * @property int $opened_by_user_id
 * @property int|null $closed_by_user_id
 * @property string $status
 * @property float $opening_amount
 * @property float $closing_amount_declared
 * @property float $expected_cash
 * @property float $discrepancy
 * @property float $total_sales_cash
 * @property float $total_cash_in
 * @property float $total_cash_out
 * @property \Illuminate\Support\Carbon $opened_at
 * @property \Illuminate\Support\Carbon|null $closed_at
 * @property \App\Models\Branch|null $branch
 * @property \App\Models\User|null $openedBy
 * @property \App\Models\User|null $closedBy
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\Sale> $sales
 * @property \Illuminate\Database\Eloquent\Collection<int, \App\Models\CashMovement> $movements
 */
class CashSession extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'branch_id',
        'opened_by_user_id',
        'closed_by_user_id',
        'status',
        'opening_amount',
        'opening_notes',
        'opened_at',
        'closing_amount_declared',
        'closing_notes',
        'closed_at',
        'total_sales_cash',
        'total_sales_card',
        'total_sales_transfer',
        'total_sales_other',
        'totals_are_net',
        'total_cash_in',
        'total_cash_out',
        'total_refunds_cash',
        'expected_cash',
        'discrepancy',
    ];

    protected $casts = [
        'opening_amount' => 'decimal:2',
        'closing_amount_declared' => 'decimal:2',
        'total_sales_cash' => 'decimal:2',
        'total_sales_card' => 'decimal:2',
        'total_sales_transfer' => 'decimal:2',
        'total_sales_other' => 'decimal:2',
        'totals_are_net' => 'boolean',
        'total_cash_in' => 'decimal:2',
        'total_cash_out' => 'decimal:2',
        'total_refunds_cash' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'discrepancy' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class, 'session_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class, 'session_id');
    }

    /**
     * Whose sessions a user may open: their own, everyone's with view_all, and with close_any the open
     * ones they can close plus those they closed. Never outside the branch they are held to.
     *
     * @param  Builder<CashSession>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can('cash_sessions.view_all')) {
            $query->where(fn (Builder $q) => $q
                ->where('opened_by_user_id', $user->id)
                ->when($user->can('cash_sessions.close_any'), fn (Builder $q) => $q
                    ->orWhere('status', 'open')
                    ->orWhere('closed_by_user_id', $user->id)));
        }

        if ($user->isRestrictedToOwnBranch()) {
            $query->where('branch_id', $user->branch_id);
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return static::query()->whereKey($this->getKey())->visibleTo($user)->exists();
    }

    /** One's own session, or anyone's in reach with close_any. */
    public function canBeClosedBy(User $user): bool
    {
        if ($this->status !== 'open') {
            return false;
        }

        return ($this->opened_by_user_id === $user->id && $user->can('cash_sessions.close'))
            || ($user->can('cash_sessions.close_any') && (! $user->isRestrictedToOwnBranch() || $this->branch_id === $user->branch_id));
    }

    public static function getOpenForUser(int $userId, int $branchId): ?self
    {
        return static::where('opened_by_user_id', $userId)
            ->where('branch_id', $branchId)
            ->where('status', 'open')
            ->latest()
            ->first();
    }
}
