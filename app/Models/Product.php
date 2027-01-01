<?php

namespace App\Models;

use App\Enums\ProductManufacturing;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\InvalidatesReportCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $name
 * @property string $code
 * @property int $stock
 * @property int $min_stock
 * @property float $sale_price
 * @property float $purchase_price
 * @property float $tax
 * @property string|null $vat_treatment
 * @property float|null $discount_percent
 * @property float|null $commission_percent
 * @property \Illuminate\Support\Carbon|null $discount_ends_on
 * @property string|null $image
 * @property string $image_url
 * @property int|null $cover_image_id
 * @property bool|null $image_ok
 * @property \Illuminate\Support\Carbon|null $image_checked_at
 * @property bool $status
 * @property bool $show_in_storefront
 * @property string|null $slug
 * @property int $category_id
 * @property int $branch_id
 * @property \App\Models\Category|null $category
 * @property \App\Models\Branch|null $branch
 */
class Product extends Model
{
    use BelongsToTenant, HasFactory, InvalidatesReportCache, SoftDeletes;

    /**
     * Relations the public storefront resource renders.
     *
     * @var list<string>
     */
    public const STORE_RELATIONS = ['category', 'images', 'branch', 'tags'];

    protected static function booted(): void
    {
        // Only products opted into the storefront need a public, SEO-friendly
        // slug — everything else keeps sale_price/stock private to the panel.
        // Generated here (not left to the storefront API) so it exists the
        // moment a product is toggled on, and stays stable afterwards even
        // if the name later changes.
        static::saving(function (self $product) {
            if ($product->show_in_storefront && empty($product->slug)) {
                $product->slug = $product->generateUniqueSlug();
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'code',
        'description',
        'purchase_price',
        'sale_price',
        'tax',
        'vat_treatment',
        'stock',
        'reserved_stock',
        'min_stock',
        'image',
        'cover_image_id',
        'image_ok',
        'image_checked_at',
        'category_id',
        'branch_id',
        'status',
        'type',
        'variable_price',
        'discount_percent',
        'discount_ends_on',
        'commission_percent',
        'show_in_storefront',
        'slug',
        'material',
        'dimensions',
        'weight_grams',
        'origin',
        'manufacturing',
        'care_instructions',
        'color',
        'style',
        'seo_title',
        'seo_description',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'purchase_price' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'tax' => 'decimal:2',
        'status' => 'boolean',
        'stock' => 'integer',
        'reserved_stock' => 'integer',
        'min_stock' => 'integer',
        'variable_price' => 'boolean',
        'discount_percent' => 'decimal:2',
        'discount_ends_on' => 'date:Y-m-d',
        'commission_percent' => 'decimal:2',
        'show_in_storefront' => 'boolean',
        'image_ok' => 'boolean',
        'image_checked_at' => 'datetime',
        'weight_grams' => 'integer',
        'manufacturing' => ProductManufacturing::class,
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'image_url',
    ];

    /**
     * Get the category that owns the product.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class)->withTrashed();
    }

    /**
     * Get the branch that owns the product.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsToMany<ProductTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ProductTag::class)->withTimestamps()->orderBy('product_tags.name');
    }

    /**
     * Lots — only maintained while the "batches" module is on
     * (App\Services\Batches\BatchLedger).
     *
     * @return HasMany<ProductBatch, $this>
     */
    public function batches(): HasMany
    {
        return $this->hasMany(ProductBatch::class);
    }

    /**
     * Boxes and blisters — only read while the "presentations" module is on
     * (App\Services\PresentationService).
     *
     * @return HasMany<ProductPresentation, $this>
     */
    public function presentations(): HasMany
    {
        return $this->hasMany(ProductPresentation::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Prescription / controlled flags — only read while the
     * "controlled_drugs" module is on (App\Services\ControlledDrugService).
     *
     * @return HasOne<ProductControl, $this>
     */
    public function control(): HasOne
    {
        return $this->hasOne(ProductControl::class);
    }

    /**
     * The products the POS may offer to a person: the active ones, and for someone limited to a branch, those of their
     * branch. The one rule of the POS search, of the sheet it opens and of the alternatives that sheet lists.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeVisibleInPos(Builder $query, User $user): void
    {
        $query->where('status', true)
            ->when($user->isRestrictedToOwnBranch() && $user->branch_id, fn (Builder $branch) => $branch->where('branch_id', $user->branch_id));
    }

    /**
     * Medicine data — only read while the "drug_info" module is on
     * (App\Services\DrugInfoService).
     *
     * @return HasOne<ProductDrugInfo, $this>
     */
    public function drugInfo(): HasOne
    {
        return $this->hasOne(ProductDrugInfo::class);
    }

    /**
     * Additional storefront gallery images, beyond the cover ($image).
     */
    /**
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('sort_order');
    }

    /**
     * The gallery row the cover came from, when it came from one
     * (ProductCoverService keeps it in sync with `image`).
     *
     * @return BelongsTo<ProductImage, $this>
     */
    public function coverImage(): BelongsTo
    {
        return $this->belongsTo(ProductImage::class, 'cover_image_id');
    }

    /**
     * Resolves a storefront write-endpoint's {identifier} route segment
     * (PATCH .../products/{identifier}, POST/DELETE .../images) to an
     * active product — by slug first, falling back to code.
     *
     * Why code as a fallback at all: a product only ever gets a slug the
     * first time it's saved with show_in_storefront=true (see booted()'s
     * saving() hook below) — a product that has never been curated has no
     * slug whatsoever. Code is assigned at creation and never null, so
     * it's the only identifier that can address a product THE FIRST TIME
     * a storefront curates it (activate it, attach its first photo) —
     * exactly the main use case of this write surface, not an edge case.
     *
     * TenantScope already restricts this to the current tenant. Slug and
     * code each carry their own per-tenant unique index (see
     * 2026_06_18_000004_make_unique_constraints_per_tenant.php), but
     * nothing stops one product's slug from coincidentally equalling
     * another's code within the same tenant — astronomically unlikely in
     * practice (slugs are kebab-cased names, codes are numeric/manual
     * SKUs), and first() resolving to whichever row matches rather than
     * throwing is an acceptable, deliberate tradeoff here, not a bug.
     *
     * GET /products/{slug} (the public read endpoints) deliberately does
     * NOT use this — those are slug-only by design (public/SEO URLs), and
     * a product that's actually public always has a slug already.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public static function findActiveForStoreApi(string $identifier): self
    {
        return static::query()
            ->where('status', true)
            ->where(fn ($q) => $q->where('slug', $identifier)->orWhere('code', $identifier))
            ->firstOrFail();
    }

    /**
     * Slug is unique per tenant (matches the `products_tenant_id_slug_unique`
     * index) — TenantScope already restricts this query to the current
     * tenant, so a plain `where('slug', ...)` is enough, same pattern
     * `code` generation would use elsewhere in this model.
     */
    private function generateUniqueSlug(): string
    {
        $base = Str::slug($this->name) ?: 'producto';
        $slug = $base;
        $attempt = 1;

        while (true) {
            $query = static::where('slug', $slug);
            if ($this->exists) {
                $query->where('id', '!=', $this->id);
            }

            if (! $query->exists()) {
                return $slug;
            }

            $attempt++;
            $slug = "{$base}-{$attempt}";
        }
    }

    /**
     * generateUniqueSlug()'s exists()-check-then-save is check-then-act, not
     * atomic — two products with the same name saved at nearly the same
     * moment can both pass the check before either has written, and the
     * second insert/update would hit `products_tenant_id_slug_unique` with
     * an uncaught exception. The unique index is the real arbiter, so on
     * exactly that collision, recompute against the now-current DB state
     * (which includes whichever save just won) and retry, instead of
     * bubbling a 500 for what is really just a naming coincidence.
     *
     * Detects the collision via UniqueConstraintViolationException (a
     * QueryException subclass Laravel added specifically so this doesn't
     * need driver-specific error-message parsing) rather than matching the
     * MySQL constraint name, which a different driver — e.g. SQLite in
     * tests — never even includes in its message. `code` is unique too, so
     * the message is still checked for "slug" to avoid retrying (and
     * silently reassigning the slug) on an unrelated `code` collision.
     */
    public function save(array $options = [])
    {
        for ($attempts = 0; ; $attempts++) {
            try {
                return parent::save($options);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                $isSlugCollision = str_contains(strtolower($e->getMessage()), 'slug');

                if (! $isSlugCollision || $attempts >= 3) {
                    throw $e;
                }

                $this->slug = $this->generateUniqueSlug();
            }
        }
    }

    /**
     * Get the image URL attribute.
     */
    public function getImageUrlAttribute(): string
    {
        if ($this->image && str_starts_with($this->image, 'http')) {
            return $this->image;
        }

        // Use default product image from business settings (blob or bundled placeholder)
        $settings = \App\Models\BusinessSetting::getSettings();
        if ($settings->default_product_image_url) {
            return $settings->default_product_image_url;
        }

        return asset('stokity-icon.png');
    }

    /**
     * Determine if the product is low in stock.
     */
    public function isService(): bool
    {
        return $this->type === 'servicio';
    }

    /**
     * The promotion percentage that applies today (Bogotá), or 0 when there is none: no percentage set,
     * its last day has passed, or the product is a service priced at each sale.
     */
    public function activeDiscountPercent(): float
    {
        $percent = (float) $this->discount_percent;

        if ($percent <= 0 || ($this->isService() && $this->variable_price)) {
            return 0.0;
        }

        if ($this->discount_ends_on !== null && $this->discount_ends_on->toDateString() < now('America/Bogota')->toDateString()) {
            return 0.0;
        }

        return $percent;
    }

    /**
     * What the catalog charges today: the list price, less the product's own promotion when it has one.
     * `sale_price` stays the list price; this is the only place that turns it into the price of a sale line.
     */
    public function effectivePrice(): float
    {
        $list = round((float) $this->sale_price, 2);
        $percent = $this->activeDiscountPercent();

        return $percent > 0 ? round($list * (1 - $percent / 100), 2) : $list;
    }

    /**
     * Shapes the product for a sale screen (POS, credit sale): `sale_price` becomes what is charged today, and the
     * list price and the percentage come along so the screen can show "before / now". Never save the model after this.
     */
    public function withSalePromotion(): static
    {
        $percent = $this->activeDiscountPercent();
        $list = round((float) $this->sale_price, 2);

        $this->setAttribute('sale_price', $this->effectivePrice());
        $this->setAttribute('list_price', $percent > 0 ? $list : null);
        $this->setAttribute('discount_percent', $percent > 0 ? $percent : null);

        return $this;
    }

    /**
     * Locks the rows of these products in id order, whatever order the request lists them in, so two requests that
     * share products never wait on each other in opposite order.
     *
     * @param  array<int, int|string>  $ids
     * @return \Illuminate\Database\Eloquent\Collection<int, static>
     */
    public static function lockInOrder(array $ids): \Illuminate\Database\Eloquent\Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return static::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }

    public function availableStock(): int
    {
        if ($this->isService()) {
            return PHP_INT_MAX;
        }

        return max(0, $this->stock - $this->heldByCredits());
    }

    /**
     * Units that credits in "Reservado" hold, never more than the shelf has.
     */
    public function heldByCredits(): int
    {
        return $this->isService() ? 0 : min($this->stock, max(0, (int) $this->reserved_stock));
    }

    /**
     * " (2 unidades apartadas en créditos reservados)", or nothing when no credit holds units.
     */
    public function heldNote(): string
    {
        $held = $this->heldByCredits();

        return $held > 0 ? " ({$held} ".($held === 1 ? 'unidad apartada' : 'unidades apartadas').' en créditos reservados)' : '';
    }

    public function insufficientStockMessage(int $available, bool $mentionHeld = true): string
    {
        return "Stock insuficiente para {$this->name}. Disponible: {$available}".($mentionHeld ? $this->heldNote() : '');
    }

    public function isLowStock(): bool
    {
        return ! $this->isService() && $this->stock <= $this->min_stock;
    }

    /**
     * Get all of the sales for the product.
     */
    public function saleProducts()
    {
        return $this->hasMany(SaleProduct::class);
    }

    /**
     * Get all of the sale returns for the product.
     */
    public function saleReturnProducts()
    {
        return $this->hasMany(SaleReturnProduct::class);
    }

    /**
     * Get all stock movements for the product.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany<StockMovement, $this>
     */
    public function stockMovements(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * Get the latest stock movement for the product.
     */
    public function latestStockMovement()
    {
        return $this->hasOne(StockMovement::class)->latestOfMany();
    }

    /**
     * Get the suppliers for this product.
     */
    public function suppliers(): BelongsToMany
    {
        return $this->belongsToMany(Supplier::class)
            ->withPivot(['purchase_price', 'supplier_code', 'is_default'])
            ->withTimestamps();
    }

    /**
     * @return list<string>
     */
    public function reportCacheAttributes(): array
    {
        return ['name', 'code', 'category_id', 'purchase_price', 'sale_price', 'tax', 'status', 'type'];
    }
}
