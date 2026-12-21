<?php

namespace App\Http\Requests;

use App\Rules\TenantExists;
use Illuminate\Foundation\Http\FormRequest;

class BulkProductDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('products.update');
    }

    /**
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        return [
            'scope' => ['required', 'in:selected,filtered'],
            'product_ids' => ['required_if:scope,selected', 'array', 'min:1', 'max:500'],
            'product_ids.*' => ['integer', 'distinct', TenantExists::in('products')],
            'filters' => ['nullable', 'array'],
            'filters.search' => ['nullable', 'string', 'max:255'],
            'filters.status' => ['nullable', 'string', 'max:20'],
            'filters.category' => ['nullable', 'integer'],
            'filters.branch' => ['nullable', 'integer'],
            'filters.type' => ['nullable', 'string', 'max:20'],
            'filters.control' => ['nullable', 'string', 'max:30'],
            'filters.expiry' => ['nullable', 'string', 'max:30'],
            // Empty or 0 takes the promotion off.
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:99.99'],
            'discount_ends_on' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'product_ids.required_if' => 'Selecciona al menos un producto.',
            'product_ids.max' => 'Puedes cambiar hasta 500 productos marcados a la vez; usa el filtro para cambiar más.',
            'discount_percent.max' => 'El descuento no puede ser mayor que 99,99 %.',
        ];
    }
}
