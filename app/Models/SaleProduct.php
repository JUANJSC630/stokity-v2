<?php

namespace App\Models;

use App\Enums\VatTreatment;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\InvalidatesReportCache;
use App\Services\Commissions\CommissionService;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $sale_id
 * @property int $product_id
 * @property int $quantity
 * @property float $price
 * @property float|null $list_price
 * @property float $subtotal
 * @property float|null $tax_rate
 * @property string|null $vat_treatment
 * @property float|null $commission_percent
 * @property float|null $commission_amount
 * @property \App\Models\Sale $sale
 * @property \App\Models\Product|null $product
 */
class SaleProduct extends Model
{
    use BelongsToTenant, HasFactory, InvalidatesReportCache;

    /**
     * Every path that sells (POS, quotes completed, credit sales) creates its lines here, so the commission of a
     * line is worked out in this one place, with the business module off it costs nothing.
     */
    protected static function booted(): void
    {
        static::creating(function (SaleProduct $line) {
            $line->stampTaxRate();

            if ($line->commission_amount !== null) {
                return;
            }

            $snapshot = app(CommissionService::class)->snapshot($line);

            if ($snapshot !== null) {
                $line->commission_percent = $snapshot['percent'];
                $line->commission_amount = $snapshot['amount'];
            }
        });
    }

    /**
     * The IVA rate of the line at the moment of the sale: products.tax can change later, and a return or an
     * electronic invoice must go by what was charged. What an item at 0 % was only matters to the invoice.
     */
    private function stampTaxRate(): void
    {
        $this->tax_rate ??= $this->product?->tax ?? 0;

        if (! (app(TenantManager::class)->get()?->hasFeature('einvoicing') ?? false)) {
            return;
        }

        // What an item at 0 % was when it was sold: the product's own choice, or what the business decided for them.
        $this->vat_treatment ??= (float) $this->tax_rate > 0
            ? VatTreatment::Taxed->value
            : (data_get($this->product, 'vat_treatment') ?? EinvoicingAccount::query()->value('zero_rate_vat') ?? VatTreatment::Excluded->value);
    }

    protected $fillable = [
        'sale_id',
        'product_id',
        'quantity',
        'price',
        'list_price',
        'commission_percent',
        'commission_amount',
        'purchase_price_snapshot',
        'subtotal',
    ];

    protected $casts = [
        'purchase_price_snapshot' => 'decimal:2',
        'list_price' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'commission_percent' => 'decimal:2',
        'commission_amount' => 'decimal:2',
    ];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
