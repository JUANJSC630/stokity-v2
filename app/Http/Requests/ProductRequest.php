<?php

namespace App\Http\Requests;

use App\Enums\ProductManufacturing;
use App\Enums\VatTreatment;
use App\Models\Product;
use App\Models\ProductTag;
use App\Rules\TenantExists;
use App\Rules\UploadableImage;
use App\Services\Batches\LotIntake;
use App\Services\ControlledDrugService;
use App\Services\DrugInfoService;
use App\Services\PresentationService;
use App\Support\PriceLimit;
use App\Tenancy\TenantManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        // Admins can assign products to any branch
        if (! $user->isRestrictedToOwnBranch()) {
            return true;
        }

        // On update, authorize against the EXISTING product's branch — the
        // submitted branch_id is attacker-controlled input and must never be
        // trusted for authorization (a restricted user could otherwise pass
        // their own branch_id to edit another branch's product). It's also
        // stripped from $validated in the controller before save, so a
        // restricted user can't reassign a product to their branch either.
        $product = $this->route('product');
        if ($product) {
            return $product->branch_id === $user->branch_id;
        }

        // On create, there's no existing record yet — the submitted
        // branch_id is what will actually be assigned, so that's what must
        // be checked.
        $branchId = (int) $this->input('branch_id');

        return $branchId === $user->branch_id;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // El ID del producto actual (en caso de edición)
        $productId = $this->route('product')?->id ?? null;

        return [
            'name' => 'required|string|max:255',
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('products')->ignore($productId)
                    ->where(fn ($q) => $q->where('tenant_id', app(TenantManager::class)->id())),
                ...array_filter([app(PresentationService::class)->codeRule($productId)]),
            ],
            'description' => 'nullable|string',
            'type' => 'sometimes|in:producto,servicio',
            'variable_price' => 'boolean',
            'purchase_price' => 'nullable|numeric|min:0|'.PriceLimit::rule(),
            'sale_price' => ['required', 'numeric', $this->allowsZeroSalePrice() ? 'min:0' : 'gt:0', PriceLimit::rule()],
            'discount_percent' => 'nullable|numeric|min:0|max:99.99',
            'discount_ends_on' => 'nullable|date',
            'commission_percent' => 'nullable|numeric|min:0|max:100',
            'tax' => 'required|numeric|min:0|max:100',
            'vat_treatment' => ['nullable', Rule::in(VatTreatment::atZeroRate())],
            'stock' => $this->isMethod('POST') && $this->input('type', 'producto') === 'producto'
                ? 'required|integer|min:0'
                : 'sometimes|nullable|integer|min:0',
            'min_stock' => $this->input('type', 'producto') === 'servicio'
                ? 'sometimes|nullable|integer|min:0'
                : 'required|integer|min:0',
            'image' => ['nullable', new UploadableImage],
            'category_id' => ['required', TenantExists::in('categories')],
            'branch_id' => ['required', TenantExists::in('branches')],
            'status' => 'boolean',
            'material' => 'nullable|string|max:255',
            'dimensions' => 'nullable|string|max:255',
            'weight_grams' => 'nullable|integer|min:0|max:100000',
            'origin' => 'nullable|string|max:255',
            'manufacturing' => ['nullable', Rule::enum(ProductManufacturing::class)],
            'care_instructions' => 'nullable|string|max:1000',
            'color' => 'nullable|string|max:60',
            'style' => 'nullable|string|max:60',
            'seo_title' => 'nullable|string|max:70',
            'seo_description' => 'nullable|string|max:160',
            // A browser form sends nothing at all for an empty list, so the edit
            // form adds `sync_tags` to say "these ARE all the tags, even if none".
            'sync_tags' => ['sometimes', 'boolean'],
            'tag_ids' => ['sometimes', 'array', 'max:'.ProductTag::MAX_PER_PRODUCT],
            'tag_ids.*' => ['integer', 'distinct', TenantExists::in('product_tags')],
            // Same reason as `sync_tags`: "these ARE all the suppliers, even if none".
            'sync_suppliers' => ['sometimes', 'boolean'],
            ...$this->savesSuppliers() ? self::supplierRules($this->supplierBranchId()) : [],
            ...$this->isMethod('POST') ? app(LotIntake::class)->rules($this, app(LotIntake::class)->recordsOpeningLot($this->input('type'), $this->input('stock'))) : [],
            ...app(DrugInfoService::class)->rules(),
            ...app(ControlledDrugService::class)->rules(),
            ...app(PresentationService::class)->rules($productId),
        ];
    }

    /**
     * The suppliers a product can be linked to: only those of its own branch.
     *
     * @return array<string, mixed>
     */
    public static function supplierRules(int $branchId): array
    {
        return [
            'suppliers' => 'array',
            'suppliers.*.supplier_id' => ['required', TenantExists::in('suppliers')->where('branch_id', $branchId)],
            'suppliers.*.purchase_price' => 'nullable|numeric|min:0|'.PriceLimit::rule(),
            'suppliers.*.supplier_code' => 'nullable|string|max:100',
            'suppliers.*.is_default' => 'boolean',
        ];
    }

    /**
     * The product being edited, whether the route bound the model or left a raw id.
     */
    private function editedProduct(): ?Product
    {
        $route = $this->route('product');

        if ($route instanceof Product || $route === null) {
            return $route;
        }

        return Product::query()->find($route);
    }

    /**
     * Only a variable-price service may keep a base price of 0 (the seller types
     * the real price on every sale). A product ALREADY saved at 0 before the rule
     * existed may stay at 0 so it can still be renamed, unless the request turns
     * a variable service into a fixed-price item. Putting 0 on a product that
     * had a price is rejected.
     */
    private function allowsZeroSalePrice(): bool
    {
        $product = $this->editedProduct();
        $type = $this->filled('type') ? $this->input('type') : ($product->type ?? 'producto');
        $variablePrice = $this->has('variable_price') ? $this->boolean('variable_price') : (bool) ($product->variable_price ?? false);

        if ($type === 'servicio' && $variablePrice) {
            return true;
        }

        $wasVariableService = $product !== null && $product->type === 'servicio' && $product->variable_price;

        return $product !== null
            && ! $wasVariableService
            && (float) $product->sale_price === 0.0
            && is_numeric($this->input('sale_price'))
            && (float) $this->input('sale_price') === 0.0;
    }

    private function savesSuppliers(): bool
    {
        return $this->user()->can('products.sync_suppliers') && ($this->isMethod('POST') || $this->boolean('sync_suppliers'));
    }

    private function supplierBranchId(): int
    {
        return (int) ($this->route('product')->branch_id ?? $this->input('branch_id'));
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nombre',
            'code' => 'código',
            'description' => 'descripción',
            'purchase_price' => 'precio de compra',
            'sale_price' => 'precio de venta',
            'discount_percent' => 'descuento',
            'discount_ends_on' => 'fecha fin del descuento',
            'commission_percent' => 'comisión',
            'tax' => 'impuesto',
            'vat_treatment' => 'tratamiento del IVA',
            'stock' => 'inventario',
            'min_stock' => 'inventario mínimo',
            'image' => 'imagen',
            'category_id' => 'categoría',
            'branch_id' => 'sucursal',
            'status' => 'estado',
            'tag_ids' => 'etiquetas',
            'suppliers.*.supplier_id' => 'proveedor',
            'suppliers.*.purchase_price' => 'precio del proveedor',
            'suppliers.*.supplier_code' => 'código del proveedor',
            ...app(LotIntake::class)->attributes(),
            'material' => 'material',
            'dimensions' => 'medidas',
            'weight_grams' => 'peso (gramos)',
            'origin' => 'origen',
            'manufacturing' => 'modo de fabricación',
            'care_instructions' => 'cuidados',
            'color' => 'color',
            'style' => 'estilo',
            'seo_title' => 'título SEO',
            'seo_description' => 'descripción SEO',
            ...app(DrugInfoService::class)->attributes(),
            ...app(ControlledDrugService::class)->attributes(),
            ...app(PresentationService::class)->attributes(),
        ];
    }

    /**
     * Get custom error messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sale_price.min' => 'El precio de venta no puede ser negativo.',
            'purchase_price.min' => 'El precio de compra no puede ser negativo.',
            'suppliers.*.purchase_price.min' => 'El precio del proveedor no puede ser negativo.',
            'sale_price.gt' => 'El precio de venta debe ser mayor que 0.',
            'sale_price.max' => PriceLimit::message('El precio de venta'),
            'purchase_price.max' => PriceLimit::message('El precio de compra'),
            'suppliers.*.purchase_price.max' => PriceLimit::message('El precio del proveedor'),
            'code.max' => 'El código no puede tener más de 50 caracteres.',
            'tag_ids.max' => 'Un producto puede tener hasta '.ProductTag::MAX_PER_PRODUCT.' etiquetas.',
            ...app(PresentationService::class)->messages(),
        ];
    }
}
