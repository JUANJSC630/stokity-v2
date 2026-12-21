<?php

namespace App\Http\Requests;

/**
 * The same scope as the bulk discount (ticked products or the catalog filter), with a commission percentage
 * instead of a discount. Empty or 0 takes the commission off.
 */
class BulkProductCommissionRequest extends BulkProductDiscountRequest
{
    /**
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...array_diff_key(parent::rules(), array_flip(['discount_percent', 'discount_ends_on'])),
            'commission_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...array_diff_key(parent::messages(), array_flip(['discount_percent.max'])),
            'commission_percent.max' => 'La comisión no puede ser mayor que 100 %.',
        ];
    }
}
