<?php

namespace App\Services;

use App\Enums\FeatureModule;
use App\Models\Product;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The optional "controlled_drugs" module (reduced scope): mark products that
 * need a medical prescription or are controlled substances, and warn about
 * them at the POS without blocking the sale. No official register and no
 * prescription data — the regulatory detail is still to be confirmed with an
 * adviser. Every entry point checks enabled() first, so a tenant without the
 * module runs no extra query and sees nothing new.
 */
class ControlledDrugService
{
    /** @var list<string> */
    public const FIELDS = ['requires_prescription', 'is_controlled'];

    /** Catalog filter values (?control=...). */
    public const FILTERS = ['prescription' => 'requires_prescription', 'controlled' => 'is_controlled'];

    /** Columns the POS and the catalog need to show the warnings. */
    public const RELATION = 'control:id,product_id,requires_prescription,is_controlled';

    public function __construct(private TenantManager $tenants) {}

    public function enabled(): bool
    {
        return $this->tenants->hasFeature(FeatureModule::ControlledDrugs->value);
    }

    /**
     * Extra ProductRequest rules — empty while the module is off.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return [
            'requires_prescription' => ['sometimes', 'boolean'],
            'is_controlled' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'requires_prescription' => 'requiere fórmula médica',
            'is_controlled' => 'control especial',
        ];
    }

    /**
     * Removes the flags from a product's validated data and returns them, or
     * null when the module is off or the request did not send any.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, bool>|null
     */
    public function pull(array &$validated): ?array
    {
        $flags = array_intersect_key($validated, array_flip(self::FIELDS));
        $validated = array_diff_key($validated, $flags);

        return $this->enabled() && $flags !== [] ? array_map(fn ($value) => (bool) $value, $flags) : null;
    }

    /**
     * Saves the submitted flags; a flag the request did not send keeps its
     * value. The row is removed once both flags are off. Serialized on the
     * product row so two concurrent saves never insert a duplicate.
     *
     * @param  array<string, bool>  $flags
     */
    public function save(Product $product, array $flags): void
    {
        DB::transaction(function () use ($product, $flags) {
            Product::query()->whereKey($product->id)->lockForUpdate()->value('id');

            $control = $product->control()->firstOrNew();
            $control->fill($flags);

            if (! $control->requires_prescription && ! $control->is_controlled) {
                if ($control->exists) {
                    $control->delete();
                }

                return;
            }

            $control->save();
        });
    }

    /**
     * Narrows a product query to one flag (?control=prescription|controlled).
     * A controlled product counts as needing a prescription too only if it is
     * marked so — the flags are independent.
     *
     * @param  Builder<Product>  $query
     */
    public function filter(Builder $query, ?string $filter): void
    {
        $column = self::FILTERS[$filter ?? ''] ?? null;

        if (! $this->enabled() || $column === null) {
            return;
        }

        $query->whereHas('control', fn (Builder $control) => $control->where($column, true));
    }
}
