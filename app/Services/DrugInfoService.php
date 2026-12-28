<?php

namespace App\Services;

use App\Enums\FeatureModule;
use App\Models\Product;
use App\Models\User;
use App\Support\WordSearch;
use App\Tenancy\TenantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The optional "drug_info" module: medicine data on a product (active
 * ingredients, concentration, dosage form, laboratory, sanitary
 * registration) and search by active ingredient. Every entry point checks
 * enabled() first, so a tenant without the module runs no extra query and
 * sees no new field.
 */
class DrugInfoService
{
    /** @var list<string> */
    public const FIELDS = ['active_ingredients', 'concentration', 'dosage_form', 'laboratory', 'sanitary_registration'];

    /** @var list<list<string>> groups of names of the same active ingredient, in plain lower case */
    private const SYNONYMS = [['acetaminofen', 'paracetamol']];

    /** Fewer letters than this could be the start of many other names. */
    private const SYNONYM_MIN_LETTERS = 5;

    private const SIMILAR_LIMIT = 10;

    /** LIKE pre-filter rows examined before exact ingredient matching. */
    private const SIMILAR_CANDIDATES = 200;

    public function __construct(private TenantManager $tenants) {}

    public function enabled(): bool
    {
        return $this->tenants->hasFeature(FeatureModule::DrugInfo->value);
    }

    /**
     * Extra ProductRequest rules — empty while the module is off, so the
     * fields are not even part of validated().
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return [
            'active_ingredients' => ['nullable', 'string', 'max:500'],
            'concentration' => ['nullable', 'string', 'max:100'],
            'dosage_form' => ['nullable', 'string', 'max:100'],
            'laboratory' => ['nullable', 'string', 'max:150'],
            'sanitary_registration' => ['nullable', 'string', 'max:50'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'active_ingredients' => 'principio activo',
            'concentration' => 'concentración',
            'dosage_form' => 'forma farmacéutica',
            'laboratory' => 'laboratorio',
            'sanitary_registration' => 'registro sanitario',
        ];
    }

    /**
     * Removes the medicine fields from a product's validated data and returns
     * them, or null when the module is off (nothing to save).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, string|null>|null
     */
    public function pull(array &$validated): ?array
    {
        $fields = array_intersect_key($validated, array_flip(self::FIELDS));
        $validated = array_diff_key($validated, $fields);

        return $this->enabled() ? $fields : null;
    }

    /**
     * Saves the submitted fields. A form that clears every field removes the
     * row; fields absent from the request keep their stored value.
     *
     * @param  array<string, string|null>  $fields
     */
    public function save(Product $product, array $fields): void
    {
        $fields = array_map(fn (?string $value) => filled($value) ? trim($value) : null, $fields);

        // The product row lock serializes two people saving the same product's
        // data at once: the second one sees the row the first created instead
        // of inserting a duplicate (product_id is unique).
        DB::transaction(function () use ($product, $fields) {
            Product::query()->whereKey($product->id)->lockForUpdate()->value('id');

            $info = $product->drugInfo()->firstOrNew();
            $info->fill($fields);

            if (collect(self::FIELDS)->every(fn (string $field) => blank($info->{$field}))) {
                if ($info->exists) {
                    $info->delete();
                }

                return;
            }

            $info->save();
        });
    }

    /**
     * What the POS shows when the cashier opens the sheet of a product: its medicine data and the active products that
     * share an ingredient. Null when the module is off or the product has no data.
     *
     * @return array{product: array{id: int, name: string, code: string}, sheet: array<string, string|null>, same_ingredient: list<array{id: int, name: string, code: string, sale_price: float, active_ingredients: string|null, concentration: string|null}>}|null
     */
    public function sheetOf(Product $product, User $user): ?array
    {
        $info = $this->enabled() ? $product->drugInfo : null;

        if ($info === null) {
            return null;
        }

        return [
            'product' => ['id' => $product->id, 'name' => $product->name, 'code' => $product->code],
            'sheet' => $info->only(self::FIELDS),
            'same_ingredient' => $this->sameIngredient($product, $user)->map(fn (Product $other) => [
                'id' => $other->id,
                'name' => $other->name,
                'code' => $other->code,
                'sale_price' => (float) $other->sale_price,
                'active_ingredients' => $other->drugInfo?->active_ingredients,
                'concentration' => $other->drugInfo?->concentration,
            ])->all(),
        ];
    }

