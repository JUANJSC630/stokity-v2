<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockMovement extends Model
{
    use BelongsToTenant, HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'product_id',
        'user_id',
        'branch_id',
        'supplier_id',
        'type',
        'quantity',
        'previous_stock',
        'new_stock',
        'unit_cost',
        'reference',
        'notes',
        'movement_date',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'quantity' => 'integer',
        'previous_stock' => 'integer',
        'new_stock' => 'integer',
        'unit_cost' => 'decimal:2',
        'movement_date' => 'datetime',
    ];

    /**
     * Get the product that owns the stock movement.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Get the user that created the stock movement.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the branch where the stock movement occurred.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Get the supplier associated with this stock movement.
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * The lots this movement added to or took from (only while the batches module is on).
     *
     * @return HasMany<BatchMovement, $this>
     */
    public function batchMovements(): HasMany
    {
        return $this->hasMany(BatchMovement::class);
    }

    /**
     * Scope to filter by movement type.
     */
    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Scope to filter by product.
     */
    public function scopeForProduct($query, $productId)
    {
        return $query->where('product_id', $productId);
    }

    /**
     * Scope to filter by branch.
     */
    public function scopeForBranch($query, $branchId)
    {
        return $query->where('branch_id', $branchId);
    }

    /**
     * Scope to filter by date range.
     */
    public function scopeInDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('movement_date', [$startDate, $endDate]);
    }

    /**
     * What to tell the user when a withdrawal asks for more units than there are.
     */
    public static function notEnoughStockMessage(int $requested, int $available): string
    {
        return $available > 0
            ? "No puedes retirar {$requested} unidades: solo hay {$available} en stock."
            : 'No puedes retirar unidades: el producto no tiene stock.';
    }

    public static function heldByCreditsMessage(int $newStock, int $held): string
    {
        return "No se puede dejar el stock en {$newStock}: hay {$held} ".($held === 1 ? 'unidad apartada' : 'unidades apartadas').' en créditos; cancela o entrega esos créditos antes.';
    }

    /**
     * Get the movement type label.
     */
    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            'ingreso' => 'Ingreso',
            'out' => 'Salida',
            'adjustment' => 'Ajuste',
            'write_off' => 'Baja',
            'supplier_return' => 'Devolución a proveedor',
            default => 'Desconocido',
        };
    }

    /**
     * Get the movement type color for UI.
     */
    public function getTypeColorAttribute(): string
    {
        return match ($this->type) {
            'ingreso' => 'green',
            'out' => 'red',
            'adjustment' => 'yellow',
            'write_off' => 'orange',
            'supplier_return' => 'purple',
            default => 'gray',
        };
    }

    /**
     * Get the total cost of this movement.
     */
    public function getTotalCostAttribute(): float
    {
        return $this->unit_cost ? $this->quantity * $this->unit_cost : 0;
    }
}
