<?php

namespace App\Services;

use App\Enums\FeatureModule;
use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\ProductPresentation;
use App\Rules\TenantExists;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The optional "presentations" module: boxes and blisters of a product and
 * how many units each holds. Stock, prices and sales stay in units; a
 * presentation only converts a quantity when receiving goods or in the POS.
 * Every entry point checks enabled() first, so a tenant without the module
 * runs no extra query and sees no new field.
 */
class PresentationService
{
    public const MAX_PER_PRODUCT = 10;

    public const MAX_UNITS = 10000;

    /** Multiples the unit price may be rounded up to (super admin setting). */
    public const ROUNDINGS = [10, 50, 100];

    /** Columns sent to the POS and the stock movement form. */
    public const COLUMNS = 'presentations:id,product_id,name,units,barcode,sort_order';

    public function __construct(private TenantManager $tenants) {}

    public function enabled(): bool
    {
        return $this->tenants->hasFeature(FeatureModule::Presentations->value);
    }

    /**
     * Extra ProductRequest rules — empty while the module is off, so the
     * fields are not even part of validated(). A barcode may not repeat a
     * product code or another product's presentation in the same business.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(?int $productId): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $tenantId = $this->tenants->id();

        return [
            // A browser form sends nothing for an empty list: `sync_presentations`
            // says "these ARE all the presentations, even if none".
            'sync_presentations' => ['sometimes', 'boolean'],
            'presentations' => ['sometimes', 'array', 'max:'.self::MAX_PER_PRODUCT],
            'presentations.*.id' => [
                'nullable', 'integer',
                TenantExists::in('product_presentations')->where('product_id', $productId ?? 0),
            ],
            'presentations.*.name' => ['required', 'string', 'max:60'],
            'presentations.*.units' => ['required', 'integer', 'min:2', 'max:'.self::MAX_UNITS],
            'presentations.*.barcode' => [
                'nullable', 'string', 'max:64', 'distinct', 'different:code',
                Rule::unique('products', 'code')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
                Rule::unique('product_presentations', 'barcode')->where(fn ($q) => $q->where('tenant_id', $tenantId)->where('product_id', '!=', $productId ?? 0)),
            ],
        ];
    }

    /**
     * A product code may not repeat a presentation barcode (rule added to
     * "code" while the module is on).
     */
    public function codeRule(?int $productId): ?\Illuminate\Validation\Rules\Unique
    {
        if (! $this->enabled()) {
            return null;
        }

        return Rule::unique('product_presentations', 'barcode')
            ->where(fn ($q) => $q->where('tenant_id', $this->tenants->id())->where('product_id', '!=', $productId ?? 0));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'presentations' => 'presentaciones',
            'presentations.*.name' => 'nombre de la presentación',
            'presentations.*.units' => 'unidades de la presentación',
            'presentations.*.barcode' => 'código de barras de la presentación',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return [
            'presentations.max' => 'Un producto puede tener hasta '.self::MAX_PER_PRODUCT.' presentaciones.',
            'presentations.*.units.min' => 'Una presentación debe tener al menos 2 unidades.',
            'presentations.*.barcode.distinct' => 'Dos presentaciones no pueden tener el mismo código de barras.',
            'presentations.*.barcode.different' => 'El código de barras de la presentación no puede ser el código del producto.',
            'presentations.*.barcode.unique' => 'Ese código de barras ya lo usa otro producto o presentación.',
            'code.unique' => 'Ese código ya lo usa otro producto o una presentación.',
        ];
    }

    /**
     * Removes the presentation fields from a product's validated data and
     * returns the rows to keep, or null when there is nothing to sync (module
     * off, or a request that does not touch presentations).
     *
     * @param  array<string, mixed>  $validated
     * @return list<array{id?: int|null, name: string, units: int, barcode?: string|null}>|null
     */
    public function pull(array &$validated): ?array
    {
        $rows = $validated['presentations'] ?? null;
        $sync = (bool) ($validated['sync_presentations'] ?? false);
        unset($validated['presentations'], $validated['sync_presentations']);

        if (! $this->enabled() || ($rows === null && ! $sync)) {
            return null;
        }

        return array_values($rows ?? []);
    }

    /**
     * Makes the product's presentations exactly the given rows: updates the
     * ones sent with an id, creates the rest and deletes the missing ones.
     *
     * @param  list<array{id?: int|null, name: string, units: int, barcode?: string|null}>  $rows
     */
    public function sync(Product $product, array $rows): void
    {
        DB::transaction(function () use ($product, $rows) {
            // Serializes two people saving the same product at once.
            Product::query()->whereKey($product->id)->lockForUpdate()->value('id');

            $existing = $product->presentations()->get()->keyBy('id');
            $kept = collect($rows)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();

            $product->presentations()->whereNotIn('id', $kept)->delete();

            foreach ($rows as $order => $row) {
                $attributes = [
                    'name' => trim($row['name']),
                    'units' => (int) $row['units'],
                    'barcode' => filled($row['barcode'] ?? null) ? trim($row['barcode']) : null,
                    'sort_order' => $order,
                ];

                $presentation = isset($row['id']) ? $existing->get((int) $row['id']) : null;
                $presentation ? $presentation->update($attributes) : $product->presentations()->create($attributes);
            }
        });
    }

    /**
     * Adds "or one of its presentations has this exact barcode" to a product
     * search group (a scanned box).
     *
     * @param  Builder<Product>  $query
     */
    public function orWhereBarcode(Builder $query, string $term): void
    {
        if (! $this->enabled() || $term === '') {
            return;
        }

        $query->orWhereHas('presentations', fn (Builder $presentation) => $presentation->where('barcode', $term));
    }

    /**
     * The presentation of the product with this exact barcode, if any.
     */
    public function scanned(Product $product, string $term): ?ProductPresentation
    {
        if ($term === '' || ! $product->relationLoaded('presentations')) {
            return null;
        }

        return $product->presentations->firstWhere('barcode', $term);
    }

    /**
     * The multiple a unit price derived from a box price is rounded up to,
     * or null for no rounding. Only meaningful while the module is on.
     */
    public function rounding(): ?int
    {
        $rounding = BusinessSetting::getSettings()->unit_price_rounding;

        return in_array($rounding, self::ROUNDINGS, true) ? $rounding : null;
    }
}