    /**
     * The other names a searched word goes by: whoever asks for "paracetamol" wants the acetaminophen of the catalog.
     *
     * @return list<string>
     */
    public function synonyms(string $word): array
    {
        $word = $this->normalize($word);

        if (! $this->enabled() || strlen($word) < self::SYNONYM_MIN_LETTERS) {
            return [];
        }

        foreach (self::SYNONYMS as $names) {
            foreach ($names as $name) {
                if (str_starts_with($name, $word)) {
                    return array_values(array_diff($names, [$name]));
                }
            }
        }

        return [];
    }

    /**
     * Adds "or its active ingredient matches" to a product search group.
     *
     * @param  Builder<Product>  $query
     */
    public function orWhereIngredient(Builder $query, string $term): void
    {
        if (! $this->enabled() || $term === '') {
            return;
        }

        $query->orWhereHas('drugInfo', fn (Builder $info) => $info->where(fn (Builder $ingredients) => WordSearch::orContains($ingredients, 'active_ingredients', $term)));
    }

    /**
     * Active products sharing at least one active ingredient, to suggest a
     * generic. Same branch visibility as the product list.
     *
     * @return Collection<int, Product>
     */
    public function sameIngredient(Product $product, User $user): Collection
    {
        $ingredients = $this->ingredients($product->drugInfo?->active_ingredients);

        if ($ingredients === []) {
            return new Collection;
        }

        $wanted = array_map(fn (string $ingredient) => $this->normalize($ingredient), $ingredients);

        // LIKE narrows the candidates; the exact comparison below keeps
        // "Vitamina B1" from matching a product that only has "Vitamina B12".
        return Product::query()
            ->where('status', true)
            ->whereKeyNot($product->id)
            ->when($user->isRestrictedToOwnBranch(), fn (Builder $q) => $q->where('branch_id', $user->branch_id))
            ->whereHas('drugInfo', function (Builder $info) use ($ingredients) {
                $info->where(function (Builder $any) use ($ingredients) {
                    // The accent-free variant also catches "ACETAMINOFEN" on
                    // collations whose LIKE is accent-sensitive.
                    foreach (array_unique([...$ingredients, ...array_map(fn (string $i) => Str::ascii($i), $ingredients)]) as $ingredient) {
                        $any->orWhere('active_ingredients', 'like', "%{$ingredient}%");
                    }
                });
            })
            ->with('drugInfo:id,product_id,active_ingredients,concentration')
            ->orderBy('name')
            ->limit(self::SIMILAR_CANDIDATES)
            ->get(['id', 'name', 'code', 'sale_price', 'stock', 'branch_id'])
            ->filter(fn (Product $other) => array_intersect(
                $wanted,
                array_map(fn (string $ingredient) => $this->normalize($ingredient), $this->ingredients($other->drugInfo?->active_ingredients)),
            ) !== [])
            ->take(self::SIMILAR_LIMIT)
            ->values();
    }

    /** "  Acetaminofén " and "acetaminofen" are the same ingredient. */
    private function normalize(string $ingredient): string
    {
        return Str::lower(Str::ascii(preg_replace('/\s+/u', ' ', trim($ingredient)) ?? $ingredient));
    }

    /**
     * "Ibuprofeno, Cafeína + Acetaminofén" → ['Ibuprofeno', 'Cafeína', 'Acetaminofén'].
     * Very short fragments are dropped: "%a%" would match everything.
     *
     * @return list<string>
     */
    public function ingredients(?string $text): array
    {
        if (blank($text)) {
            return [];
        }

        $parts = preg_split('/[,;+\/]| y /iu', $text) ?: [];

        return array_values(array_unique(array_filter(
            array_map(fn (string $part) => trim($part), $parts),
            fn (string $part) => mb_strlen($part) >= 3,
        )));
    }
}
